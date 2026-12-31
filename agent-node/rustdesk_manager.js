const crypto = require('crypto');
const fs = require('fs');
const path = require('path');
const { execFileSync, spawn } = require('child_process');
const logger = require('./logger');

function findRustDeskExe() {
  const roots = [process.env.ProgramFiles, process.env['ProgramFiles(x86)']].filter(Boolean);
  for (const root of roots) {
    const candidate = path.join(root, 'RustDesk', 'rustdesk.exe');
    if (fs.existsSync(candidate)) return candidate;
  }
  const fallback = 'C:\\Program Files\\RustDesk\\rustdesk.exe';
  return fs.existsSync(fallback) ? fallback : null;
}

class RustDeskManager {
  constructor(options = {}) {
    this.api = options.apiClient;
    this.baseDir = options.baseDir || __dirname;
    this.serverHost = options.serverHost || '';
    this.publicKey = options.publicKey || '';
    this.bannerScript = options.bannerScript || path.join(this.baseDir, 'remote_banner.ps1');
    this.consentScript = options.consentScript || path.join(this.baseDir, 'remote_consent.ps1');
    this.isMockMode = Boolean(options.isMockMode);
    this.promptConsentFn = options.promptConsentFn || null;
    this.showBannerFn = options.showBannerFn || null;
    this.hideBannerFn = options.hideBannerFn || null;
    this.activeSessionId = null;
    this.bannerProcess = null;
  }

  getRustDeskExe() {
    return findRustDeskExe();
  }

  isInstalled() {
    if (this.isMockMode) return true;
    return Boolean(this.getRustDeskExe());
  }

  isServiceRunning() {
    if (this.isMockMode) return true;
    if (process.platform !== 'win32') return false;
    try {
      const out = execFileSync('sc.exe', ['query', 'RustDesk'], { encoding: 'utf8', windowsHide: true, timeout: 3000 });
      return /STATE\s*:\s*4\s+RUNNING/i.test(out);
    } catch {
      return false;
    }
  }

  isReady() {
    return this.isInstalled() && this.isServiceRunning();
  }

  ensureRunning() {
    if (this.isMockMode || process.platform !== 'win32') return true;
    if (this.isServiceRunning()) return true;
    if (!this.isInstalled()) return false;
    try {
      execFileSync('sc.exe', ['start', 'RustDesk'], { stdio: 'ignore', windowsHide: true, timeout: 10000 });
      return this.isServiceRunning();
    } catch (err) {
      logger.warn('Could not start RustDesk service:', err.message);
      return false;
    }
  }

  getRustDeskId() {
    if (this.isMockMode) return '123456789';
    const exe = this.getRustDeskExe();
    if (!exe) throw new Error('RustDesk client is not installed');
    const out = execFileSync(exe, ['--get-id'], { encoding: 'utf8', windowsHide: true, timeout: 10000 }).trim();
    if (!out) throw new Error('RustDesk --get-id returned empty output');
    return out;
  }

  setSessionPassword(password) {
    if (this.isMockMode) return;
    const exe = this.getRustDeskExe();
    if (!exe) throw new Error('RustDesk client is not installed');
    execFileSync(exe, ['--password', password], { stdio: 'ignore', windowsHide: true, timeout: 10000 });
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

  async promptConsent(adminName, sessionId, timeoutSeconds = 120) {
    if (typeof this.promptConsentFn === 'function') {
      const decision = await this.promptConsentFn({ adminName, sessionId, timeoutSeconds });
      return ['allow', 'deny', 'timeout'].includes(decision) ? decision : 'deny';
    }
    if (this.isMockMode) return 'allow';
    return new Promise((resolve) => {
      const child = spawn(
        'powershell.exe',
        [
          '-NoProfile',
          '-ExecutionPolicy',
          'Bypass',
          '-STA',
          '-File',
          this.consentScript,
          '-AdminName',
          adminName || 'Administrator',
          '-TimeoutSeconds',
          String(timeoutSeconds),
        ],
        { stdio: ['ignore', 'pipe', 'ignore'], windowsHide: true }
      );
      let out = '';
      child.stdout.on('data', (c) => { out += c.toString(); });
      child.on('close', () => {
        const trimmed = out.trim().toUpperCase();
        if (trimmed === 'ALLOW') resolve('allow');
        else if (trimmed === 'TIMEOUT') resolve('timeout');
        else resolve('deny');
      });
      child.on('error', () => resolve('deny'));
    });
  }

  showBanner(adminName, sessionId = this.activeSessionId) {
    this.hideBanner();
    if (typeof this.showBannerFn === 'function') {
      this.showBannerFn({ adminName, sessionId });
      return;
    }
    if (this.isMockMode || process.platform !== 'win32') return;
    this.bannerProcess = spawn(
      'powershell.exe',
      ['-NoProfile', '-ExecutionPolicy', 'Bypass', '-STA', '-WindowStyle', 'Hidden', '-File', this.bannerScript, '-AdminName', adminName || 'Administrator'],
      { stdio: 'ignore', windowsHide: true }
    );
    this.bannerProcess.on('error', () => { this.bannerProcess = null; });
  }

  hideBanner() {
    if (typeof this.hideBannerFn === 'function') {
      try {
        this.hideBannerFn({ sessionId: this.activeSessionId });
      } catch {}
    }
    if (this.bannerProcess && this.bannerProcess.pid) {
      try {
        execFileSync('taskkill.exe', ['/PID', String(this.bannerProcess.pid), '/T', '/F'], { stdio: 'ignore', windowsHide: true, timeout: 5000 });
      } catch {}
      this.bannerProcess = null;
    }
  }

  async startSession(payload = {}) {
    const sessionId = payload.remote_session_id;
    const adminName = payload.admin_name || 'Administrator';
    const requiresApproval = payload.requires_approval !== false;
    const timeoutSeconds = Number.isInteger(payload.approval_timeout_seconds) && payload.approval_timeout_seconds > 0
      ? payload.approval_timeout_seconds
      : 120;

    if (!sessionId) throw new Error('Missing remote_session_id');
    if (!this.isInstalled()) {
      await this.api.respondRemoteSession(sessionId, 'failed', 'RustDesk client is not installed on Windows').catch(() => {});
      throw new Error('RustDesk client is not installed');
    }

    if (requiresApproval) {
      await this.api.respondRemoteSession(sessionId, 'awaiting_approval').catch(() => {});
      const decision = await this.promptConsent(adminName, sessionId, timeoutSeconds);
      if (decision !== 'allow') {
        const status = decision === 'timeout' ? 'timeout' : 'denied';
        const reason = decision === 'timeout' ? 'employee_timeout' : 'employee_denied';
        await this.api.respondRemoteSession(sessionId, status, reason).catch(() => {});
        return;
      }
    }

    if (!this.ensureRunning()) {
      await this.api.respondRemoteSession(sessionId, 'failed', 'RustDesk service is not running').catch(() => {});
      throw new Error('RustDesk service is not running');
    }

    const rustdeskId = this.getRustDeskId();
    const sessionPassword = crypto.randomBytes(12).toString('base64url');
    this.setSessionPassword(sessionPassword);

    this.activeSessionId = sessionId;
    this.showBanner(adminName, sessionId);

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
