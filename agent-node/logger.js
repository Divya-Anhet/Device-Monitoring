const fs = require('fs');
const path = require('path');

const LOG_DIR = process.env.DEVICE_MONITORING_DATA_DIR
  ? path.resolve(process.env.DEVICE_MONITORING_DATA_DIR)
  : process.argv.includes('--service')
    ? path.join(process.env.ProgramData || 'C:\\ProgramData', 'DeviceAgent')
    : __dirname;
const LOG_FILE = path.join(LOG_DIR, 'agent.log');
const MAX_LOG_SIZE_BYTES = 5 * 1024 * 1024; // 5 MB rotation

function log(level, message, meta = null) {
  const timestamp = new Date().toISOString();
  const metaStr = meta ? ` ${typeof meta === 'object' ? JSON.stringify(meta) : meta}` : '';
  const line = `[${timestamp}] [${level.toUpperCase()}] ${message}${metaStr}\n`;

  // Output to console with colors
  const prefix = level === 'ERROR' ? '\x1b[31m[ERROR]\x1b[0m' :
                 level === 'WARN'  ? '\x1b[33m[WARN]\x1b[0m' :
                 level === 'INFO'  ? '\x1b[32m[INFO]\x1b[0m' :
                 '\x1b[36m[DEBUG]\x1b[0m';
  console.log(`[${timestamp.substring(11, 19)}] ${prefix} ${message}${metaStr}`);

  // Append to agent.log with simple size rotation
  try {
    if (fs.existsSync(LOG_FILE)) {
      const stats = fs.statSync(LOG_FILE);
      if (stats.size > MAX_LOG_SIZE_BYTES) {
        const oldFile = path.join(LOG_DIR, 'agent.log.1');
        if (fs.existsSync(oldFile)) fs.unlinkSync(oldFile);
        fs.renameSync(LOG_FILE, oldFile);
      }
    }
    fs.appendFileSync(LOG_FILE, line, 'utf8');
  } catch (err) {
    // Console fallback
  }
}

module.exports = {
  info: (msg, meta) => log('INFO', msg, meta),
  warn: (msg, meta) => log('WARN', msg, meta),
  error: (msg, meta) => log('ERROR', msg, meta),
  debug: (msg, meta) => log('DEBUG', msg, meta),
};
