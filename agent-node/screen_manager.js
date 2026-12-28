const fs = require('fs');
const fsPromises = fs.promises;
const os = require('os');
const path = require('path');
const readline = require('readline');
const { spawn } = require('child_process');
const logger = require('./logger');

class ScreenManager {
  constructor(options = {}) {
    this.baseDir = options.baseDir || __dirname;
    this.api = options.apiClient;
    this.lockManager = options.lockManager || null;
    this.isMockMode = Boolean(options.isMockMode);
    this.waitForActiveHeartbeat = Boolean(options.waitForActiveHeartbeat);

    this.consentScript = options.consentScript || path.join(this.baseDir, 'screen_consent.ps1');
    this.indicatorScript = options.indicatorScript || path.join(this.baseDir, 'screen_indicator.ps1');
    this.captureScript = options.captureScript || path.join(this.baseDir, 'screen_capture.ps1');
    this.approvalFile = path.join(this.baseDir, 'screen_view_approval');
    this.approvalRevoked = false;

    // Dependency hooks for deterministic unit tests
    this.spawnConsentFn = options.spawnConsentFn || ((adminName, timeout, canRemember) => this.defaultSpawnConsent(adminName, timeout, canRemember));
    this.spawnIndicatorFn = options.spawnIndicatorFn || ((adminName, onStop) => this.defaultSpawnIndicator(adminName, onStop));
    this.captureFrameFn = options.captureFrameFn || ((sessionId) => this.defaultCaptureFrame(sessionId));
    this.killProcessFn = options.killProcessFn || ((proc) => this.defaultKillProcess(proc));
    this.setIntervalFn = options.setIntervalFn || setInterval;
    this.clearIntervalFn = options.clearIntervalFn || clearInterval;
    this.setTimeoutFn = options.setTimeoutFn || setTimeout;
    this.clearTimeoutFn = options.clearTimeoutFn || clearTimeout;

    this.captureTimeoutMs = Math.max(1000, Number(options.captureTimeoutMs || 10000));
    this.promptingSessionId = null;
    this.consentAttempt = null;
    this.consentProcess = null;
    this.approvedSessionIds = new Set();
    this.deniedSessionIds = new Set();

    this.activeSessionId = null;
    this.activeApprovalScope = null;
    this.streamTimer = null;
    this.maxDurationTimer = null;
    this.indicatorProcess = null;
    this.isCapturing = false;
  }

  defaultKillProcess(proc) {
    if (!proc) return;
    const pid = proc.pid;
    try {
      if (process.platform === 'win32' && pid) {
        const killer = spawn('taskkill', ['/PID', String(pid), '/T', '/F'], {
          stdio: 'ignore',
          windowsHide: true,
        });
        killer.on('error', () => {});
      } else if (typeof proc.kill === 'function') {
        proc.kill('SIGTERM');
      }
    } catch {
      // Already exited
    }
  }

  defaultSpawnConsent(adminName, timeoutSeconds, canRemember) {
    return new Promise((resolve) => {
      const child = spawn(
        'powershell.exe',
        [
          '-NoProfile',
          '-ExecutionPolicy',
          'Bypass',
          '-WindowStyle',
          'Hidden',
          '-STA',
          '-File',
          this.consentScript,
          '-AdminName',
          adminName || 'Administrator',
          '-TimeoutSeconds',
          String(timeoutSeconds || 30),
          ...(canRemember ? ['-CanRemember'] : []),
        ],
        { stdio: ['ignore', 'pipe', 'ignore'], windowsHide: true }
      );

      this.consentProcess = child;
      let stdout = '';

      child.stdout.on('data', (chunk) => {
        stdout += chunk.toString();
      });

      child.on('close', () => {
        if (this.consentProcess === child) {
          this.consentProcess = null;
        }
        const response = stdout.trim().toUpperCase();
        resolve(response === 'ALLOW_FUTURE' ? 'remember' : response === 'ALLOW');
      });

      child.on('error', () => {
        if (this.consentProcess === child) {
          this.consentProcess = null;
        }
        resolve(false);
      });
    });
  }

