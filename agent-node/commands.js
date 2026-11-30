const { spawn } = require('child_process');
const logger = require('./logger');

/**
 * Execute remote Lock command on Windows.
 * Command: rundll32.exe user32.dll,LockWorkStation
 */
function lockWorkstation() {
  return new Promise((resolve, reject) => {
    try {
      const child = spawn('rundll32.exe', ['user32.dll,LockWorkStation'], {
        detached: true,
        stdio: 'ignore',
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
  constructor(apiClient) {
    this.api = apiClient;
    this.executedCommandIds = new Set();
  }

  async processCommands(commands, onLockedCallback) {
    if (!Array.isArray(commands) || commands.length === 0) return;

    for (const cmd of commands) {
      if (this.executedCommandIds.has(cmd.id)) {
        logger.debug(`Ignoring already processed command #${cmd.id}`);
        continue;
      }

      this.executedCommandIds.add(cmd.id);
      logger.info(`Received remote command #${cmd.id}: [${cmd.type}]`);

      if (cmd.type === 'lock') {
        try {
          await lockWorkstation();
          logger.info(`Successfully executed LockWorkStation for command #${cmd.id}`);
          await this.api.commandResult(cmd.id, 'success', 'Workstation locked successfully via LockWorkStation API');
          if (typeof onLockedCallback === 'function') {
            onLockedCallback();
          }
        } catch (err) {
          logger.error(`Failed to lock workstation for command #${cmd.id}`, err.message);
          await this.api.commandResult(cmd.id, 'failed', `Execution error: ${err.message}`).catch(() => {});
        }
      } else {
        logger.warn(`Unknown command type [${cmd.type}] rejected for command #${cmd.id}`);
        await this.api.commandResult(cmd.id, 'failed', `Unsupported command type: ${cmd.type}`).catch(() => {});
      }
    }
  }
}

module.exports = CommandExecutor;
