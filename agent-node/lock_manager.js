const crypto = require('crypto');
const fs = require('fs');
const http = require('http');
const path = require('path');
const { spawn, execSync } = require('child_process');
const logger = require('./logger');
const OfflineUnlockCrypto = require('./offline_unlock_crypto');
const { DpapiSecretStore } = require('./secret_store');
const { OfflineUnlockQueue } = require('./offline_unlock_queue');

const DEFAULT_LOCK_MESSAGE = 'This device has been locked by your administrator';
const WATCHDOG_INTERVAL_MS = 1500;

/**
 * Manages Windows workstation lock overlays, offline grace locking, and local HMAC
 * challenge-response offline unlock.
 *
 * Security & Tamper Limits:
 * - Admin lock (`adminLocked`) is stored separately from local offline grace lock (`graceLocked`).
 * - Legacy plain emergency_unlock.txt bypass has been removed; unlocking while locked requires
 *   either a server-authorized unlock or a valid 8-digit HMAC challenge-response verified here in Node.
 * - Production upgrade note: Running the agent as a non-elevated per-user process lets a local
 *   Administrator (or same-user Task Manager) kill node.exe / powershell.exe. Production deployments
 *   should run core enforcement inside a LocalSystem Windows Service with ACL / PPL tamper protection
 *   and Credential Provider / Winlogon integration.
 */
class LockManager {
  constructor(options = {}) {
    this.baseDir = options.baseDir || __dirname;
    this.stateFile = options.stateFile || path.join(this.baseDir, 'lock_state.json');
    this.signalFile = options.signalFile || path.join(this.baseDir, 'unlock.signal');
    this.overlayScript = options.overlayScript || path.join(this.baseDir, 'lock_overlay.ps1');
    this.config = options.config || {};
    this.isMockMode = Boolean(options.isMockMode);
    this.onLockChange = typeof options.onLockChange === 'function' ? options.onLockChange : null;

    this.secretStore = options.secretStore || new DpapiSecretStore({ baseDir: this.baseDir });
    this.offlineUnlockQueue =
      options.offlineUnlockQueue || new OfflineUnlockQueue({ baseDir: this.baseDir });
    this.checkReachableFn =
      typeof options.checkReachableFn === 'function'
        ? options.checkReachableFn
        : async () => false;
    this.nowFn = typeof options.nowFn === 'function' ? options.nowFn : () => Date.now();

    // Dependency hooks for unit testing
    this.spawnFn = options.spawnFn || spawn;
    this.killFn = options.killFn || ((pid) => this.defaultKillTree(pid));
    this.isProcessAliveFn = options.isProcessAliveFn || ((pid) => this.defaultIsProcessAlive(pid));
    this.enableIpcServer =
      options.enableIpcServer !== undefined
        ? Boolean(options.enableIpcServer)
        : !options.spawnFn && !this.isMockMode;
    this.cleanupOrphanOverlaysFn =
      typeof options.cleanupOrphanOverlaysFn === 'function'
        ? options.cleanupOrphanOverlaysFn
        : !options.spawnFn && !this.isMockMode
        ? (excludePid) => this.defaultCleanupOrphanOverlays(excludePid)
        : () => 0;

    const storedSecret =
      typeof options.deviceSecret === 'string'
        ? {
            deviceSecret: options.deviceSecret,
            offlineGraceSeconds:
              options.offlineGraceSeconds || OfflineUnlockCrypto.DEFAULT_OFFLINE_GRACE_SECONDS,
          }
        : this.secretStore.load();

    this.deviceSecret = storedSecret.deviceSecret || '';
    this.offlineGraceSeconds =
      storedSecret.offlineGraceSeconds || OfflineUnlockCrypto.DEFAULT_OFFLINE_GRACE_SECONDS;

    this.adminLocked = false;
    this.graceLocked = false;
    this.offlineGraceLockEnabled = Boolean(options.offlineGraceLockEnabled ?? false);
    this.serverReachable = options.serverReachable !== undefined ? Boolean(options.serverReachable) : true;
    this.reachabilityFailureThreshold =
      Number.isInteger(options.reachabilityFailureThreshold) && options.reachabilityFailureThreshold > 0
        ? options.reachabilityFailureThreshold
        : 3;
    this.consecutiveReachabilityFailures = 0;
    this.lockMessage = DEFAULT_LOCK_MESSAGE;
    this.graceLockMessage = '';
    this.offlineChallenge = '';
    this.offlineFailedAttempts = 0;
    this.offlineLockoutUntilMs = 0;
    this.lastSuccessfulHeartbeatAt = 0;
    this.lastStatusMessage = '';
    this.reachabilityProbeInFlight = false;
    this.lastProbeAt = 0;

    this.overlayPid = null;
    this.mockOverlayRunning = false;
    this.watchdogTimer = null;
    this.respawnTimer = null;
    this.shuttingDownFlag = false;
    this.lastActivityState = null;

    this.ipcServer = null;
    this.ipcPort = null;
    this.ipcToken = crypto.randomBytes(24).toString('hex');
  }

