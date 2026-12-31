const net = require('net');
const os = require('os');
const path = require('path');
const readline = require('readline');
const { spawn } = require('child_process');
const { v4: uuidv4 } = require('uuid');
const logger = require('./logger');
const { acquireSingleInstanceLock } = require('./single_instance');
const { formatDateTime } = require('./date_helper');
const {
  FIELD_LIMITS,
  truncateString,
  extractProcessName,
  isIgnoredSystemProcess,
  isIgnoredOverlayWindow,
  normalizeActivity,
} = require('./activity_helper');
const SessionMonitor = require('./session_monitor');
const { ScreenManager } = require('./screen_manager');

const DEFAULT_PIPE_NAME = '\\\\.\\pipe\\DeviceAgentIpc';

function parseSessionIdArg(argv = process.argv) {
  const idx = argv.indexOf('--session-id');
  if (idx >= 0 && argv[idx + 1]) {
    const parsed = parseInt(argv[idx + 1], 10);
    if (Number.isInteger(parsed) && parsed > 0) return parsed;
  }
  const envSid = parseInt(process.env.DEVICE_MONITORING_SESSION_ID || '1', 10);
  return Number.isInteger(envSid) && envSid > 0 ? envSid : 1;
}

class SessionHelperAgent {
  constructor(options = {}) {
    this.sessionId = options.sessionId || parseSessionIdArg();
    this.baseDir = options.baseDir || __dirname;
    this.pipeName = options.pipeName || DEFAULT_PIPE_NAME;
    this.username = options.username || os.userInfo()?.username || process.env.USERNAME || 'user';
    this.heartbeatIntervalMs = options.heartbeatIntervalMs || 2000;

    this.socket = null;
    this.stopping = false;
    this.heartbeatTimer = null;
    this.windowPollTimer = null;
    this.activeWinModule = null;
    this.currentActivity = null;
    this.pendingActivities = [];
    this.windowPollInProgress = false;
    this.lastWindowObservation = null;
    this.overlayProcess = null;
    this.trayProcess = null;
    this.remoteConsentProcess = null;
    this.remoteBannerProcess = null;
    this.isLocked = false;
    this.isSessionLocked = false;
    this.lockState = null;
    this.screenConsentResponses = new Map();
    this.screenFrameId = 0;
    this.pendingScreenFrame = null;
    this.screenLease = null;
    this.leasedScreenSession = null;

    this.screenManager = new ScreenManager({
      baseDir: this.baseDir,
      waitForActiveHeartbeat: true,
      lockManager: { isOverlayRunning: () => this.isLocked || this.isSessionLocked },
      apiClient: {
        respondScreenSession: async (sessionId, allow, consentMode = 'interactive') => {
          const response = {
            type: 'screen_consent_result',
            session_id: this.sessionId,
            screen_session_id: sessionId,
            decision: allow ? 'allow' : 'deny',
            consent_mode: consentMode,
          };
          this.screenConsentResponses.set(sessionId, response);
          if (this.screenConsentResponses.size > 128) this.screenConsentResponses.delete(this.screenConsentResponses.keys().next().value);
          this.send(response);
        },
        uploadScreenFrame: (sessionId, frameBuffer, signal) => new Promise((resolve, reject) => {
          const frameId = ++this.screenFrameId;
          const cancel = () => finish({});
          const finish = (result) => {
            if (this.pendingScreenFrame?.frameId !== frameId) return;
            clearTimeout(timer);
            signal?.removeEventListener('abort', cancel);
            this.pendingScreenFrame = null;
            if (result.http_status >= 200 && result.http_status < 300) {
              resolve({ httpStatus: result.http_status, continue: result.continue, frame_count: result.frame_count });
            } else {
              reject(Object.assign(new Error('Screen frame relay failed'), {
                status: result.http_status,
                data: { continue: result.continue },
              }));
            }
          };
          const timer = setTimeout(() => finish({}), 12000);
          timer.unref();
          this.pendingScreenFrame = { sessionId, frameId, finish };
          if (signal?.aborted) return cancel();
          signal?.addEventListener('abort', cancel, { once: true });
          if (!this.send({
            type: 'screen_frame',
            session_id: this.sessionId,
            screen_session_id: sessionId,
            frame_id: frameId,
            frame_base64: Buffer.from(frameBuffer).toString('base64'),
          })) finish({});
        }),
        endScreenSession: async (sessionId, reason) => {
          this.send({
            type: 'screen_stop',
            session_id: this.sessionId,
            screen_session_id: sessionId,
            reason: reason || 'employee_stopped',
          });
        },
      },
    });
  }

