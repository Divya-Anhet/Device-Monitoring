const fs = require('fs');
const path = require('path');

const DEFAULT_LOCK_FILE = path.join(__dirname, 'agent.lock');

function defaultIsProcessAlive(pid) {
  if (!Number.isInteger(pid) || pid <= 0) return false;
  try {
    process.kill(pid, 0);
    return true;
  } catch (err) {
    return err && err.code === 'EPERM';
  }
}

/**
 * Acquire a single-instance PID lock file with stale-lock recovery.
 */
function acquireSingleInstanceLock(options = {}) {
  const lockFile = options.lockFile || DEFAULT_LOCK_FILE;
  const pid = options.pid || process.pid;
  const isProcessAlive = options.isProcessAlive || defaultIsProcessAlive;

  for (let attempt = 0; attempt < 2; attempt++) {
    try {
      const payload = JSON.stringify({
        pid,
        started_at: new Date().toISOString(),
      });
      fs.writeFileSync(lockFile, payload, { encoding: 'utf8', flag: 'wx' });

      return {
        acquired: true,
        lockFile,
        release: () => releaseSingleInstanceLock(lockFile, pid),
      };
    } catch (err) {
      if (!err || err.code !== 'EEXIST') {
        return {
          acquired: false,
          error: err ? err.message : 'Unable to create lock file',
          release: () => {},
        };
      }

      // Lock file already exists; inspect whether owning PID is still alive
      let existingPid = null;
      try {
        const raw = fs.readFileSync(lockFile, 'utf8').trim();
        if (raw) {
          if (raw.startsWith('{')) {
            const parsed = JSON.parse(raw);
            existingPid = Number(parsed.pid);
          } else {
            existingPid = Number(raw);
          }
        }
      } catch {
        existingPid = null;
      }

      if (existingPid && existingPid !== pid && isProcessAlive(existingPid)) {
        return {
          acquired: false,
          existingPid,
          lockFile,
          release: () => {},
        };
      }

      // Stale or corrupt lock file -> remove and retry once
      try {
        if (fs.existsSync(lockFile)) {
          fs.unlinkSync(lockFile);
        }
      } catch {
        return {
          acquired: false,
          existingPid,
          lockFile,
          release: () => {},
        };
      }
    }
  }

  return {
    acquired: false,
    lockFile,
    release: () => {},
  };
}

function releaseSingleInstanceLock(lockFile = DEFAULT_LOCK_FILE, pid = process.pid) {
  try {
    if (!fs.existsSync(lockFile)) return;
    const raw = fs.readFileSync(lockFile, 'utf8').trim();
    let ownerPid = null;
    if (raw.startsWith('{')) {
      ownerPid = Number(JSON.parse(raw).pid);
    } else if (raw) {
      ownerPid = Number(raw);
    }
    if (!ownerPid || ownerPid === pid) {
      fs.unlinkSync(lockFile);
    }
  } catch {
    // Ignore cleanup errors
  }
}

module.exports = {
  acquireSingleInstanceLock,
  releaseSingleInstanceLock,
  defaultIsProcessAlive,
};
