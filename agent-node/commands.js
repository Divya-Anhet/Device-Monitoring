const fs = require('fs');
const path = require('path');
const { spawn, execFile } = require('child_process');
const execFileAsync = require('util').promisify(execFile);
const logger = require('./logger');
const { installManagedApp, uninstallManagedApp } = require('./app_deployer');

const DEFAULT_EXECUTED_FILE = path.join(__dirname, 'executed_commands.json');
const MAX_STORED_COMMAND_IDS = 500;

/**
 * Execute Windows restart command with a 30-second countdown.
 */
function runSystemRestart() {
  return new Promise((resolve, reject) => {
    try {
      const child = spawn('shutdown.exe', ['/r', '/t', '30', '/c', 'Restart requested by administrator'], {
        detached: true,
        stdio: 'ignore',
        windowsHide: true,
      });
      child.unref();
      resolve();
    } catch (err) {
      reject(err);
    }
  });
}

async function checkWindowsMdmWipeSupport() {
  if (process.platform !== 'win32') {
    return { supported: false, reason: 'Not a Windows host' };
  }
  try {
    const ps = [
      "$os = Get-CimInstance Win32_OperatingSystem",
      "if ($os.Caption -match 'Home') { Write-Output ('UNSUPPORTED:Edition ' + $os.Caption + ' does not support MDM RemoteWipe'); exit 0 }",
      "$wipe = Get-CimInstance -Namespace 'root\\cimv2\\mdm\\dmmap' -ClassName 'MDM_RemoteWipe' -ErrorAction SilentlyContinue",
      "if (-not $wipe) { Write-Output 'UNSUPPORTED:MDM_RemoteWipe WMI bridge not available'; exit 0 }",
      "Write-Output 'SUPPORTED'"
    ].join('; ');
    const { stdout } = await execFileAsync('powershell.exe', ['-NoProfile', '-ExecutionPolicy', 'Bypass', '-Command', ps], {
      encoding: 'utf8',
      windowsHide: true,
      timeout: 15000,
    });
    const out = stdout.trim();
    if (out.startsWith('SUPPORTED')) {
      return { supported: true, reason: '' };
    }
    return { supported: false, reason: out.replace(/^UNSUPPORTED:/, '') || 'MDM RemoteWipe unsupported' };
  } catch (err) {
    return { supported: false, reason: `MDM RemoteWipe check failed: ${err.message}` };
  }
}

async function runWindowsMdmWipe() {
  const ps = "$s = New-CimSession; $i = Get-CimInstance -CimSession $s -Namespace 'root\\cimv2\\mdm\\dmmap' -ClassName 'MDM_RemoteWipe' | Select-Object -First 1; if (-not $i) { throw 'MDM_RemoteWipe instance missing' }; Invoke-CimMethod -CimSession $s -InputObject $i -MethodName 'doWipeMethod' | Out-Null";
  await execFileAsync('powershell.exe', ['-NoProfile', '-ExecutionPolicy', 'Bypass', '-Command', ps], {
    stdio: 'pipe',
    windowsHide: true,
    timeout: 30000,
  });
}

/**
 * Command Dispatcher for remote management.
 */
class CommandExecutor {
  constructor(apiClient, options = {}) {
    this.api = apiClient;
    this.lockManager = options.lockManager || null;
    this.rustdeskManager = options.rustdeskManager || null;
    this.onServerUrlUpdated = typeof options.onServerUrlUpdated === 'function' ? options.onServerUrlUpdated : null;
    this.executedFile = options.executedFile || DEFAULT_EXECUTED_FILE;
    this.runRestartFn = options.runRestartFn || runSystemRestart;
    this.allowWindowsWipe = options.allowWindowsWipe !== undefined
      ? Boolean(options.allowWindowsWipe)
      : process.env.ALLOW_WINDOWS_WIPE === 'true';
    this.checkWipeSupportFn = options.checkWipeSupportFn || checkWindowsMdmWipeSupport;
    this.runWipeFn = options.runWipeFn || runWindowsMdmWipe;
    this.appDeployOptions = options.appDeployOptions || {};
    this.nowFn = options.nowFn || (() => Date.now());
    this.isMockMode = Boolean(options.isMockMode);
    this.executedCommandIds = this.loadExecutedIds();
  }

  loadExecutedIds() {
    try {
      if (fs.existsSync(this.executedFile)) {
        const parsed = JSON.parse(fs.readFileSync(this.executedFile, 'utf8'));
        if (Array.isArray(parsed)) {
          return new Set(parsed);
        }
      }
    } catch (err) {
      logger.warn('Failed to parse executed_commands.json, resetting dedupe store', err.message);
    }
    return new Set();
  }

  saveExecutedIds() {
    try {
      const list = Array.from(this.executedCommandIds).slice(-MAX_STORED_COMMAND_IDS);
      fs.writeFileSync(this.executedFile, JSON.stringify(list, null, 2), 'utf8');
    } catch (err) {
      logger.error('Failed to persist executed_commands.json', err.message);
    }
  }

  markExecuted(commandId) {
    this.executedCommandIds.add(commandId);
    this.saveExecutedIds();
  }

