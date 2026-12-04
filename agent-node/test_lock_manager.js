const assert = require('assert');
const fs = require('fs');
const os = require('os');
const path = require('path');
const { LockManager } = require('./lock_manager');
const CommandExecutor = require('./commands');
const { isIgnoredOverlayWindow, OVERLAY_WINDOW_TITLE } = require('./activity_helper');

async function runTests() {
  const tmpDir = fs.mkdtempSync(path.join(os.tmpdir(), 'lock-manager-test-'));

  try {
    // 1. Test LockManager.reconcile() starts overlay on lock and stops on unlock
    let spawnedCalls = [];
    let killedPids = [];
    let alivePids = new Set();
    let transitions = [];

    const mockSpawn = (cmd, args) => {
      const pid = 40000 + spawnedCalls.length + 1;
      spawnedCalls.push({ cmd, args, pid });
      alivePids.add(pid);
      return {
        pid,
        on: () => {},
      };
    };

    const mockKill = (pid) => {
      killedPids.push(pid);
      alivePids.delete(pid);
    };

    const mockIsAlive = (pid) => alivePids.has(pid);

    const lm = new LockManager({
      baseDir: tmpDir,
      config: { emergency_unlock_file: 'emergency.unlock' },
      spawnFn: mockSpawn,
      killFn: mockKill,
      isProcessAliveFn: mockIsAlive,
      onLockChange: (type) => transitions.push(type),
    });

    // Initially lock
    await lm.reconcile(true, 'Locked by Admin Alice');
    assert.strictEqual(spawnedCalls.length, 1, 'Overlay should spawn once on first lock');
    assert.ok(spawnedCalls[0].args.includes('-STA'), 'Should spawn PowerShell with -STA');
    assert.ok(spawnedCalls[0].args.includes('Locked by Admin Alice'), 'Should pass lock message');
    assert.strictEqual(lm.isOverlayRunning(), true);
    assert.deepStrictEqual(transitions, ['lock']);

    const savedLockedState = JSON.parse(fs.readFileSync(path.join(tmpDir, 'lock_state.json'), 'utf8'));
    assert.strictEqual(savedLockedState.admin_locked, true);

    // Reconcile locked again while already running -> idempotent (no duplicate spawn or transition)
    await lm.reconcile(true, 'Locked by Admin Alice');
    assert.strictEqual(spawnedCalls.length, 1, 'Should not respawn when already running');
    assert.deepStrictEqual(transitions, ['lock']);

    // Simulate dead process -> watchdog/reconcile restarts it without duplicate activity transition
    alivePids.clear();
    assert.strictEqual(lm.isOverlayRunning(), false);
    await lm.reconcile(true, 'Locked by Admin Alice');
    assert.strictEqual(spawnedCalls.length, 2, 'Should respawn dead overlay');
    assert.strictEqual(lm.isOverlayRunning(), true);

    // Reconcile unlock -> kills overlay, writes signal file, emits unlock
    await lm.reconcile(false);
    assert.strictEqual(killedPids.length, 1);
    assert.strictEqual(lm.isOverlayRunning(), false);
    assert.ok(fs.existsSync(path.join(tmpDir, 'unlock.signal')), 'unlock.signal should exist');
    assert.deepStrictEqual(transitions, ['lock', 'unlock']);

    // 2. Test startup restoration from saved lock_state.json (offline startup)
    const lmRestored = new LockManager({
      baseDir: tmpDir,
      config: { emergency_unlock_file: 'emergency.unlock' },
      spawnFn: mockSpawn,
      killFn: mockKill,
      isProcessAliveFn: mockIsAlive,
    });
    lmRestored.saveState(true, 'Persisted lock');
    await lmRestored.initFromSavedState();
    assert.strictEqual(spawnedCalls.length, 3, 'Saved state should spawn overlay immediately at startup');
    assert.strictEqual(lmRestored.isOverlayRunning(), true);

    // 3. Test emergency_unlock_file forces unlock
    fs.writeFileSync(path.join(tmpDir, 'emergency.unlock'), 'support override');
    await lmRestored.reconcile(true, 'Still locked on server');
    assert.strictEqual(lmRestored.adminLocked, false, 'Emergency unlock file must force unlock');
    assert.strictEqual(lmRestored.isOverlayRunning(), false);

    // 4. Test CommandExecutor: restart reports success BEFORE running shutdown, and persists dedupe
    const callOrder = [];
    const executedFile = path.join(tmpDir, 'executed_commands.json');
    const mockApi = {
      commandResult: async (id, status, message) => {
        callOrder.push(`api:${id}:${status}:${message}`);
        return { status };
      },
    };
    const executor1 = new CommandExecutor(mockApi, {
      lockManager: lm,
      executedFile,
      runRestartFn: async () => {
        callOrder.push('shutdown:executed');
      },
    });

    await executor1.processCommands([{ id: 77, type: 'restart' }]);
    assert.strictEqual(callOrder[0].startsWith('api:77:success:'), true, 'Server result must be sent first');
    assert.strictEqual(callOrder[1], 'shutdown:executed', 'System shutdown must run after API result');

    // Recreate CommandExecutor to confirm dedupe survives restart
    const executor2 = new CommandExecutor(mockApi, {
      lockManager: lm,
      executedFile,
      runRestartFn: async () => {
        callOrder.push('shutdown:duplicate-should-not-run');
      },
    });
    await executor2.processCommands([{ id: 77, type: 'restart' }]);
    assert.strictEqual(callOrder.length, 2, 'Duplicate command #77 must not re-run after restart');

    // 5. Test overlay window title ignored by window tracker helper
    assert.strictEqual(isIgnoredOverlayWindow('powershell.exe', OVERLAY_WINDOW_TITLE), true);
    assert.strictEqual(isIgnoredOverlayWindow('C:\\Windows\\System32\\WindowsPowerShell\\v1.0\\powershell.exe', OVERLAY_WINDOW_TITLE), true);
    assert.strictEqual(isIgnoredOverlayWindow('chrome.exe', 'Device Monitoring Dashboard'), false);

    console.log('ALL LOCK MANAGER UNIT TESTS PASSED');
  } finally {
    fs.rmSync(tmpDir, { recursive: true, force: true });
  }
}

runTests().catch((err) => {
  console.error('LOCK MANAGER TEST FAILED:', err);
  process.exit(1);
});
