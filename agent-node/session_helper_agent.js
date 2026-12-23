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
    this.overlayProcess = null;
    this.trayProcess = null;
    this.isLocked = false;
    this.lockState = null;
    this.screenConsentResponse = null;

    this.screenManager = new ScreenManager({
      baseDir: this.baseDir,
      waitForActiveHeartbeat: true,
      apiClient: {
        respondScreenSession: async (sessionId, allow, consentMode = 'interactive') => {
          this.screenConsentResponse = {
            type: 'screen_consent_result',
            session_id: this.sessionId,
            screen_session_id: sessionId,
            decision: allow ? 'allow' : 'deny',
            consent_mode: consentMode,
          };
          this.send(this.screenConsentResponse);
        },
        uploadScreenFrame: async (sessionId, frameBuffer) => {
          this.send({
            type: 'screen_frame',
            session_id: this.sessionId,
            screen_session_id: sessionId,
            frame_base64: Buffer.from(frameBuffer).toString('base64'),
          });
          return { ok: true, status: 200 };
        },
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
    if (!this.socket || this.socket.destroyed) return false;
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
    const durationSeconds = Math.max(
      1,
      Math.round((endTime.getTime() - this.currentActivity._startedMs) / 1000)
    );
    const payload = normalizeActivity({
      ...this.currentActivity,
      ended_at: endedAt,
      duration_seconds: durationSeconds,
    });
    delete payload._startedMs;
    this.send({ type: 'activity', session_id: this.sessionId, activity: payload });
    this.currentActivity = null;
  }

  async pollActiveWindow() {
    if (!this.activeWinModule || typeof this.activeWinModule.activeWindow !== 'function') return;
    try {
      const win = await this.activeWinModule.activeWindow();
      const now = new Date();
      if (!win) {
        this.closeCurrentActivity(now);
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
        return;
      }

      if (
        !this.currentActivity ||
        this.currentActivity.app_name !== appName ||
        this.currentActivity.window_title !== windowTitle
      ) {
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
        };
      }
    } catch {
      // Ignore transient active-win errors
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

  handleDirective(msg) {
    if (!msg || typeof msg !== 'object') return;
    switch (msg.type) {
      case 'lock':
        this.spawnLockOverlay(msg);
        break;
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
      case 'screen_request':
        if (msg.status === 'requested' && this.screenConsentResponse?.screen_session_id === msg.screen_session_id) {
          // Retry the decision while the server still reports this request as pending.
          this.send(this.screenConsentResponse);
          break;
        }
        this.screenConsentResponse = null;
        return this.screenManager.handleHeartbeat({
          id: msg.screen_session_id,
          status: msg.status || 'requested',
          admin_name: msg.admin_name || 'Administrator',
          requires_consent: msg.requires_consent !== false,
          consent_timeout_seconds: msg.consent_timeout_seconds || 30,
          frame_interval_seconds: msg.frame_interval_seconds || 2,
          max_duration_seconds: msg.max_duration_seconds || 900,
        });
      case 'screen_stop':
        this.screenConsentResponse = null;
        return this.screenManager.handleHeartbeat(null);
      default:
        break;
    }
  }

  connectPipe() {
    if (this.stopping) return;
    const sock = net.connect(this.pipeName);
    this.socket = sock;

    sock.on('connect', () => {
      logger.info(`Session helper connected to service pipe (session=${this.sessionId})`);
      this.send({ type: 'helper_heartbeat', session_id: this.sessionId, timestamp: Date.now() });
    });

    const rl = readline.createInterface({ input: sock });
    rl.on('line', (line) => {
      try {
        const msg = JSON.parse(line);
        this.handleDirective(msg);
      } catch {}
    });

    sock.on('error', () => {});
    sock.on('close', () => {
      if (this.socket === sock) this.socket = null;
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
    this.closeCurrentActivity(new Date());
    this.stopLockOverlay();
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