  get effectiveLocked() {
    return Boolean(this.adminLocked || this.graceLocked);
  }

  hasSecret() {
    return Boolean(this.deviceSecret && this.deviceSecret.length > 0);
  }

  reloadSecretStore() {
    const loaded = this.secretStore.load();
    this.deviceSecret = loaded.deviceSecret || '';
    this.offlineGraceSeconds =
      loaded.offlineGraceSeconds || OfflineUnlockCrypto.DEFAULT_OFFLINE_GRACE_SECONDS;
  }

  setOfflineGraceLockEnabled(enabled) {
    this.offlineGraceLockEnabled = Boolean(enabled);
    if (!this.offlineGraceLockEnabled && this.graceLocked) {
      this.graceLocked = false;
      this.graceLockMessage = '';
      if (!this.adminLocked && this.isOverlayRunning()) {
        this.stopOverlay();
      }
      this.persistCurrentState();
    }
  }

  setOfflineGraceSeconds(seconds) {
    const safe = parseInt(seconds, 10);
    if (!Number.isFinite(safe) || safe <= 0) return;
    this.offlineGraceSeconds = safe;
    this.secretStore.updateOfflineGraceSeconds(safe);
  }

  defaultIsProcessAlive(pid) {
    if (!pid || typeof pid !== 'number') return false;
    try {
      process.kill(pid, 0);
      return true;
    } catch {
      return false;
    }
  }

  defaultKillTree(pid) {
    if (!pid) return;
    try {
      if (process.platform === 'win32') {
        execSync(`taskkill /PID ${pid} /T /F`, { stdio: 'ignore' });
      } else {
        process.kill(pid, 'SIGTERM');
      }
    } catch {
      // Process may have already exited
    }
  }

  defaultCleanupOrphanOverlays(excludePid = this.overlayPid) {
    if (process.platform !== 'win32') return 0;
    const excludeClause =
      Number.isInteger(excludePid) && excludePid > 0 ? ` -and $_.ProcessId -ne ${excludePid}` : '';
    const psCmd =
      `$killed = 0; ` +
      `Get-CimInstance Win32_Process | Where-Object { ` +
      `($_.Name -match 'powershell|pwsh') -and $_.CommandLine -like '*lock_overlay.ps1*'${excludeClause} ` +
      `} | ForEach-Object { ` +
      `Stop-Process -Id $_.ProcessId -Force -ErrorAction SilentlyContinue; $killed++ ` +
      `}; Write-Output $killed`;
    try {
      const out = execSync(
        `powershell.exe -NoProfile -ExecutionPolicy Bypass -Command "${psCmd}"`,
        { encoding: 'utf8', timeout: 5000, windowsHide: true, stdio: ['ignore', 'pipe', 'ignore'] }
      );
      const killed = parseInt(String(out || '').trim(), 10) || 0;
      if (killed > 0) {
        logger.warn(`Terminated ${killed} orphan lock overlay process(es) before starting new overlay`);
      }
      return killed;
    } catch (err) {
      logger.warn('Failed to clean up orphan lock overlay processes', err.message);
      return 0;
    }
  }

  isOverlayRunning() {
    if (this.isMockMode) {
      return this.mockOverlayRunning;
    }
    if (!this.overlayPid) return false;
    const alive = this.isProcessAliveFn(this.overlayPid);
    if (!alive) {
      this.overlayPid = null;
    }
    return alive;
  }

