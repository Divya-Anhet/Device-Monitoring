const assert = require('assert');
const fs = require('fs');
const os = require('os');
const path = require('path');
const {
  acquireSingleInstanceLock,
  releaseSingleInstanceLock,
} = require('./single_instance');

function runTests() {
  const tmpDir = fs.mkdtempSync(path.join(os.tmpdir(), 'single-inst-test-'));
  const lockFile = path.join(tmpDir, 'agent.lock');

  try {
    // 1. Fresh acquire succeeds
    const first = acquireSingleInstanceLock({
      lockFile,
      pid: 10001,
      isProcessAlive: (pid) => pid === 10001,
    });
    assert.strictEqual(first.acquired, true, 'First lock acquisition should succeed');
    assert.ok(fs.existsSync(lockFile), 'agent.lock should exist on disk');

    // 2. Second acquire blocked while first PID is alive
    const second = acquireSingleInstanceLock({
      lockFile,
      pid: 10002,
      isProcessAlive: (pid) => pid === 10001,
    });
    assert.strictEqual(second.acquired, false, 'Second instance must be blocked while first PID is alive');
    assert.strictEqual(second.existingPid, 10001);

    // 3. Stale PID (process dead) is recovered automatically
    const third = acquireSingleInstanceLock({
      lockFile,
      pid: 10003,
      isProcessAlive: () => false,
    });
    assert.strictEqual(third.acquired, true, 'Stale lock file with dead PID should be replaced cleanly');

    // 4. Releasing removes lock file owned by current PID
    releaseSingleInstanceLock(lockFile, 10003);
    assert.strictEqual(fs.existsSync(lockFile), false, 'agent.lock should be deleted on release');

    console.log('ALL SINGLE INSTANCE UNIT TESTS PASSED');
  } finally {
    fs.rmSync(tmpDir, { recursive: true, force: true });
  }
}

runTests();