  send(obj) {
    if (!this.socket || this.socket.destroyed || this.socket.writableLength > 2 * 1024 * 1024) return false;
    try {
      this.socket.write(JSON.stringify(obj) + '\n');
      return true;
    } catch {
      return false;
    }
  }

  async initActiveWin() {
    try {
      this.activeWinModule = await import('active-win');
    } catch (err) {
      logger.warn('Helper failed to load active-win', err.message);
    }
  }

  closeCurrentActivity(endTime = new Date()) {
    if (!this.currentActivity) return;
    const endedAt = formatDateTime(endTime);
    const durationSeconds = Math.floor(endTime.getTime() / 1000) - Math.floor(this.currentActivity._startedMs / 1000);
    const payload = normalizeActivity({
      ...this.currentActivity,
      ended_at: endedAt,
      duration_seconds: durationSeconds,
    });
    delete payload._startedMs;
    delete payload.focused_at;
    if (durationSeconds > 0) {
      this.pendingActivities.push(payload);
      this.flushActivities();
    }
    this.currentActivity = null;
  }

  flushActivities() {
    while (this.pendingActivities.length > 0) {
      if (!this.send({ type: 'activity', session_id: this.sessionId, activity: this.pendingActivities[0] })) break;
      this.pendingActivities.shift();
    }
    if (this.pendingActivities.length > 1000) {
      this.pendingActivities.shift();
      logger.warn('Windows activity backlog reached the session helper limit');
    }
  }

  async pollActiveWindow() {
    if (this.windowPollInProgress || typeof this.activeWinModule?.activeWindow !== 'function') return;
    this.windowPollInProgress = true;
    try {
      const win = this.isLocked || this.isSessionLocked ? null : await this.activeWinModule.activeWindow();
      const now = new Date();
      if (this.lastWindowObservation && now - this.lastWindowObservation > 12000) {
        this.closeCurrentActivity(this.lastWindowObservation);
      }
      this.lastWindowObservation = now;
      if (!win || this.isLocked || this.isSessionLocked) {
        this.closeCurrentActivity(now);
        this.send({ type: 'foreground', session_id: this.sessionId, activity: null });
        return;
      }

      const appName = truncateString(win.owner?.name || win.title || 'Unknown App', FIELD_LIMITS.app_name);
      const processName = truncateString(extractProcessName(win.owner), FIELD_LIMITS.process_name);
      const windowTitle = truncateString(win.title || appName, FIELD_LIMITS.window_title);
      const windowsUsername = truncateString(this.username, FIELD_LIMITS.windows_username);

      if (
        isIgnoredSystemProcess(processName) ||
        isIgnoredSystemProcess(appName) ||
        isIgnoredOverlayWindow(processName, windowTitle)
      ) {
        this.closeCurrentActivity(now);
        this.send({ type: 'foreground', session_id: this.sessionId, activity: null });
        return;
      }

      const sameWindow = this.currentActivity?.app_name === appName
        && this.currentActivity.process_name === processName
        && this.currentActivity.window_title === windowTitle
        && this.currentActivity.windows_username === windowsUsername;
      if (!sameWindow || now.getTime() - this.currentActivity._startedMs >= 60000) {
        const focusedAt = sameWindow ? this.currentActivity.focused_at : formatDateTime(now);
        this.closeCurrentActivity(now);
        this.currentActivity = {
          client_event_id: uuidv4(),
          type: 'app_focus',
          windows_username: windowsUsername,
          app_name: appName,
          process_name: processName,
          window_title: windowTitle,
          started_at: formatDateTime(now),
          _startedMs: now.getTime(),
          focused_at: focusedAt,
        };
      }
      this.send({ type: 'foreground', session_id: this.sessionId, activity: {
        app_name: appName, window_title: windowTitle, started_at: this.currentActivity.focused_at,
      } });
    } catch (error) {
      if (this.currentActivity && this.lastWindowObservation) this.closeCurrentActivity(this.lastWindowObservation);
      this.lastWindowObservation = null;
      this.send({ type: 'foreground', session_id: this.sessionId, activity: null });
      logger.debug('Unable to read the Windows foreground window', error.message);
    } finally {
      this.windowPollInProgress = false;
    }
  }

