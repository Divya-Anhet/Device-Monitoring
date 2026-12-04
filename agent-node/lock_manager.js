const fs = require('fs');
const path = require('path');
const { spawn, execSync } = require('child_process');
const logger = require('./logger');

const DEFAULT_LOCK_MESSAGE = 'This device has been locked by your administrator';
const WATCHDOG_INTERVAL_MS = 3000;

class LockManager {
  constructor(options = {}) {
    this.baseDir = options.baseDir || __dirname;
    this.stateFile = options.stateFile || path.join(this.baseDir, 'lock_state.json');
    this.signalFile = options.signalFile || path.join(this.baseDir, 'unlock.signal');
    this.overlayScript = options.overlayScript || path.join(this.baseDir, 'lock_overlay.ps1');
    this.config = options.config || {};
    this.isMockMode = Boolean(options.isMockMode);
    this.onLockChange = typeof options.onLockChange === 'function' ? options.onLockChange : null;

    // Dependency hooks for unit testing
    this.spawnFn = options.spawnFn || spawn;
    this.killFn = options.killFn || ((pid) => this.defaultKillTree(pid));
    this.isProcessAliveFn = options.isProcessAliveFn || ((pid) => this.defaultIsProcessAlive(pid));

    this.adminLocked = false;
    this.lockMessage = DEFAULT_LOCK_MESSAGE;
    this.overlayPid = null;
    this.mockOverlayRunning = false;
    this.watchdogTimer = null;
    this.lastActivityState = null;
  }

  defaultIsProcessAlive(pid) {
    if (!pid || typeof pid !== 'number') return false;
    try {
      process.kill(pid, 0);
      return true;
    } catch (err) {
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
    } catch (err) {
      // Process may have already exited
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

  getEmergencyUnlockPath() {
    const filename = this.config?.emergency_unlock_file;
    if (!filename || typeof filename !== 'string') return null;
    const trimmed = path.basename(filename.trim());
    if (!trimmed) return null;
    return path.join(this.baseDir, trimmed);
  }

  isEmergencyUnlockActive() {
    const emergencyPath = this.getEmergencyUnlockPath();
    if (!emergencyPath) return false;
    try {
      return fs.existsSync(emergencyPath);
    } catch {
      return false;
    }
  }

  loadState() {
    try {
      if (fs.existsSync(this.stateFile)) {
        const parsed = JSON.parse(fs.readFileSync(this.stateFile, 'utf8'));
        return {
          admin_locked: Boolean(parsed.admin_locked),
          lock_message: parsed.lock_message || DEFAULT_LOCK_MESSAGE,
        };
      }
    } catch (err) {
      logger.warn('Failed to parse lock_state.json', err.message);
    }
    return { admin_locked: false, lock_message: DEFAULT_LOCK_MESSAGE };
  }

  saveState(adminLocked, lockMessage) {
    try {
      fs.writeFileSync(
        this.stateFile,
        JSON.stringify(
          {
            admin_locked: Boolean(adminLocked),
            lock_message: lockMessage || DEFAULT_LOCK_MESSAGE,
            updated_at: new Date().toISOString(),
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
      fs.writeFileSync(this.signalFile, new Date().toISOString(), 'utf8');
    } catch (err) {
      logger.warn('Failed to write unlock.signal', err.message);
    }
  }

  startOverlay(lockMessage) {
    const msg = lockMessage || this.lockMessage || DEFAULT_LOCK_MESSAGE;
    this.removeSignalFile();

    if (this.isMockMode) {
      this.mockOverlayRunning = true;
      this.overlayPid = 999999;
      logger.info(`[Mock] Started admin lock overlay: "${msg}"`);
      return;
    }

    const child = this.spawnFn(
      'powershell.exe',
      [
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
      ],
      {
        detached: false,
        stdio: 'ignore',
        windowsHide: true,
      }
    );

    if (child && typeof child.on === 'function') {
      child.on('exit', () => {
        if (this.overlayPid === child.pid) {
          this.overlayPid = null;
        }
      });
    }

    this.overlayPid = child?.pid ?? null;
    logger.info(`Started admin lock overlay (PID: ${this.overlayPid})`);
  }

  stopOverlay() {
    this.writeSignalFile();

    if (this.isMockMode) {
      this.mockOverlayRunning = false;
      this.overlayPid = null;
      logger.info('[Mock] Stopped admin lock overlay');
      return;
    }

    if (this.overlayPid) {
      const pid = this.overlayPid;
      this.overlayPid = null;
      this.killFn(pid);
      logger.info(`Stopped admin lock overlay (PID: ${pid})`);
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
    await this.reconcile(saved.admin_locked, saved.lock_message);
  }

  async reconcile(adminLocked, lockMessage = DEFAULT_LOCK_MESSAGE) {
    let effectiveLocked = Boolean(adminLocked);
    const msg = lockMessage || DEFAULT_LOCK_MESSAGE;

    if (effectiveLocked && this.isEmergencyUnlockActive()) {
      logger.warn('Emergency unlock file detected — forcing unlock override.');
      effectiveLocked = false;
    }

    this.adminLocked = effectiveLocked;
    this.lockMessage = msg;
    this.saveState(effectiveLocked, msg);

    const running = this.isOverlayRunning();

    if (effectiveLocked) {
      if (!running) {
        this.startOverlay(msg);
      }
      this.emitLockTransition(true);
    } else {
      if (running) {
        this.stopOverlay();
      }
      this.emitLockTransition(false);
    }
  }

  startWatchdog() {
    if (this.watchdogTimer) clearInterval(this.watchdogTimer);
    this.watchdogTimer = setInterval(() => {
      try {
        if (this.isEmergencyUnlockActive()) {
          if (this.adminLocked || this.isOverlayRunning()) {
            this.reconcile(false, this.lockMessage);
          }
          return;
        }

        if (this.adminLocked && !this.isOverlayRunning()) {
          logger.warn('Watchdog detected lock overlay closed unexpectedly. Restarting...');
          this.startOverlay(this.lockMessage);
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
  }

  shutdown() {
    this.stopWatchdog();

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