  defaultSpawnIndicator(adminName, onStop) {
    const child = spawn(
      'powershell.exe',
      [
        '-NoProfile',
        '-ExecutionPolicy',
        'Bypass',
        '-WindowStyle',
        'Hidden',
        '-STA',
        '-File',
        this.indicatorScript,
        '-AdminName',
        adminName || 'Administrator',
      ],
      { stdio: ['ignore', 'pipe', 'ignore'], windowsHide: true }
    );

    const rl = readline.createInterface({ input: child.stdout, terminal: false });
    child.ready = new Promise((resolve) => {
      const timer = setTimeout(() => resolve(false), 10000);
      const finish = (ready) => {
        clearTimeout(timer);
        resolve(ready);
      };

      child.once('error', () => finish(false));
      child.once('close', () => finish(false));
      rl.on('line', (line) => {
        const signal = line.trim().toUpperCase();
        if (signal === 'READY') finish(true);
        if (signal === 'STOP') onStop();
      });
    });

    return child;
  }

  defaultCaptureFrame(sessionId) {
    return new Promise((resolve) => {
      if (this.isMockMode) {
        // Minimal valid JPEG SOI + EOI header for mock mode testing
        return resolve(Buffer.from([0xff, 0xd8, 0xff, 0xe0, 0x00, 0x10, 0x4a, 0x46, 0x49, 0x46, 0x00, 0x01, 0xff, 0xd9]));
      }

      const startedAt = Date.now();
      const tmpFile = path.join(os.tmpdir(), `screen-frame-${sessionId}-${startedAt}-${Math.random().toString(36).slice(2, 7)}.jpg`);
      const child = spawn(
        'powershell.exe',
        [
          '-NoProfile',
          '-ExecutionPolicy',
          'Bypass',
          '-WindowStyle',
          'Hidden',
          '-File',
          this.captureScript,
          '-OutputPath',
          tmpFile,
        ],
        { stdio: ['ignore', 'ignore', 'ignore'], windowsHide: true }
      );

      let settled = false;
      const cleanupTemp = () => {
        fsPromises.unlink(tmpFile).catch(() => {});
      };

      const finish = (buf) => {
        if (settled) return;
        settled = true;
        this.clearTimeoutFn(timer);
        resolve(buf);
      };

      const timer = this.setTimeoutFn(() => {
        if (settled) return;
        const durationMs = Date.now() - startedAt;
        logger.error(`Screen capture timed out after ${durationMs}ms for session #${sessionId}; killing capture process`);
        this.killProcessFn(child);
        cleanupTemp();
        finish(null);
      }, this.captureTimeoutMs);

      child.on('close', async (code) => {
        if (settled) {
          cleanupTemp();
          return;
        }
        try {
          if (code === 0) {
            const bytes = await fsPromises.readFile(tmpFile).catch(() => null);
            if (!bytes || bytes.length === 0) {
              logger.warn(`Screen capture produced empty file for session #${sessionId} in ${Date.now() - startedAt}ms`);
              finish(null);
            } else {
              finish(bytes);
            }
          } else {
            logger.warn(`Screen capture exited with code ${code} for session #${sessionId} in ${Date.now() - startedAt}ms`);
            finish(null);
          }
        } catch (err) {
          logger.error(`Screen capture read failed for session #${sessionId}: ${err?.message || err}`);
          finish(null);
        } finally {
          cleanupTemp();
        }
      });

      child.on('error', (err) => {
        logger.error(`Screen capture spawn error for session #${sessionId}: ${err?.message || err}`);
        cleanupTemp();
        finish(null);
      });
    });
  }

  isLockActive() {
    if (!this.lockManager) return false;
    return Boolean(this.lockManager.adminLocked || this.lockManager.isOverlayRunning());
  }

  hasStandingApproval(scope) {
    if (this.approvalRevoked || !scope) return false;
    try {
      return fs.readFileSync(this.approvalFile, 'utf8') === scope;
    } catch (err) {
      if (err.code !== 'ENOENT') logger.warn('Could not read standing screen-view approval', err.message);
      return false;
    }
  }

  saveStandingApproval(scope) {
    try {
      fs.writeFileSync(this.approvalFile, scope, { mode: 0o600 });
      this.approvalRevoked = false;
    } catch (err) {
      logger.warn('Could not update standing screen-view approval', err.message);
    }
  }