  spawnLockOverlay(directive) {
    this.stopLockOverlay();
    this.isLocked = true;
    this.lockState = directive;
    const overlayScript = path.join(this.baseDir, 'lock_overlay.ps1');
    const args = [
      '-NoProfile',
      '-ExecutionPolicy',
      'Bypass',
      '-WindowStyle',
      'Hidden',
      '-STA',
      '-File',
      overlayScript,
      '-Message',
      directive.message || 'This device has been locked by your administrator',
      '-Challenge',
      directive.challenge || '000000',
    ];
    if (directive.lockout_remaining_seconds > 0) {
      args.push('-LockoutSeconds', String(directive.lockout_remaining_seconds));
    }

    const child = spawn('powershell.exe', args, {
      stdio: ['pipe', 'pipe', 'ignore'],
      windowsHide: true,
    });
    this.overlayProcess = child;

    const rl = readline.createInterface({ input: child.stdout });
    rl.on('line', (line) => {
      const trimmed = line.trim();
      if (trimmed.startsWith('UNLOCK_ATTEMPT:')) {
        const code = trimmed.slice('UNLOCK_ATTEMPT:'.length).trim();
        this.send({
          type: 'offline_unlock_attempt',
          session_id: this.sessionId,
          challenge: this.lockState?.challenge || '000000',
          code,
        });
      }
    });

    child.on('exit', () => {
      if (this.overlayProcess === child) {
        this.overlayProcess = null;
        if (this.isLocked && !this.stopping) {
          setTimeout(() => {
            if (this.isLocked && !this.stopping && !this.overlayProcess) {
              this.spawnLockOverlay(this.lockState || {});
            }
          }, 500);
        }
      }
    });
  }

  stopLockOverlay() {
    this.isLocked = false;
    if (this.overlayProcess) {
      try {
        this.overlayProcess.kill();
      } catch {}
      this.overlayProcess = null;
    }
  }

  clearScreenDirective() {
    clearTimeout(this.screenLease);
    this.screenLease = null;
    this.leasedScreenSession = null;
    return this.screenManager.handleHeartbeat(null);
  }

  handleDirective(msg) {
    if (!msg || typeof msg !== 'object' || (msg.session_id && msg.session_id !== this.sessionId)) return;
    switch (msg.type) {
      case 'lock':
        this.spawnLockOverlay(msg);
        return this.screenManager.handleHeartbeat(null);
      case 'unlock':
        this.stopLockOverlay();
        break;
      case 'lock_error':
        if (this.overlayProcess && this.overlayProcess.stdin && !this.overlayProcess.stdin.destroyed) {
          try {
            this.overlayProcess.stdin.write(`ERROR:${msg.message || 'Invalid code'}\n`);
          } catch {}
        }
        break;
      case 'screen_request': {
        if (Number.isFinite(msg.lease_ms) && msg.lease_ms > 0) {
          clearTimeout(this.screenLease);
          this.leasedScreenSession = msg.screen_session_id;
          this.screenLease = setTimeout(() => {
            this.clearScreenDirective().catch(() => {});
          }, Math.min(15000, msg.lease_ms));
          this.screenLease.unref();
        }
        const response = this.screenConsentResponses.get(msg.screen_session_id);
        if (msg.status === 'requested' && response) {
          this.send(response);
          break;
        }
        return this.screenManager.handleHeartbeat({
          id: msg.screen_session_id,
          status: msg.status || 'requested',
          requested_by_name: msg.requested_by_name || msg.admin_name || 'Administrator',
          requires_consent: msg.requires_consent !== false,
          consent_timeout: msg.consent_timeout || msg.consent_timeout_seconds,
          frame_interval: msg.frame_interval || msg.frame_interval_seconds,
          max_duration: msg.max_duration || msg.max_duration_seconds,
        });
      }
      case 'screen_frame_result': {
        const pending = this.pendingScreenFrame;
        if (pending && pending.sessionId === msg.screen_session_id && pending.frameId === msg.frame_id) pending.finish(msg);
        break;
      }
      case 'screen_stop':
        if (msg.screen_session_id && this.leasedScreenSession && msg.screen_session_id !== this.leasedScreenSession) break;
        return this.clearScreenDirective();
      case 'remote_consent_request':
        this.handleRemoteConsentRequest(msg);
        break;
      case 'remote_banner_start':
        this.startRemoteBanner(msg.admin_name || 'Administrator');
        break;
      case 'remote_banner_stop':
        this.stopRemoteBanner();
        break;
      case 'remote_launch_app':
        this.launchRemoteApp(msg.exe_path);
        break;
      default:
        break;
    }
  }