  async processCommands(commands, lockMessage = null, onLockedCallback = null) {
    if (typeof lockMessage === 'function') {
      onLockedCallback = lockMessage;
      lockMessage = null;
    }

    if (!Array.isArray(commands) || commands.length === 0) return;

    for (const cmd of commands) {
      if (this.executedCommandIds.has(cmd.id)) {
        logger.debug(`Ignoring already processed command #${cmd.id}`);
        continue;
      }

      this.markExecuted(cmd.id);
      logger.info(`Received remote command #${cmd.id}: [${cmd.type}]`);

      if (cmd.type === 'lock') {
        try {
          if (this.lockManager) {
            await this.lockManager.reconcile(true, lockMessage || undefined);
          }
          await this.api.commandResult(cmd.id, 'success', 'Admin lock overlay displayed successfully');
          if (typeof onLockedCallback === 'function') {
            onLockedCallback();
          }
        } catch (err) {
          logger.error(`Failed to lock workstation for command #${cmd.id}`, err.message);
          await this.api.commandResult(cmd.id, 'failed', `Execution error: ${err.message}`).catch(() => {});
        }
      } else if (cmd.type === 'unlock') {
        try {
          if (this.lockManager) {
            await this.lockManager.reconcile(false);
          }
          await this.api.commandResult(cmd.id, 'success', 'Admin lock overlay dismissed successfully');
        } catch (err) {
          logger.error(`Failed to unlock workstation for command #${cmd.id}`, err.message);
          await this.api.commandResult(cmd.id, 'failed', `Execution error: ${err.message}`).catch(() => {});
        }
      } else if (cmd.type === 'restart') {
        try {
          // Report success BEFORE triggering reboot so the server records completion cleanly
          await this.api.commandResult(cmd.id, 'success', 'Workstation restart initiated (30s countdown)');
          if (this.isMockMode) {
            logger.info(`[Mock] Simulated system restart for command #${cmd.id}`);
          } else {
            await this.runRestartFn();
            logger.info(`Initiated Windows restart (30s) for command #${cmd.id}`);
          }
        } catch (err) {
          logger.error(`Failed to restart workstation for command #${cmd.id}`, err.message);
          await this.api.commandResult(cmd.id, 'failed', `Restart error: ${err.message}`).catch(() => {});
        }
      } else if (cmd.type === 'wipe') {
        try {
          const expiresAtMs = cmd.payload?.expires_at ? Date.parse(cmd.payload.expires_at) : NaN;
          if (Number.isFinite(expiresAtMs) && this.nowFn() > expiresAtMs) {
            await this.api.commandResult(cmd.id, 'failed', 'expired: Wipe command exceeded TTL');
            continue;
          }
          if (!this.allowWindowsWipe) {
            await this.api.commandResult(cmd.id, 'failed', 'unsupported: Windows remote wipe is disabled (ALLOW_WINDOWS_WIPE=false)');
            continue;
          }
          const support = await this.checkWipeSupportFn();
          if (!support || !support.supported) {
            await this.api.commandResult(cmd.id, 'failed', `unsupported: ${support?.reason || 'MDM RemoteWipe unsupported'}`);
            continue;
          }
          // Send Success status to server BEFORE executing wipe
          await this.api.commandResult(cmd.id, 'success', 'Executing Windows MDM RemoteWipe');
          if (!this.isMockMode) {
            await this.runWipeFn();
          }
        } catch (err) {
          logger.error(`Failed to execute wipe for command #${cmd.id}`, err.message);
          await this.api.commandResult(cmd.id, 'failed', `Wipe error: ${err.message}`).catch(() => {});
        }
      } else if (cmd.type === 'install_app') {
        try {
          await installManagedApp(cmd.payload, this.appDeployOptions);
          await this.api.commandResult(cmd.id, 'success', `Installed ${cmd.payload?.name || cmd.payload?.package_id}`);
        } catch (err) {
          logger.error(`Failed to install managed app for command #${cmd.id}`, err.message);
          await this.api.commandResult(cmd.id, 'failed', `Install failed: ${err.message}`).catch(() => {});
        }
      } else if (cmd.type === 'uninstall_app') {
        try {
          await uninstallManagedApp(cmd.payload, this.appDeployOptions);
          await this.api.commandResult(cmd.id, 'success', `Uninstalled ${cmd.payload?.name || cmd.payload?.package_id}`);
        } catch (err) {
          logger.error(`Failed to uninstall managed app for command #${cmd.id}`, err.message);
          await this.api.commandResult(cmd.id, 'failed', `Uninstall failed: ${err.message}`).catch(() => {});
        }
      } else if (cmd.type === 'start_remote_session') {
        try {
          if (!this.rustdeskManager) {
            throw new Error('RustDesk manager not initialized');
          }
          await this.api.commandResult(cmd.id, 'success', 'Remote control session initiated');
          await this.rustdeskManager.startSession(cmd.payload || {});
        } catch (err) {
          logger.error(`Failed to start remote session for command #${cmd.id}`, err.message);
          await this.api.commandResult(cmd.id, 'failed', `Remote control error: ${err.message}`).catch(() => {});
        }
      } else if (cmd.type === 'update_server_url') {
        try {
          const newUrl = String(cmd.payload?.server_url || '').trim().replace(/\/+$/, '');
          if (!newUrl) throw new Error('Missing server_url in payload');
          this.api.setServerUrl(newUrl);
          if (this.onServerUrlUpdated) {
            this.onServerUrlUpdated(newUrl);
          }
          await this.api.commandResult(cmd.id, 'success', `Server URL updated to ${newUrl}`);
        } catch (err) {
          logger.error(`Failed to update server_url for command #${cmd.id}`, err.message);
          await this.api.commandResult(cmd.id, 'failed', `URL update error: ${err.message}`).catch(() => {});
        }
      } else {
        logger.warn(`Unknown command type [${cmd.type}] rejected for command #${cmd.id}`);
        await this.api.commandResult(cmd.id, 'failed', `Unsupported command type: ${cmd.type}`).catch(() => {});
      }
    }
  }
}

module.exports = CommandExecutor;