  loadState() {
    try {
      if (fs.existsSync(this.stateFile)) {
        const parsed = JSON.parse(fs.readFileSync(this.stateFile, 'utf8'));
        return {
          admin_locked: Boolean(parsed.admin_locked),
          grace_locked: Boolean(parsed.grace_locked),
          lock_message: parsed.lock_message || DEFAULT_LOCK_MESSAGE,
          grace_lock_message: parsed.grace_lock_message || '',
          offline_challenge:
            typeof parsed.offline_challenge === 'string' ? parsed.offline_challenge : '',
          offline_failed_attempts: Number.isInteger(parsed.offline_failed_attempts)
            ? parsed.offline_failed_attempts
            : 0,
          offline_lockout_until_ms:
            typeof parsed.offline_lockout_until_ms === 'number'
              ? parsed.offline_lockout_until_ms
              : 0,
          last_successful_heartbeat_at:
            typeof parsed.last_successful_heartbeat_at === 'number'
              ? parsed.last_successful_heartbeat_at
              : 0,
        };
      }
    } catch (err) {
      logger.warn('Failed to parse lock_state.json', err.message);
    }
    return {
      admin_locked: false,
      grace_locked: false,
      lock_message: DEFAULT_LOCK_MESSAGE,
      grace_lock_message: '',
      offline_challenge: '',
      offline_failed_attempts: 0,
      offline_lockout_until_ms: 0,
      last_successful_heartbeat_at: 0,
    };
  }

  persistCurrentState() {
    try {
      fs.writeFileSync(
        this.stateFile,
        JSON.stringify(
          {
            admin_locked: Boolean(this.adminLocked),
            grace_locked: Boolean(this.graceLocked),
            lock_message: this.lockMessage || DEFAULT_LOCK_MESSAGE,
            grace_lock_message: this.graceLockMessage || '',
            offline_challenge: this.offlineChallenge || '',
            offline_failed_attempts: this.offlineFailedAttempts || 0,
            offline_lockout_until_ms: this.offlineLockoutUntilMs || 0,
            last_successful_heartbeat_at: this.lastSuccessfulHeartbeatAt || 0,
            updated_at: new Date(this.nowFn()).toISOString(),
          },
          null,
          2
        ),
        'utf8'
      );
    } catch (err) {
      logger.error('Failed to persist lock_state.json', err.message);
    }
  }

  saveState(adminLocked, lockMessage = DEFAULT_LOCK_MESSAGE) {
    this.adminLocked = Boolean(adminLocked);
    this.lockMessage = lockMessage || DEFAULT_LOCK_MESSAGE;
    this.persistCurrentState();
  }

  getOrCreateChallenge() {
    if (/^\d{6}$/.test(this.offlineChallenge)) {
      return this.offlineChallenge;
    }
    this.offlineChallenge = OfflineUnlockCrypto.generateChallenge();
    this.persistCurrentState();
    return this.offlineChallenge;
  }

  rotateChallenge() {
    this.offlineChallenge = OfflineUnlockCrypto.generateChallenge();
    this.persistCurrentState();
    return this.offlineChallenge;
  }

  getActiveMessage() {
    if (this.adminLocked) {
      return this.lockMessage || DEFAULT_LOCK_MESSAGE;
    }
    return (
      this.graceLockMessage ||
      `Offline grace period (${this.offlineGraceSeconds}s) exceeded. Reconnect or enter an administrator unlock code.`
    );
  }

  getOverlayUiState() {
    const now = this.nowFn();
    const normalized = OfflineUnlockCrypto.normalizeAttemptState(
      {
        failedAttempts: this.offlineFailedAttempts,
        lockoutUntilMs: this.offlineLockoutUntilMs,
      },
      now
    );
    if (
      normalized.failedAttempts !== this.offlineFailedAttempts ||
      normalized.lockoutUntilMs !== this.offlineLockoutUntilMs
    ) {
      this.offlineFailedAttempts = normalized.failedAttempts;
      this.offlineLockoutUntilMs = normalized.lockoutUntilMs;
      this.persistCurrentState();
    }

    const lockoutRemainingSeconds = OfflineUnlockCrypto.lockoutRemainingSeconds(
      this.offlineLockoutUntilMs,
      now
    );

    const hasSecret = this.hasSecret();
    const showOfflineUnlock = OfflineUnlockCrypto.shouldShowOfflineUnlockCard({
      adminLocked: this.adminLocked,
      graceLocked: this.graceLocked,
      serverReachable: this.serverReachable,
      graceLockEnabled: this.offlineGraceLockEnabled,
    });
    const challenge = hasSecret && this.effectiveLocked ? this.getOrCreateChallenge() : '';
    return {
      locked: this.effectiveLocked,
      admin_locked: this.adminLocked,
      grace_locked: this.graceLocked,
      server_reachable: this.serverReachable,
      show_offline_unlock: showOfflineUnlock,
      online_notice: showOfflineUnlock
        ? ''
        : 'Device is online. Ask your administrator to unlock from the dashboard.',
      lock_title: this.adminLocked ? 'Device Locked by Administrator' : 'Offline Grace Lock Active',
      lock_message: this.getActiveMessage(),
      has_secret: hasSecret,
      challenge,
      attempts_remaining: Math.max(
        0,
        OfflineUnlockCrypto.MAX_FAILED_ATTEMPTS - this.offlineFailedAttempts
      ),
      lockout_remaining_seconds: lockoutRemainingSeconds,
      status_message: this.lastStatusMessage,
    };
  }

