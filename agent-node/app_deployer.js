const crypto = require('crypto');
const fs = require('fs');
const os = require('os');
const path = require('path');
const { execFile } = require('child_process');
const execFileAsync = require('util').promisify(execFile);
const logger = require('./logger');

const PROTECTED_AGENT_PACKAGES = new Set([
  'com.company.deviceagent',
  'deviceagent',
  'devicemonitoringagent',
  'device monitoring agent',
  '{8d6e4a2c-9f3b-4e1c-b7d5-3a82f190e4d1}',
]);

function isProtectedAgentPackage(packageId) {
  if (typeof packageId !== 'string') return false;
  const normalized = packageId.trim().toLowerCase();
  return PROTECTED_AGENT_PACKAGES.has(normalized) || normalized.includes('deviceagent');
}

function verifyFileSha256(filePath, expectedSha256) {
  const expected = String(expectedSha256 || '').trim().toLowerCase();
  if (!/^[a-f0-9]{64}$/.test(expected)) {
    throw new Error('Invalid expected SHA-256');
  }
  const buf = fs.readFileSync(filePath);
  const actual = crypto.createHash('sha256').update(buf).digest('hex').toLowerCase();
  if (actual !== expected) {
    throw new Error(`SHA-256 mismatch (expected ${expected}, got ${actual})`);
  }
  return actual;
}

async function verifyAuthenticodeSignature(filePath) {
  const ps = `$sig = Get-AuthenticodeSignature -LiteralPath '${filePath.replace(/'/g, "''")}'; if ($sig.Status -ne 'Valid') { Write-Error ("Invalid signature status: " + $sig.Status); exit 1 }`;
  await execFileAsync('powershell.exe', ['-NoProfile', '-ExecutionPolicy', 'Bypass', '-Command', ps], {
    stdio: 'pipe',
    windowsHide: true,
    timeout: 20000,
  });
  return true;
}

async function defaultDownloadFile(url, destPath) {
  if (!/^https:\/\//i.test(String(url || ''))) {
    throw new Error('Managed app download_url must use HTTPS');
  }
  const res = await fetch(url, { signal: AbortSignal.timeout(120000) });
  if (!res.ok) {
    throw new Error(`Download failed: HTTP ${res.status}`);
  }
  const buf = Buffer.from(await res.arrayBuffer());
  fs.writeFileSync(destPath, buf);
}

async function defaultRunInstaller(filePath, payload) {
  const ext = path.extname(filePath).toLowerCase();
  if (ext === '.msi') {
    await execFileAsync('msiexec.exe', ['/i', filePath, '/qn', '/norestart'], {
      stdio: 'pipe',
      windowsHide: true,
      timeout: 300000,
    });
    return;
  }
  const args = typeof payload.silent_args === 'string' && payload.silent_args.trim()
    ? payload.silent_args.trim().split(/\s+/)
    : ['/S'];
  await execFileAsync(filePath, args, {
    stdio: 'pipe',
    windowsHide: true,
    timeout: 300000,
  });
}

async function defaultRunUninstaller(payload) {
  const pkgId = String(payload.package_id || '').trim();
  if (!pkgId) throw new Error('Missing package_id');
  if (/^\{[0-9a-fA-F-]{36}\}$/.test(pkgId)) {
    await execFileAsync('msiexec.exe', ['/x', pkgId, '/qn', '/norestart'], {
      stdio: 'pipe',
      windowsHide: true,
      timeout: 300000,
    });
    return;
  }
  await execFileAsync('winget.exe', ['uninstall', '--id', pkgId, '--silent', '--accept-source-agreements'], {
    stdio: 'pipe',
    windowsHide: true,
    timeout: 300000,
  });
}

async function installManagedApp(payload, options = {}) {
  if (!payload || typeof payload !== 'object') {
    throw new Error('Missing app payload');
  }
  if (isProtectedAgentPackage(payload.package_id)) {
    throw new Error('Cannot target the monitoring agent package');
  }
  if (!/^https:\/\//i.test(String(payload.download_url || ''))) {
    throw new Error('download_url must use HTTPS');
  }

  const downloadDir = options.downloadDir || fs.mkdtempSync(path.join(os.tmpdir(), 'managed-app-'));
  const urlPath = new URL(payload.download_url).pathname;
  const baseName = path.basename(urlPath) || 'installer.msi';
  const filePath = path.join(downloadDir, baseName);

  const downloadFn = options.downloadFn || defaultDownloadFile;
  const verifySigFn = options.verifySignatureFn || verifyAuthenticodeSignature;
  const runInstallerFn = options.runInstallerFn || defaultRunInstaller;

  try {
    await downloadFn(payload.download_url, filePath);
    verifyFileSha256(filePath, payload.sha256);
    await verifySigFn(filePath);
    await runInstallerFn(filePath, payload);
    logger.info(`Installed managed app [${payload.name || payload.package_id}]`);
  } finally {
    if (!options.downloadDir) {
      try { fs.rmSync(downloadDir, { recursive: true, force: true }); } catch {}
    }
  }
}

async function uninstallManagedApp(payload, options = {}) {
  if (!payload || typeof payload !== 'object' || !payload.managed_app_id) {
    throw new Error('Uninstall requires a managed_app_id from the catalog');
  }
  if (isProtectedAgentPackage(payload.package_id)) {
    throw new Error('Uninstalling the monitoring agent is forbidden');
  }
  const runUninstallerFn = options.runUninstallerFn || defaultRunUninstaller;
  await runUninstallerFn(payload);
  logger.info(`Uninstalled managed app [${payload.name || payload.package_id}]`);
}

module.exports = {
  isProtectedAgentPackage,
  verifyFileSha256,
  verifyAuthenticodeSignature,
  installManagedApp,
  uninstallManagedApp,
};
