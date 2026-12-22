const fs = require('fs');
const path = require('path');
const { execFileSync } = require('child_process');
const logger = require('./logger');
const { DEFAULT_OFFLINE_GRACE_SECONDS } = require('./offline_unlock_crypto');

/**
 * Stores offline unlock secret material (device_secret and offline_grace_seconds)
 * encrypted at rest using Windows DPAPI ([System.Security.Cryptography.ProtectedData]
 * with DataProtectionScope::CurrentUser) rather than plaintext JSON.
 *
 * Plaintext secrets are passed strictly over stdin/stdout pipes and NEVER in CLI arguments or logs.
 *
 * Production upgrade note: Combine Windows Service deployment + Machine-scope DPAPI / CNG key
 * storage and Ed25519 public key pinning so no shared HMAC secret resides on the endpoint.
 */
class DpapiSecretStore {
  constructor(options = {}) {
    this.baseDir = options.baseDir || __dirname;
    this.filePath = options.filePath || path.join(this.baseDir, 'device_secret.dpapi');
    this.protectFn = options.protectFn || ((plainJson) => this.dpapiProtect(plainJson));
    this.unprotectFn = options.unprotectFn || ((blobBase64) => this.dpapiUnprotect(blobBase64));
  }

  dpapiProtect(plainUtf8) {
    if (process.platform !== 'win32') {
      throw new Error('Windows DPAPI is only supported on win32');
    }
    const psScript = [
      'Add-Type -AssemblyName System.Security',
      '$raw = [Console]::In.ReadToEnd()',
      '$bytes = [System.Text.Encoding]::UTF8.GetBytes($raw)',
      '$enc = [System.Security.Cryptography.ProtectedData]::Protect($bytes, $null, [System.Security.Cryptography.DataProtectionScope]::CurrentUser)',
      '[Console]::Out.Write([Convert]::ToBase64String($enc))',
    ].join('; ');

    return execFileSync(
      'powershell.exe',
      ['-NoProfile', '-NonInteractive', '-Command', psScript],
      {
        input: plainUtf8,
        encoding: 'utf8',
        windowsHide: true,
        timeout: 10000,
      }
    ).trim();
  }

  dpapiUnprotect(blobBase64) {
    if (process.platform !== 'win32') {
      throw new Error('Windows DPAPI is only supported on win32');
    }
    const psScript = [
      'Add-Type -AssemblyName System.Security',
      '$b64 = [Console]::In.ReadToEnd().Trim()',
      '$enc = [Convert]::FromBase64String($b64)',
      '$plain = [System.Security.Cryptography.ProtectedData]::Unprotect($enc, $null, [System.Security.Cryptography.DataProtectionScope]::CurrentUser)',
      '[Console]::Out.Write([System.Text.Encoding]::UTF8.GetString($plain))',
    ].join('; ');

    return execFileSync(
      'powershell.exe',
      ['-NoProfile', '-NonInteractive', '-Command', psScript],
      {
        input: blobBase64,
        encoding: 'utf8',
        windowsHide: true,
        timeout: 10000,
      }
    );
  }

  load() {
    try {
      if (!fs.existsSync(this.filePath)) {
        return { deviceSecret: '', apiToken: '', offlineGraceSeconds: DEFAULT_OFFLINE_GRACE_SECONDS };
      }
      const blob = fs.readFileSync(this.filePath, 'utf8').trim();
      if (!blob) {
        return { deviceSecret: '', apiToken: '', offlineGraceSeconds: DEFAULT_OFFLINE_GRACE_SECONDS };
      }
      const rawJson = this.unprotectFn(blob);
      const parsed = JSON.parse(rawJson);
      const grace = parseInt(parsed?.offline_grace_seconds, 10);
      return {
        deviceSecret: typeof parsed?.device_secret === 'string' ? parsed.device_secret : '',
        apiToken: typeof parsed?.api_token === 'string' ? parsed.api_token : '',
        offlineGraceSeconds:
          Number.isFinite(grace) && grace > 0 ? grace : DEFAULT_OFFLINE_GRACE_SECONDS,
      };
    } catch (err) {
      logger.warn('Failed to load DPAPI secret store; offline unlock disabled until re-enroll', err.message);
      return { deviceSecret: '', apiToken: '', offlineGraceSeconds: DEFAULT_OFFLINE_GRACE_SECONDS };
    }
  }

  save({ deviceSecret, apiToken, offlineGraceSeconds }) {
    const existing = fs.existsSync(this.filePath) ? this.load() : null;
    const nextSecret =
      deviceSecret !== undefined
        ? (typeof deviceSecret === 'string' ? deviceSecret : '')
        : (existing?.deviceSecret || '');
    const nextToken =
      apiToken !== undefined
        ? (typeof apiToken === 'string' ? apiToken : '')
        : (existing?.apiToken || '');
    const safeGrace =
      Number.isFinite(offlineGraceSeconds) && offlineGraceSeconds > 0
        ? Math.floor(offlineGraceSeconds)
        : (existing?.offlineGraceSeconds || DEFAULT_OFFLINE_GRACE_SECONDS);

    const payload = JSON.stringify({
      device_secret: nextSecret,
      api_token: nextToken,
      offline_grace_seconds: safeGrace,
      updated_at: new Date().toISOString(),
    });

    const protectedBlob = this.protectFn(payload);
    fs.writeFileSync(this.filePath, protectedBlob, 'utf8');
  }

  clear() {
    try {
      if (fs.existsSync(this.filePath)) {
        fs.unlinkSync(this.filePath);
      }
    } catch (err) {
      logger.warn('Failed to clear DPAPI secret store', err.message);
    }
  }

  updateOfflineGraceSeconds(graceSeconds) {
    const safeGrace = parseInt(graceSeconds, 10);
    if (!Number.isFinite(safeGrace) || safeGrace <= 0) return false;

    const current = this.load();
    if (current.offlineGraceSeconds === safeGrace && fs.existsSync(this.filePath)) {
      return false;
    }
    this.save({
      deviceSecret: current.deviceSecret,
      apiToken: current.apiToken,
      offlineGraceSeconds: safeGrace,
    });
    return true;
  }
}

module.exports = { DpapiSecretStore };