  handleRemoteConsentRequest(msg) {
    const remoteSessionId = msg.remote_session_id;
    if (!Number.isInteger(remoteSessionId) || remoteSessionId <= 0) return;
    const channel = msg.channel === 'remote_support' ? 'remote_support' : 'remote_session';
    const timeoutSeconds = Math.max(5, Math.min(300, Number(msg.timeout_seconds) || 120));
    const adminName = String(msg.admin_name || 'Administrator');

    if (this.remoteConsentProcess) {
      try { this.remoteConsentProcess.kill(); } catch {}
      this.remoteConsentProcess = null;
    }

    const scriptPath = channel === 'remote_support'
      ? path.join(this.baseDir, 'screen_consent.ps1')
      : path.join(this.baseDir, 'remote_consent.ps1');
    const args = channel === 'remote_support'
      ? ['-NoProfile', '-ExecutionPolicy', 'Bypass', '-STA', '-File', scriptPath, '-RemoteSupport', '-TimeoutSeconds', String(timeoutSeconds)]
      : ['-NoProfile', '-ExecutionPolicy', 'Bypass', '-STA', '-File', scriptPath, '-AdminName', adminName, '-TimeoutSeconds', String(timeoutSeconds)];

    const child = spawn('powershell.exe', args, {
      env: { ...process.env, DEVICE_AGENT_SUPPORT_REQUESTER: adminName },
      stdio: ['ignore', 'pipe', 'ignore'],
      windowsHide: true,
    });
    this.remoteConsentProcess = child;

    let out = '';
    let settled = false;
    const finish = (decision) => {
      if (settled) return;
      settled = true;
      if (this.remoteConsentProcess === child) this.remoteConsentProcess = null;
      this.send({
        type: 'remote_consent_result',
        session_id: this.sessionId,
        remote_session_id: remoteSessionId,
        channel,
        decision,
      });
    };

    const timer = setTimeout(() => {
      try { child.kill(); } catch {}
      finish('timeout');
    }, (timeoutSeconds + 5) * 1000);

    child.stdout.on('data', (chunk) => { out += chunk.toString(); });
    child.on('error', () => {
      clearTimeout(timer);
      finish('deny');
    });
    child.on('close', () => {
      clearTimeout(timer);
      const val = out.trim().toUpperCase();
      if (val === 'ALLOW') finish('allow');
      else if (val === 'TIMEOUT') finish('timeout');
      else finish('deny');
    });
  }

  startRemoteBanner(adminName) {
    this.stopRemoteBanner();
    if (process.platform !== 'win32') return;
    const bannerScript = path.join(this.baseDir, 'remote_banner.ps1');
    try {
      const child = spawn(
        'powershell.exe',
        ['-NoProfile', '-ExecutionPolicy', 'Bypass', '-STA', '-WindowStyle', 'Hidden', '-File', bannerScript, '-AdminName', String(adminName || 'Administrator')],
        { stdio: 'ignore', windowsHide: true }
      );
      this.remoteBannerProcess = child;
      child.on('exit', () => {
        if (this.remoteBannerProcess === child) this.remoteBannerProcess = null;
      });
    } catch {}
  }

  stopRemoteBanner() {
    if (this.remoteBannerProcess) {
      try { this.remoteBannerProcess.kill(); } catch {}
      this.remoteBannerProcess = null;
    }
  }

  launchRemoteApp(exePath) {
    if (!exePath || typeof exePath !== 'string') return;
    try {
      const child = spawn(exePath, [], { detached: true, stdio: 'ignore' });
      child.on('error', () => {});
      child.unref();
    } catch {}
  }