  async handleHeartbeat(screenSession) {
    const sessionId = screenSession?.id;
    if (this.promptingSessionId && (this.promptingSessionId !== sessionId || screenSession?.status !== 'requested' || this.isLockActive())) {
      this.promptingSessionId = null;
      this.consentAttempt = null;
      if (this.consentProcess) this.killProcessFn(this.consentProcess);
    }
    if (this.isLockActive()) {
      if (this.activeSessionId) {
        await this.stopStreaming('lock_active', true);
      }
      return;
    }

    if (!screenSession || !['requested', 'active'].includes(screenSession.status)) {
      if (this.activeSessionId) {
        await this.stopStreaming('session_closed', false);
      }
      return;
    }

    if (this.activeSessionId && this.activeSessionId !== sessionId) {
      await this.stopStreaming('session_replaced', false);
    }

    if (screenSession.status === 'requested') {
      if (this.approvedSessionIds.has(screenSession.id) || this.deniedSessionIds.has(screenSession.id) || this.promptingSessionId === screenSession.id) {
        return;
      }

      this.promptingSessionId = screenSession.id;
      const attempt = {};
      this.consentAttempt = attempt;
      try {
        const scope = screenSession.approval_scope;
        const validScope = typeof scope === 'string' && /^[a-f0-9]{64}$/.test(scope) ? scope : null;
        const adminBypass = screenSession.requires_consent === false;
        const standingApproval = !adminBypass && this.hasStandingApproval(validScope);
        const decision = adminBypass || standingApproval
          ? true
          : await this.spawnConsentFn(
              screenSession.requested_by_name,
              screenSession.consent_timeout || 30,
              Boolean(validScope)
            );

        if (this.isLockActive() || this.consentAttempt !== attempt) {
          return;
        }

        if (decision === true || decision === 'remember') {
          const mode = adminBypass ? 'admin_bypass' : (standingApproval ? 'standing' : 'interactive');
          await this.api.respondScreenSession(screenSession.id, true, mode);
          this.approvedSessionIds.add(screenSession.id);
          if (decision === 'remember' && validScope) this.saveStandingApproval(validScope);
          if (!this.waitForActiveHeartbeat) {
            await this.startStreaming(screenSession, standingApproval || decision === 'remember' ? validScope : null);
          }
        } else {
          this.deniedSessionIds.add(screenSession.id);
          await this.api.respondScreenSession(screenSession.id, false);
        }
      } catch (err) {
        logger.warn(`Screen consent handling error for session #${screenSession.id}`, err.message);
      } finally {
        if (this.consentAttempt === attempt) {
          this.consentAttempt = null;
          this.promptingSessionId = null;
        }
      }
      return;
    }

    if (screenSession.status === 'active') {
      if (this.deniedSessionIds.has(screenSession.id)) {
        return;
      }
      if (!this.approvedSessionIds.has(screenSession.id)) {
        // Require explicit ALLOW decision before streaming
        return;
      }
      if (this.activeSessionId === screenSession.id && this.activeApprovalScope
        && this.activeApprovalScope !== screenSession.approval_scope) {
        await this.stopStreaming('approval_scope_changed', true);
        return;
      }

      if (this.activeSessionId !== screenSession.id) {
        await this.startStreaming(screenSession);
      }
    }
  }

  async startStreaming(screenSession, approvalScope = null) {
    if (this.activeSessionId === screenSession.id || this.isLockActive()) {
      return;
    }

    if (this.activeSessionId) {
      this.cleanupLocalStream();
    }

    this.activeSessionId = screenSession.id;
    this.activeApprovalScope = approvalScope;
    const frameIntervalMs = Math.max(1, Number(screenSession.frame_interval || 2)) * 1000;
    const maxDurationMs = Math.max(1, Number(screenSession.max_duration || 900)) * 1000;

    logger.info(`Starting authorized screen viewing stream for session #${screenSession.id}`);

    const indicator = this.spawnIndicatorFn(screenSession.requested_by_name, () => {
      this.handleEmployeeStop(screenSession.id);
    });
    this.indicatorProcess = indicator;
    const endIfIndicatorClosed = () => {
      if (this.indicatorProcess === indicator && this.activeSessionId === screenSession.id) {
        this.stopStreaming('indicator_unavailable', true);
      }
    };
    indicator?.once?.('close', endIfIndicatorClosed);
    indicator?.once?.('error', endIfIndicatorClosed);

    const indicatorReady = indicator && (indicator.ready === undefined || await indicator.ready);
    if (this.activeSessionId !== screenSession.id) return;
    if (!indicatorReady) {
      await this.stopStreaming('indicator_unavailable', true);
      return;
    }

    this.streamTimer = this.setIntervalFn(() => {
      this.captureAndUpload(screenSession.id);
    }, frameIntervalMs);

    this.maxDurationTimer = this.setTimeoutFn(() => {
      logger.info(`Local max_duration reached for screen session #${screenSession.id}; stopping.`);
      this.stopStreaming('max_duration', true);
    }, maxDurationMs);

    // Trigger immediate first frame without waiting a full interval
    this.captureAndUpload(screenSession.id);
  }

