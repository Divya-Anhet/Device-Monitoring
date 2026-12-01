const { spawn } = require('child_process');
const path = require('path');
const readline = require('readline');
const { v4: uuidv4 } = require('uuid');
const logger = require('./logger');
const queue = require('./queue');
const { formatDateTime } = require('./date_helper');
const { FIELD_LIMITS, truncateString, normalizeActivity } = require('./activity_helper');

class SessionMonitor {
  constructor(onSessionChange) {
    this.onSessionChange = onSessionChange;
    this.psProcess = null;
    this.isIdle = false;
    this.idleStartTime = null;
  }

  start() {
    const scriptPath = path.join(__dirname, 'session_helper.ps1');

    try {
      this.psProcess = spawn('powershell.exe', [
        '-NoProfile',
        '-ExecutionPolicy', 'Bypass',
        '-File', scriptPath,
      ], {
        stdio: ['ignore', 'pipe', 'pipe'],
      });

      const rl = readline.createInterface({
        input: this.psProcess.stdout,
        terminal: false,
      });

      rl.on('line', (line) => {
        if (!line || !line.trim()) return;
        try {
          const data = JSON.parse(line.trim());
          this.handleEvent(data);
        } catch (err) {
          logger.debug('PowerShell helper output unparsed:', line);
        }
      });

      this.psProcess.stderr.on('data', (data) => {
        logger.debug('PowerShell helper stderr:', data.toString());
      });

      this.psProcess.on('exit', (code) => {
        logger.warn(`PowerShell session helper exited with code ${code}`);
      });

      logger.info('PowerShell session and idle monitor started');
    } catch (err) {
      logger.error('Failed to start PowerShell session helper', err.message);
    }
  }

  handleEvent(data) {
    const now = new Date();

    if (data.event === 'session') {
      const type = data.type === 'logon' ? 'login' :
                   data.type === 'logoff' ? 'logout' :
                   data.type; // 'lock' or 'unlock'
      const username = truncateString(data.user, FIELD_LIMITS.windows_username);

      logger.info(`Session event detected: [${type}] for user [${username}]`);

      queue.push(normalizeActivity({
        client_event_id: uuidv4(),
        type,
        windows_username: username,
        started_at: formatDateTime(now),
      }));

      if (typeof this.onSessionChange === 'function') {
        this.onSessionChange(type, username);
      }
    } else if (data.event === 'idle') {
      const idleSec = data.idle_seconds || 0;

      // User has been idle for > 60 seconds
      if (idleSec >= 60 && !this.isIdle) {
        this.isIdle = true;
        this.idleStartTime = new Date(Date.now() - (idleSec * 1000));
        logger.info(`User entered idle state (${idleSec}s inactive)`);
        queue.push(normalizeActivity({
          client_event_id: uuidv4(),
          type: 'idle_start',
          started_at: formatDateTime(this.idleStartTime),
        }));
      } else if (idleSec < 10 && this.isIdle) {
        // User resumed input
        this.isIdle = false;
        const endedAt = now;
        const duration = this.idleStartTime ? Math.max(0, Math.round((endedAt.getTime() - this.idleStartTime.getTime()) / 1000)) : null;

        logger.info(`User returned from idle (total idle duration: ${duration}s)`);
        queue.push(normalizeActivity({
          client_event_id: uuidv4(),
          type: 'idle_end',
          started_at: formatDateTime(this.idleStartTime || endedAt),
          ended_at: formatDateTime(endedAt),
          duration_seconds: duration,
        }));
        this.idleStartTime = null;
      }
    }
  }

  stop() {
    if (this.psProcess) {
      try {
        this.psProcess.kill();
      } catch (err) {}
      this.psProcess = null;
    }
  }
}

module.exports = SessionMonitor;