  setServerReachable(isReachable, { immediate = false } = {}) {
    const reachable = Boolean(isReachable);
    if (reachable) {
      this.consecutiveReachabilityFailures = 0;
      this.serverReachable = true;
      return;
    }

    if (immediate) {
      this.consecutiveReachabilityFailures = this.reachabilityFailureThreshold;
    } else {
      this.consecutiveReachabilityFailures += 1;
      if (this.consecutiveReachabilityFailures < this.reachabilityFailureThreshold) {
        return;
      }
    }

    if (this.serverReachable !== false) {
      this.serverReachable = false;
      if (this.lastStatusMessage.startsWith('Device is online')) {
        this.lastStatusMessage = '';
      }
    }
  }

  ensureIpcServer() {
    if (!this.enableIpcServer) return Promise.resolve(null);
    if (this.ipcServer && this.ipcPort) return Promise.resolve(this.ipcPort);

    return new Promise((resolve) => {
      const server = http.createServer(async (req, res) => {
        const tokenHeader = req.headers['x-agent-ipc-token'];
        if (tokenHeader !== this.ipcToken) {
          res.writeHead(403, { 'Content-Type': 'application/json' });
          res.end(JSON.stringify({ error: 'Forbidden' }));
          return;
        }

        if (req.method === 'GET' && req.url === '/state') {
          res.writeHead(200, { 'Content-Type': 'application/json' });
          res.end(JSON.stringify(this.getOverlayUiState()));
          return;
        }

        if (req.method === 'POST' && req.url === '/verify') {
          let body = '';
          req.on('data', (chunk) => {
            body += chunk;
            if (body.length > 4096) req.destroy();
          });
          req.on('end', async () => {
            try {
              const parsed = JSON.parse(body || '{}');
              const outcome = await this.submitOfflineCode(parsed.code || '');
              res.writeHead(200, { 'Content-Type': 'application/json' });
              res.end(
                JSON.stringify({
                  ...outcome,
                  state: this.getOverlayUiState(),
                })
              );
            } catch (err) {
              res.writeHead(400, { 'Content-Type': 'application/json' });
              res.end(JSON.stringify({ ok: false, message: 'Invalid request' }));
            }
          });
          return;
        }

        res.writeHead(404, { 'Content-Type': 'application/json' });
        res.end(JSON.stringify({ error: 'Not found' }));
      });

      server.on('error', (err) => {
        logger.warn('Lock overlay IPC server error', err.message);
        resolve(null);
      });

      server.listen(0, '127.0.0.1', () => {
        const addr = server.address();
        this.ipcServer = server;
        this.ipcPort = addr && typeof addr === 'object' ? addr.port : null;
        resolve(this.ipcPort);
      });
    });
  }

  closeIpcServer() {
    if (this.ipcServer) {
      try {
        this.ipcServer.close();
      } catch {}
      this.ipcServer = null;
      this.ipcPort = null;
    }
  }

  removeSignalFile() {
    try {
      if (fs.existsSync(this.signalFile)) {
        fs.unlinkSync(this.signalFile);
      }
    } catch (err) {
      logger.warn('Failed to remove stale unlock.signal', err.message);
    }
  }

  writeSignalFile() {
    try {
      fs.writeFileSync(this.signalFile, new Date(this.nowFn()).toISOString(), 'utf8');
    } catch (err) {
      logger.warn('Failed to write unlock.signal', err.message);
    }
  }