  async handleEmployeeStop(sessionId) {
    if (this.activeSessionId !== sessionId) return;
    logger.info(`Employee clicked Stop on screen indicator for session #${sessionId}`);
    if (this.activeApprovalScope) {
      this.approvalRevoked = true;
      this.saveStandingApproval('');
    }
    await this.stopStreaming('employee_stopped', true);
  }

  async captureAndUpload(sessionId) {
    if (this.activeSessionId !== sessionId || this.isCapturing) return;
    if (this.isLockActive()) {
      await this.stopStreaming('lock_active', true);
      return;
    }

    this.isCapturing = true;
    const captureStartedAt = Date.now();
    let uploadStartedAt = null;
    try {
      const jpegBuffer = await this.captureFrameFn(sessionId);
      const captureMs = Date.now() - captureStartedAt;
      if (!jpegBuffer || this.activeSessionId !== sessionId) {
        if (!jpegBuffer) {
          logger.warn(`Skipping frame upload for session #${sessionId}: empty capture (${captureMs}ms)`);
        }
        return;
      }

      uploadStartedAt = Date.now();
      logger.info(`Uploading screen frame for session #${sessionId}`, {
        bytes: jpegBuffer.length,
        capture_ms: captureMs,
      });

      const res = await this.api.uploadScreenFrame(sessionId, jpegBuffer);
      const uploadMs = Date.now() - uploadStartedAt;
      const httpStatus = res?.httpStatus ?? 200;

      logger.info(`Screen frame upload succeeded for session #${sessionId}`, {
        http_status: httpStatus,
        duration_ms: uploadMs,
        total_ms: Date.now() - captureStartedAt,
        bytes: jpegBuffer.length,
        frame_count: res?.frame_count ?? null,
      });

      if (this.activeSessionId === sessionId && res && res.continue === false) {
        logger.info(`Server requested stop for screen session #${sessionId}`);
        await this.stopStreaming('server_stopped', false);
      }
    } catch (err) {
      const uploadMs = uploadStartedAt ? Date.now() - uploadStartedAt : 0;
      const totalMs = Date.now() - captureStartedAt;
      const httpStatus = err?.status || 'ERR';

      logger.error(`Screen frame upload failed for session #${sessionId}: ${err?.message || err}`, {
        http_status: httpStatus,
        duration_ms: uploadMs,
        total_ms: totalMs,
      });

      if (this.activeSessionId === sessionId && err && (err.data?.continue === false || err.status === 404 || err.status === 410 || err.status === 422)) {
        if (err.status === 422 && err.data?.continue === true) {
          // Transient invalid frame warning; stay alive
          logger.warn(`Screen frame validation warning for session #${sessionId}: ${err.message}`);
        } else {
          logger.info(`Stopping screen stream for session #${sessionId}: ${err.message}`);
          await this.stopStreaming('server_stopped', false);
        }
      }
    } finally {
      this.isCapturing = false;
    }
  }

  cleanupLocalStream() {
    this.activeSessionId = null;
    this.activeApprovalScope = null;
    if (this.streamTimer) {
      this.clearIntervalFn(this.streamTimer);
      this.streamTimer = null;
    }
    if (this.maxDurationTimer) {
      this.clearTimeoutFn(this.maxDurationTimer);
      this.maxDurationTimer = null;
    }
    if (this.indicatorProcess) {
      this.killProcessFn(this.indicatorProcess);
      this.indicatorProcess = null;
    }
  }

  async stopStreaming(reason = 'employee_stopped', notifyServer = false) {
    const sessionId = this.activeSessionId;
    if (notifyServer && sessionId) this.deniedSessionIds.add(sessionId);
    this.cleanupLocalStream();

    if (notifyServer && sessionId) {
      try {
        await this.api.endScreenSession(sessionId, reason);
      } catch (err) {
        logger.debug(`Best-effort screen session end failed for #${sessionId}: ${err.message}`);
      }
    }
  }

  async shutdown() {
    if (this.consentProcess) {
      this.killProcessFn(this.consentProcess);
      this.consentProcess = null;
    }
    await this.stopStreaming('agent_stopped', true);
  }
}

module.exports = {
  ScreenManager,
};
