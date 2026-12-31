const fs = require('fs');
const path = require('path');
const readline = require('readline');
const { spawn, execFile } = require('child_process');
const { MAX_JPEG_BYTES } = require('./service_screen_relay');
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
    this.captureFrameFn = options.captureFrameFn || ((sessionId, signal) => this.defaultCaptureFrame(sessionId, signal));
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
    this.streamController = null;
    this.lastFrameAt = null;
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
      { stdio: ['pipe', 'pipe', 'ignore'], windowsHide: true }
    );
    child.stdin.on('error', () => {});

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

  defaultCaptureFrame(sessionId, signal) {
    if (this.isMockMode) return Promise.resolve(Buffer.from([0xff, 0xd8, 0xff, 0xd9]));
    return new Promise(resolve => {
      execFile('powershell.exe', [
        '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-WindowStyle', 'Hidden',
        '-STA', '-File', this.captureScript,
      ], {
        windowsHide: true,
        timeout: this.captureTimeoutMs,
        maxBuffer: Math.ceil(MAX_JPEG_BYTES / 3) * 4 + 1024,
        signal,
      }, (error, stdout) => {
        if (signal.aborted) return resolve(null);
        if (error) {
          logger.warn('Screen capture did not return a frame', {
            session_id: sessionId,
            exit_code: Number.isInteger(error.code) ? error.code : null,
            timed_out: Boolean(error.killed),
          });
          return resolve(null);
        }
        const bytes = Buffer.from(stdout.trim(), 'base64');
        const valid = bytes.length >= 4 && bytes.length <= MAX_JPEG_BYTES &&
          bytes[0] === 255 && bytes[1] === 216 && bytes[2] === 255;
        resolve(valid ? bytes : null);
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
      this.consentAttempt?.cancel.abort();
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
      const attempt = { cancel: new AbortController() };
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
          // Service capture still waits for the server's active heartbeat.
          if (this.waitForActiveHeartbeat) this.approvedSessionIds.add(screenSession.id);
          const result = await this.api.respondScreenSession(screenSession.id, true, mode, attempt.cancel.signal);
          if (attempt.cancel.signal.aborted || (result?.status && result.status !== 'active')) return;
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

    const stream = new AbortController();
    this.streamController = stream;
    this.lastFrameAt = Date.now();
    this.activeSessionId = screenSession.id;
    this.activeApprovalScope = approvalScope;
    const frameIntervalMs = Math.max(1, Number(screenSession.frame_interval || 2)) * 1000;
    const maxDurationMs = Math.max(1, Number(screenSession.max_duration || 900)) * 1000;

    logger.info(`Starting authorized screen viewing stream for session #${screenSession.id}`);

    let indicator;
    try {
      indicator = this.spawnIndicatorFn(screenSession.requested_by_name, () => {
        this.handleEmployeeStop(screenSession.id);
      });
    } catch {
      await this.stopStreaming('indicator_unavailable', true);
      return;
    }
    this.indicatorProcess = indicator;
    const endIfIndicatorClosed = () => {
      if (this.indicatorProcess === indicator && this.activeSessionId === screenSession.id) {
        this.stopStreaming('indicator_unavailable', true);
      }
    };
    indicator?.once?.('close', endIfIndicatorClosed);
    indicator?.once?.('error', endIfIndicatorClosed);

    const indicatorReady = indicator && (indicator.ready === undefined || await indicator.ready);
    if (stream.signal.aborted) return;
    if (!indicatorReady) {
      await this.stopStreaming('indicator_unavailable', true);
      return;
    }

    this.streamTimer = this.setIntervalFn(() => {
      if (Date.now() - this.lastFrameAt >= 25000) {
        void this.stopStreaming('frame_stream_lost', true);
      } else {
        void this.captureAndUpload(screenSession.id);
      }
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

    const stream = this.streamController;
    this.isCapturing = true;
    const captureStartedAt = Date.now();
    let uploadStartedAt = null;
    try {
      const jpegBuffer = await this.captureFrameFn(sessionId, stream.signal);
      const captureMs = Date.now() - captureStartedAt;
      if (stream.signal.aborted) return;
      if (this.isLockActive()) {
        await this.stopStreaming('lock_active', true);
        return;
      }
      if (!jpegBuffer) {
        logger.warn('Screen capture returned no frame', { session_id: sessionId, duration_ms: captureMs });
        return;
      }

      uploadStartedAt = Date.now();
      logger.info(`Uploading screen frame for session #${sessionId}`, {
        bytes: jpegBuffer.length,
        capture_ms: captureMs,
      });

      const res = await this.api.uploadScreenFrame(sessionId, jpegBuffer, stream.signal);
      if (stream.signal.aborted) return;
      if (res?.continue !== false) this.lastFrameAt = Date.now();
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
      if (stream.signal.aborted) return;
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
      if (this.streamController === stream) this.isCapturing = false;
    }
  }

  cleanupLocalStream() {
    this.streamController?.abort();
    this.streamController = null;
    this.isCapturing = false;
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
    this.consentAttempt?.cancel.abort();
    this.consentAttempt = null;
    this.promptingSessionId = null;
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