  clearRespawnTimer() {
    if (this.respawnTimer) {
      clearTimeout(this.respawnTimer);
      this.respawnTimer = null;
    }
  }

  startOverlay(lockMessage) {
    const msg = lockMessage || this.getActiveMessage();
    this.removeSignalFile();

    if (this.isMockMode) {
      this.mockOverlayRunning = true;
      this.overlayPid = 999999;
      logger.info(`[Mock] Started admin lock overlay: "${msg}"`);
      return;
    }

    this.cleanupOrphanOverlaysFn(this.overlayPid);

    const args = [
      '-NoProfile',
      '-ExecutionPolicy',
      'Bypass',
      '-WindowStyle',
      'Hidden',
      '-STA',
      '-File',
      this.overlayScript,
      '-Message',
      msg,
      '-SignalFile',
      this.signalFile,
    ];

    if (this.ipcPort) {
      args.push('-IpcUrl', `http://127.0.0.1:${this.ipcPort}`, '-IpcToken', this.ipcToken);
    }

    const child = this.spawnFn('powershell.exe', args, {
      detached: false,
      stdio: 'ignore',
      windowsHide: true,
    });

    if (child && typeof child.on === 'function') {
      child.on('exit', () => {
        if (this.overlayPid === child.pid) {
          this.overlayPid = null;
        }
        if (this.effectiveLocked && !this.shuttingDownFlag) {
          logger.warn('Lock overlay exited unexpectedly while locked; respawning...');
          this.clearRespawnTimer();
          this.respawnTimer = setTimeout(() => {
            this.respawnTimer = null;
            if (this.effectiveLocked && !this.shuttingDownFlag && !this.isOverlayRunning()) {
              this.startOverlay(this.getActiveMessage());
            }
          }, 300);
        }
      });
    }

    this.overlayPid = child?.pid ?? null;
    logger.info(`Started lock overlay (PID: ${this.overlayPid})`);
  }

  stopOverlay() {
    this.clearRespawnTimer();
    this.writeSignalFile();

    if (this.isMockMode) {
      this.mockOverlayRunning = false;
      this.overlayPid = null;
      logger.info('[Mock] Stopped lock overlay');
      return;
    }

    if (this.overlayPid) {
      const pid = this.overlayPid;
      this.overlayPid = null;
      this.killFn(pid);
      logger.info(`Stopped lock overlay (PID: ${pid})`);
    }
  }

  emitLockTransition(isLocked) {
    if (this.lastActivityState === isLocked) return;
    this.lastActivityState = isLocked;
    if (this.onLockChange) {
      this.onLockChange(isLocked ? 'lock' : 'unlock');
    }
  }

  async initFromSavedState() {
    const saved = this.loadState();
    this.adminLocked = saved.admin_locked;
    this.graceLocked = saved.grace_locked;
    this.lockMessage = saved.lock_message || DEFAULT_LOCK_MESSAGE;
    this.graceLockMessage = saved.grace_lock_message || '';
    this.offlineChallenge = saved.offline_challenge || '';
    this.offlineFailedAttempts = saved.offline_failed_attempts || 0;
    this.offlineLockoutUntilMs = saved.offline_lockout_until_ms || 0;
    this.lastSuccessfulHeartbeatAt = saved.last_successful_heartbeat_at || 0;

    // Terminate any lingering lock_overlay.ps1 from a prior agent instance/reinstall
    this.cleanupOrphanOverlaysFn(this.overlayPid);

    if (!this.offlineGraceLockEnabled && this.graceLocked) {
      this.graceLocked = false;
      this.graceLockMessage = '';
      this.persistCurrentState();
    }

    if (this.effectiveLocked) {
      if (this.hasSecret()) {
        this.getOrCreateChallenge();
      }
      await this.ensureIpcServer();
      if (!this.isOverlayRunning()) {
        this.startOverlay(this.getActiveMessage());
      }
      this.emitLockTransition(this.adminLocked);
      if (this.adminLocked && !this.graceLocked && !this.isMockMode) {
        Promise.resolve(this.checkReachableFn())
          .then((reachable) => this.setServerReachable(reachable))
          .catch(() => {});
      }
    }
  }

  recordHeartbeatSuccess(nowMs = this.nowFn()) {
    this.lastSuccessfulHeartbeatAt = nowMs;
    this.persistCurrentState();
  }