  connectPipe() {
    if (this.stopping) return;
    const sock = net.connect(this.pipeName);
    this.socket = sock;

    sock.on('connect', () => {
      logger.info(`Session helper connected to service pipe (session=${this.sessionId})`);
      this.send({ type: 'helper_heartbeat', session_id: this.sessionId, timestamp: Date.now() });
      this.flushActivities();
    });

    const rl = readline.createInterface({ input: sock });
    rl.on('line', (line) => {
      try {
        const msg = JSON.parse(line);
        Promise.resolve(this.handleDirective(msg)).catch(() => logger.warn('Helper directive failed', { type: msg.type }));
      } catch {}
    });

    sock.on('error', () => {});
    sock.on('close', () => {
      if (this.socket === sock) {
        this.socket = null;
        this.clearScreenDirective().catch(() => {});
      }
      if (!this.stopping) {
        setTimeout(() => this.connectPipe(), 1500);
      }
    });
  }

  startTrayIcon() {
    if (this.trayProcess || process.platform !== 'win32') return;
    const trayScript = path.join(this.baseDir, 'tray_icon.ps1');
    const policyPath = path.join(this.baseDir, 'MONITORING_POLICY.txt');
    const args = [
      '-NoProfile',
      '-ExecutionPolicy',
      'Bypass',
      '-WindowStyle',
      'Hidden',
      '-STA',
      '-File',
      trayScript,
      '-CompanyName',
      'Company IT',
      '-PolicyPath',
      policyPath,
    ];
    try {
      this.trayProcess = spawn('powershell.exe', args, { stdio: 'ignore', windowsHide: true });
      this.trayProcess.on('exit', () => {
        this.trayProcess = null;
      });
    } catch {}
  }

  async start() {
    await this.initActiveWin();
    this.connectPipe();
    this.startTrayIcon();

    this.heartbeatTimer = setInterval(() => {
      this.send({ type: 'helper_heartbeat', session_id: this.sessionId, timestamp: Date.now() });
    }, this.heartbeatIntervalMs);

    this.windowPollTimer = setInterval(() => {
      this.pollActiveWindow();
    }, 3000);

    this.sessionMonitor = new SessionMonitor((eventType, user, extra) => {
      if (eventType === 'lock' || eventType === 'logout') {
        this.isSessionLocked = true;
        this.screenManager.stopStreaming('lock_active', true).catch(() => {});
        this.clearScreenDirective().catch(() => {});
      }
      if (eventType === 'unlock' || eventType === 'login') this.isSessionLocked = false;
      if (user) this.username = user;
      this.send({
        type: 'session_event',
        session_id: this.sessionId,
        event_type: eventType,
        username: this.username,
        duration_seconds: extra?.duration_seconds,
        timestamp: formatDateTime(new Date()),
      });
    });
    this.sessionMonitor.start();
  }

  stop() {
    this.stopping = true;
    this.clearScreenDirective().catch(() => {});
    this.closeCurrentActivity(new Date());
    this.stopLockOverlay();
    this.stopRemoteBanner();
    if (this.remoteConsentProcess) {
      try { this.remoteConsentProcess.kill(); } catch {}
      this.remoteConsentProcess = null;
    }
    if (this.trayProcess) {
      try { this.trayProcess.kill(); } catch {}
      this.trayProcess = null;
    }
    if (this.heartbeatTimer) clearInterval(this.heartbeatTimer);
    if (this.windowPollTimer) clearInterval(this.windowPollTimer);
    if (this.sessionMonitor) this.sessionMonitor.stop();
    if (this.socket) {
      try { this.socket.destroy(); } catch {}
    }
  }
}

if (require.main === module) {
  const sessionId = parseSessionIdArg();
  const lockFile = path.join(os.tmpdir(), `device-agent-helper-${sessionId}.lock`);
  const instanceLock = acquireSingleInstanceLock({ lockFile });
  if (!instanceLock.acquired) {
    process.exit(0);
  }

  const helper = new SessionHelperAgent({ sessionId });
  process.on('exit', () => instanceLock.release());
  process.on('SIGTERM', () => { helper.stop(); process.exit(0); });
  process.on('SIGINT', () => { helper.stop(); process.exit(0); });
  helper.start();
}

module.exports = { SessionHelperAgent, parseSessionIdArg };
