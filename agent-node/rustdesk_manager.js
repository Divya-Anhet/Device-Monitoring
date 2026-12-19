const crypto = require('crypto');
const fs = require('fs');
const path = require('path');
const { execFileSync, spawn } = require('child_process');
const logger = require('./logger');

const RUSTDESK_EXE = 'C:\\Program Files\\RustDesk\\rustdesk.exe';

class RustDeskManager {
  constructor(options = {}) {
    this.api = options.apiClient;
    this.baseDir = options.baseDir || __dirname;
    this.serverHost = options.serverHost || 'deicemonitoring.duckdns.org';
    this.publicKey = options.publicKey || '';
    this.bannerScript = options.bannerScript || path.join(this.baseDir, 'remote_banner.ps1');
    this.consentScript = options.consentScript || path.join(this.baseDir, 'remote_consent.ps1');
    this.isMockMode = Boolean(options.isMockMode);
    this.activeSessionId = null;
    this.bannerProcess = null;
  }

  isInstalled() {
    if (this.isMockMode) return true;
    return fs.existsSync(RUSTDESK_EXE);
  }

  isServiceRunning() {
    if (this.isMockMode) return true;
    if (process.platform !== 'win32') return false;
    try {
      const out = execFileSync('sc.exe', ['query', 'RustDesk'], { encoding: 'utf8', windowsHide: true });
      return /STATE\s*:\s*4\s+RUNNING/i.test(out);
    } catch {
      return false;
    }
  }

  isReady() {
    return this.isInstalled() && this.isServiceRunning();
  }

  ensureRunning() {
    if (this.isMockMode || process.platform !== 'win32') return;
    if (!this.isServiceRunning() && this.isInstalled()) {
      try {
        execFileSync('sc.exe', ['start', 'RustDesk'], { stdio: 'ignore', windowsHide: true });
      } catch (err) {
        logger.warn('Could not start RustDesk service:', err.message);
      }
    }
  }

  getRustDeskId() {
    if (this.isMockMode) return '123456789';
    const out = execFileSync(RUSTDESK_EXE, ['--get-id'], { encoding: 'utf8', windowsHide: true }).trim();
    if (!out) throw new Error('RustDesk --get-id returned empty output');
    return out;
  }

  setSessionPassword(password) {
    if (this.isMockMode) return;
    execFileSync(RUSTDESK_EXE, ['--password', password], { stdio: 'ignore', windowsHide: true });
  }

  rotatePassword() {
    if (!this.isInstalled()) return;
    const rotated = crypto.randomBytes(16).toString('hex');
    try {
      this.setSessionPassword(rotated);
    } catch (err) {
      logger.warn('Failed to rotate RustDesk password:', err.message);
    }
  }

  promptConsent(adminName) {
    if (this.isMockMode) return Promise.resolve(true);
    return new Promise((resolve) => {
      const child = spawn(
        'powershell.exe',
        ['-NoProfile', '-ExecutionPolicy', 'Bypass', '-STA', '-File', this.consentScript, '-AdminName', adminName || 'Administrator'],
        { stdio: ['ignore', 'pipe', 'ignore'], windowsHide: true }
      );
      let out = '';
      child.stdout.on('data', (c) => { out += c.toString(); });
      child.on('close', () => resolve(out.trim().toUpperCase() === 'ALLOW'));
      child.on('error', () => resolve(false));
    });
  }

  showBanner(adminName) {
    this.hideBanner();
    if (this.isMockMode || process.platform !== 'win32') return;
    this.bannerProcess = spawn(
      'powershell.exe',
      ['-NoProfile', '-ExecutionPolicy', 'Bypass', '-STA', '-WindowStyle', 'Hidden', '-File', this.bannerScript, '-AdminName', adminName || 'Administrator'],
      { stdio: 'ignore', windowsHide: true }
    );
    this.bannerProcess.on('error', () => { this.bannerProcess = null; });
  }

  hideBanner() {
    if (this.bannerProcess && this.bannerProcess.pid) {
      try {
        execFileSync('taskkill.exe', ['/PID', String(this.bannerProcess.pid), '/T', '/F'], { stdio: 'ignore', windowsHide: true });
      } catch {}
      this.bannerProcess = null;
    }
  }

  async startSession(payload = {}) {
    const sessionId = payload.remote_session_id;
    const adminName = payload.admin_name || 'Administrator';
    const requiresApproval = payload.requires_approval !== false;

    if (!sessionId) throw new Error('Missing remote_session_id');
    if (!this.isInstalled()) {
      await this.api.respondRemoteSession(sessionId, 'failed', 'RustDesk client is not installed on Windows').catch(() => {});
      throw new Error('RustDesk client is not installed');
    }

    if (requiresApproval) {
      await this.api.respondRemoteSession(sessionId, 'awaiting_approval').catch(() => {});
      const allowed = await this.promptConsent(adminName);
      if (!allowed) {
        await this.api.respondRemoteSession(sessionId, 'denied', 'employee_denied').catch(() => {});
        return;
      }
    }

    this.ensureRunning();
    const rustdeskId = this.getRustDeskId();
    const sessionPassword = crypto.randomBytes(12).toString('base64url');
    this.setSessionPassword(sessionPassword);

    this.activeSessionId = sessionId;
    this.showBanner(adminName);

    await this.api.sendRemoteSessionCredentials(sessionId, rustdeskId, sessionPassword);
    await this.api.respondRemoteSession(sessionId, 'approved');
    logger.info(`Started Windows RustDesk remote session #${sessionId} (ID: ${rustdeskId})`);
  }

  endActiveSession() {
    if (this.activeSessionId) {
      this.rotatePassword();
      this.hideBanner();
      logger.info(`Ended Windows RustDesk session #${this.activeSessionId} and rotated password`);
      this.activeSessionId = null;
    }
  }
}

module.exports = RustDeskManager;