  /** Reconciles server-authoritative admin_locked state without clearing graceLocked. */
  async reconcile(adminLocked, lockMessage = DEFAULT_LOCK_MESSAGE) {
    const wasEffective = this.effectiveLocked;
    const nextAdminLocked = Boolean(adminLocked);
    const msg = lockMessage || DEFAULT_LOCK_MESSAGE;

    this.adminLocked = nextAdminLocked;
    this.lockMessage = msg;

    if (!nextAdminLocked) {
      this.lastStatusMessage = '';
      if (!this.effectiveLocked) {
        this.offlineFailedAttempts = 0;
        this.offlineLockoutUntilMs = 0;
        this.rotateChallenge();
        if (this.isOverlayRunning()) {
          this.stopOverlay();
        }
      }
      this.persistCurrentState();
      this.emitLockTransition(false);
      return;
    }

    if (!wasEffective && this.hasSecret()) {
      this.getOrCreateChallenge();
    }
    this.persistCurrentState();

    await this.ensureIpcServer();
    if (!this.isOverlayRunning()) {
      this.startOverlay(this.getActiveMessage());
    }
    this.emitLockTransition(true);
  }

  /** Engages local offline-grace lock without ever altering adminLocked. */
  async applyGraceLock() {
    const wasEffective = this.effectiveLocked;
    this.graceLocked = true;
    this.graceLockMessage = `Offline grace period (${this.offlineGraceSeconds}s) exceeded. Reconnect or enter an administrator unlock code.`;

    if (!wasEffective && this.hasSecret()) {
      this.getOrCreateChallenge();
    }
    this.persistCurrentState();

    await this.ensureIpcServer();
    if (!this.isOverlayRunning()) {
      this.startOverlay(this.getActiveMessage());
    }
    logger.warn('Offline grace lock activated locally (admin_locked unchanged)');
  }

  /** Clears ONLY local graceLocked on heartbeat success; preserves adminLocked. */
  async clearGraceLock() {
    if (!this.graceLocked) return;
    this.graceLocked = false;
    this.graceLockMessage = '';
    this.lastStatusMessage = '';

    if (!this.adminLocked) {
      this.offlineFailedAttempts = 0;
      this.offlineLockoutUntilMs = 0;
      this.rotateChallenge();
      if (this.isOverlayRunning()) {
        this.stopOverlay();
      }
    }
    this.persistCurrentState();
    logger.info('Cleared local offline grace lock after heartbeat success');
  }

  async evaluateGraceTimeout(nowMs = this.nowFn()) {
    if (!this.offlineGraceLockEnabled) {
      return false;
    }
    if (
      OfflineUnlockCrypto.isGraceExpired(
        this.lastSuccessfulHeartbeatAt,
        nowMs,
        this.offlineGraceSeconds,
        this.offlineGraceLockEnabled
      )
    ) {
      if (!this.graceLocked) {
        await this.applyGraceLock();
      }
      return true;
    }
    return false;
  }

