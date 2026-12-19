const fs = require('fs');
const path = require('path');
const { spawn } = require('child_process');
const logger = require('./logger');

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
            await this.runRestartFn();
            logger.info(`Initiated Windows restart (30s) for command #${cmd.id}`);
          }
        } catch (err) {
          logger.error(`Failed to restart workstation for command #${cmd.id}`, err.message);
          await this.api.commandResult(cmd.id, 'failed', `Restart error: ${err.message}`).catch(() => {});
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