  async submitOfflineCode(enteredCode) {
    if (!this.hasSecret()) {
      this.lastStatusMessage = 'Offline unlock disabled — re-enroll required.';
      return { ok: false, reason: 'reenroll_required', message: this.lastStatusMessage };
    }

    const now = this.nowFn();
    const currentState = {
      failedAttempts: this.offlineFailedAttempts,
      lockoutUntilMs: this.offlineLockoutUntilMs,
    };
    const normalizedState = OfflineUnlockCrypto.normalizeAttemptState(currentState, now);
    if (normalizedState.lockoutUntilMs > now) {
      const rem = OfflineUnlockCrypto.lockoutRemainingSeconds(normalizedState.lockoutUntilMs, now);
      this.lastStatusMessage = `Too many wrong attempts. Try again in ${rem}s.`;
      return { ok: false, reason: 'locked_out', remainingSeconds: rem, message: this.lastStatusMessage };
    }

    const normalizedCode = typeof enteredCode === 'string' ? enteredCode.trim() : '';
    if (!/^\d{8}$/.test(normalizedCode)) {
      this.lastStatusMessage = 'Enter the 8-digit unlock code.';
      return { ok: false, reason: 'validation_error', message: this.lastStatusMessage };
    }

    // Do not allow an offline code to override an admin lock when server is reachable
    if (this.adminLocked && (await this.checkReachableFn())) {
      this.setServerReachable(true);
      this.lastStatusMessage = 'Device is online — ask your administrator to unlock from the dashboard.';
      logger.info('Rejected offline unlock attempt because server is reachable');
      return { ok: false, reason: 'online_admin_lock', message: this.lastStatusMessage };
    }

    const challenge = this.getOrCreateChallenge();
    const matched = OfflineUnlockCrypto.verifyCode(challenge, this.deviceSecret, normalizedCode);
    const decision = OfflineUnlockCrypto.evaluateAttempt(normalizedState, matched, now);

    if (decision.status === 'invalid') {
      this.offlineFailedAttempts = decision.nextState.failedAttempts;
      this.offlineLockoutUntilMs = decision.nextState.lockoutUntilMs;
      this.lastStatusMessage = `Incorrect code. ${decision.attemptsRemaining} attempt(s) remaining.`;
      this.persistCurrentState();
      logger.info('Invalid offline unlock attempt');
      return {
        ok: false,
        reason: 'invalid_code',
        attemptsRemaining: decision.attemptsRemaining,
        message: this.lastStatusMessage,
      };
    }

    if (decision.status === 'locked_out') {
      this.offlineFailedAttempts = decision.nextState.failedAttempts;
      this.offlineLockoutUntilMs = decision.nextState.lockoutUntilMs;
      this.lastStatusMessage = `Too many wrong attempts. Try again in ${decision.remainingSeconds}s.`;
      this.persistCurrentState();
      logger.info('Max wrong offline unlock attempts reached; lockout enabled for 60s');
      return {
        ok: false,
        reason: 'locked_out',
        remainingSeconds: decision.remainingSeconds,
        message: this.lastStatusMessage,
      };
    }

    // Verified offline unlock
    this.adminLocked = false;
    this.graceLocked = false;
    this.graceLockMessage = '';
    this.offlineFailedAttempts = 0;
    this.offlineLockoutUntilMs = 0;
    this.lastSuccessfulHeartbeatAt = now;
    this.lastStatusMessage = 'Unlocked.';
    this.rotateChallenge();
    this.persistCurrentState();

    this.offlineUnlockQueue.enqueue(now, 'hmac_challenge');

    if (this.isOverlayRunning()) {
      this.stopOverlay();
    }
    this.emitLockTransition(false);

    logger.info('Verified offline HMAC unlock locally; queued unlock event for reconnect sync');
    return { ok: true, reason: 'unlocked', message: 'Device unlocked offline.' };
  }

  startWatchdog() {
    if (this.watchdogTimer) clearInterval(this.watchdogTimer);
    this.watchdogTimer = setInterval(() => {
      try {
        if (this.effectiveLocked && !this.shuttingDownFlag && !this.isOverlayRunning()) {
          logger.warn('Watchdog detected lock overlay closed unexpectedly. Restarting...');
          this.startOverlay(this.getActiveMessage());
        }

        const now = this.nowFn();
        if (
          this.adminLocked &&
          !this.graceLocked &&
          !this.isMockMode &&
          !this.shuttingDownFlag &&
          !this.reachabilityProbeInFlight &&
          now - this.lastProbeAt >= 3000
        ) {
          this.reachabilityProbeInFlight = true;
          this.lastProbeAt = now;
          Promise.resolve(this.checkReachableFn())
            .then((reachable) => {
              this.setServerReachable(reachable);
            })
            .catch(() => {
              this.setServerReachable(false);
            })
            .finally(() => {
              this.reachabilityProbeInFlight = false;
            });
        }
      } catch (err) {
        logger.error('Lock watchdog error', err.message);
      }
    }, WATCHDOG_INTERVAL_MS);
  }

  stopWatchdog() {
    if (this.watchdogTimer) {
      clearInterval(this.watchdogTimer);
      this.watchdogTimer = null;
    }
    this.clearRespawnTimer();
  }

  shutdown() {
    this.shuttingDownFlag = true;
    this.stopWatchdog();
    this.closeIpcServer();

    if (process.env.KEEP_OVERLAY_ON_EXIT === 'true') {
      logger.info('KEEP_OVERLAY_ON_EXIT=true; leaving lock overlay running.');
      return;
    }

    if (this.isOverlayRunning()) {
      this.stopOverlay();
    }
  }
}

module.exports = {
  LockManager,
  DEFAULT_LOCK_MESSAGE,
  WATCHDOG_INTERVAL_MS,
};
