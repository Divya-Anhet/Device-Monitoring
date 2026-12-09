const assert = require('assert');
const fs = require('fs');
const os = require('os');
const path = require('path');
const { LockManager } = require('./lock_manager');
const { clearEnrollmentStateFiles } = require('./agent');
const OfflineUnlockCrypto = require('./offline_unlock_crypto');
const { DpapiSecretStore } = require('./secret_store');
const { OfflineUnlockQueue } = require('./offline_unlock_queue');
const CommandExecutor = require('./commands');
const { isIgnoredOverlayWindow, OVERLAY_WINDOW_TITLE } = require('./activity_helper');

async function runTests() {
  const tmpDir = fs.mkdtempSync(path.join(os.tmpdir(), 'lock-manager-test-'));

  try {
    // 1. Exact HMAC-SHA256 + RFC-4226 vectors matching PHP OfflineUnlockService & Android
    {
      const secret1 = '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';
      assert.strictEqual(OfflineUnlockCrypto.generateCode('482910', secret1), '96487792');
      assert.strictEqual(OfflineUnlockCrypto.verifyCode('482910', secret1, '96487792'), true);
      assert.strictEqual(OfflineUnlockCrypto.verifyCode('482910', secret1, '96487791'), false);

      const secret2 = 'deadbeef'.repeat(8);
      assert.strictEqual(OfflineUnlockCrypto.generateCode('000001', secret2), '40088263');
      assert.strictEqual(OfflineUnlockCrypto.verifyCode('000001', secret2, '40088263'), true);
      assert.strictEqual(OfflineUnlockCrypto.verifyCode('000001', '', '40088263'), false);
    }

    // 2. DPAPI protected storage round-trip on Windows (plaintext never stored as plain JSON)
    if (process.platform === 'win32') {
      const secretFile = path.join(tmpDir, 'device_secret.dpapi');
      const store = new DpapiSecretStore({ filePath: secretFile });
      const testSecret = 'a1'.repeat(32);
      store.save({ deviceSecret: testSecret, offlineGraceSeconds: 180 });
      const rawFile = fs.readFileSync(secretFile, 'utf8');
      assert.strictEqual(rawFile.includes(testSecret), false, 'DPAPI blob must not contain plaintext secret');
      const loaded = store.load();
      assert.strictEqual(loaded.deviceSecret, testSecret);
      assert.strictEqual(loaded.offlineGraceSeconds, 180);

      store.updateOfflineGraceSeconds(90);
      assert.strictEqual(store.load().offlineGraceSeconds, 90);
      assert.strictEqual(store.load().deviceSecret, testSecret);
    }

    // 3. Mock spawn/kill harness setup
    let spawnedCalls = [];
    let killedPids = [];
    let alivePids = new Set();
    let childExitHandlers = new Map();
    let transitions = [];
    let nowMs = 1700000000000;
    let reachable = false;

    const mockSpawn = (cmd, args) => {
      const pid = 40000 + spawnedCalls.length + 1;
      spawnedCalls.push({ cmd, args, pid });
      alivePids.add(pid);
      return {
        pid,
        on: (ev, cb) => {
          if (ev === 'exit') childExitHandlers.set(pid, cb);
        },
      };
    };

    const mockKill = (pid) => {
      killedPids.push(pid);
      alivePids.delete(pid);
    };

    const mockIsAlive = (pid) => alivePids.has(pid);

    const testSecret = '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';
    const queue = new OfflineUnlockQueue({ baseDir: tmpDir });

    const lm = new LockManager({
      baseDir: tmpDir,
      deviceSecret: testSecret,
      offlineGraceSeconds: 120,
      offlineUnlockQueue: queue,
      checkReachableFn: async () => reachable,
      nowFn: () => nowMs,
      spawnFn: mockSpawn,
      killFn: mockKill,
      isProcessAliveFn: mockIsAlive,
      onLockChange: (type) => transitions.push(type),
    });

    // 4. Lock reconcile, persistence, and challenge persistence across restart
    await lm.reconcile(true, 'Locked by Admin Alice');
    assert.strictEqual(spawnedCalls.length, 1);
    assert.strictEqual(lm.adminLocked, true);
    assert.strictEqual(lm.graceLocked, false);
    assert.strictEqual(lm.isOverlayRunning(), true);
    assert.deepStrictEqual(transitions, ['lock']);
    const ch1 = lm.getOrCreateChallenge();
    assert.match(ch1, /^\d{6}$/);

    // Creating emergency_unlock.txt must NOT unlock anymore
    fs.writeFileSync(path.join(tmpDir, 'emergency_unlock.txt'), 'bypass attempt');
    await lm.reconcile(true, 'Locked by Admin Alice');
    assert.strictEqual(lm.adminLocked, true, 'emergency_unlock.txt must not bypass admin lock');
    assert.strictEqual(lm.isOverlayRunning(), true);

    // Watchdog auto-respawns killed overlay unexpectedly
    const deadPid = spawnedCalls[0].pid;
    alivePids.delete(deadPid);
    childExitHandlers.get(deadPid)();
    await new Promise((r) => setTimeout(r, 400));
    assert.strictEqual(spawnedCalls.length, 2, 'Watchdog must respawn killed overlay while locked');

    // Restart preserves challenge & admin_locked without resetting state
    const lmRestarted = new LockManager({
      baseDir: tmpDir,
      deviceSecret: testSecret,
      offlineGraceSeconds: 120,
      offlineUnlockQueue: queue,
      checkReachableFn: async () => reachable,
      nowFn: () => nowMs,
      spawnFn: mockSpawn,
      killFn: mockKill,
      isProcessAliveFn: mockIsAlive,
    });
    await lmRestarted.initFromSavedState();
    assert.strictEqual(lmRestarted.adminLocked, true);
    assert.strictEqual(lmRestarted.getOrCreateChallenge(), ch1, 'Challenge must persist across restarts');

    // 5. Offline unlock UI hidden when online and shown when offline or grace-locked;
    //    online admin lock rejects offline unlock codes.
    reachable = true;
    lmRestarted.setServerReachable(true);
    assert.strictEqual(
      lmRestarted.getOverlayUiState().show_offline_unlock,
      false,
      'Offline unlock card must stay hidden while online'
    );
    const validCodeOnline = OfflineUnlockCrypto.generateCode(ch1, testSecret);
    const onlineReject = await lmRestarted.submitOfflineCode(validCodeOnline);
    assert.strictEqual(onlineReject.ok, false);
    assert.strictEqual(onlineReject.reason, 'online_admin_lock');
    assert.strictEqual(lmRestarted.adminLocked, true);

    // 6. Go offline -> offline unlock card becomes visible; 5 wrong attempts triggers persistent 60s lockout
    reachable = false;
    lmRestarted.setServerReachable(false, { immediate: true });
    assert.strictEqual(
      lmRestarted.getOverlayUiState().show_offline_unlock,
      true,
      'Offline unlock card must be shown once device goes offline'
    );
    for (let i = 1; i <= 4; i++) {
      nowMs += 1000;
      const r = await lmRestarted.submitOfflineCode('00000000');
      assert.strictEqual(r.ok, false);
      assert.strictEqual(r.reason, 'invalid_code');
      assert.strictEqual(r.attemptsRemaining, 5 - i);
    }
    nowMs += 1000;
    const fifth = await lmRestarted.submitOfflineCode('00000000');
    assert.strictEqual(fifth.ok, false);
    assert.strictEqual(fifth.reason, 'locked_out');
    assert.strictEqual(fifth.remainingSeconds, 60);

    // Simulate restart during 60s lockout -> lockout still enforced
    const lmAfterLockoutRestart = new LockManager({
      baseDir: tmpDir,
      deviceSecret: testSecret,
      offlineGraceSeconds: 120,
      offlineUnlockQueue: queue,
      checkReachableFn: async () => false,
      nowFn: () => nowMs,
      spawnFn: mockSpawn,
      killFn: mockKill,
      isProcessAliveFn: mockIsAlive,
    });
    await lmAfterLockoutRestart.initFromSavedState();
    nowMs += 15000;
    const blockedValidDuringLockout = await lmAfterLockoutRestart.submitOfflineCode(validCodeOnline);
    assert.strictEqual(blockedValidDuringLockout.ok, false);
    assert.strictEqual(blockedValidDuringLockout.reason, 'locked_out');
    assert.strictEqual(blockedValidDuringLockout.remainingSeconds, 45);

    // Advance past 60s -> valid code unlocks locally, rotates challenge, queues UTC ISO-8601 event
    nowMs += 46000;
    const unlocked = await lmAfterLockoutRestart.submitOfflineCode(validCodeOnline);
    assert.strictEqual(unlocked.ok, true);
    assert.strictEqual(lmAfterLockoutRestart.adminLocked, false);
    assert.strictEqual(lmAfterLockoutRestart.isOverlayRunning(), false);
    assert.notStrictEqual(lmAfterLockoutRestart.offlineChallenge, ch1, 'Challenge must rotate after unlock');
    assert.strictEqual(queue.size(), 1);
    const queuedEvent = queue.readAll()[0];
    assert.match(queuedEvent.unlocked_at, /^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/);

    // 7. Reconnect queue flush: retries on 500, drops & relocks on should_relock=true
    let attempts = 0;
    const retryApi = {
      offlineUnlockEvent: async () => {
        attempts++;
        if (attempts === 1) {
          const err = new Error('503 Unavailable');
          err.status = 503;
          throw err;
        }
        return { status: 'relock_required', should_relock: true, lock_message: 'Locked again by admin' };
      },
    };
    assert.strictEqual(await queue.flush(retryApi, lmAfterLockoutRestart), false, 'Queue must retain event on 503');
    assert.strictEqual(queue.size(), 1);
    assert.strictEqual(await queue.flush(retryApi, lmAfterLockoutRestart), true, 'Queue must flush on 200');
    assert.strictEqual(queue.size(), 0);
    assert.strictEqual(lmAfterLockoutRestart.adminLocked, true, 'should_relock=true must re-lock immediately');

    // Clean unlock via reconcile(false)
    await lmAfterLockoutRestart.reconcile(false);
    assert.strictEqual(lmAfterLockoutRestart.adminLocked, false);

    // 8. Default disabled grace lock: unlocked + offline 10 minutes => no lock, no card
    lmAfterLockoutRestart.recordHeartbeatSuccess(nowMs);
    assert.strictEqual(await lmAfterLockoutRestart.evaluateGraceTimeout(nowMs + 600000), false);
    assert.strictEqual(lmAfterLockoutRestart.graceLocked, false);
    assert.strictEqual(lmAfterLockoutRestart.getOverlayUiState().show_offline_unlock, false);

    // Persisted grace_locked from an older version is cleared on startup when disabled
    const legacyGraceStateFile = path.join(tmpDir, 'legacy_grace_state.json');
    fs.writeFileSync(
      legacyGraceStateFile,
      JSON.stringify({ admin_locked: false, grace_locked: true, grace_lock_message: 'Old grace lock' }),
      'utf8'
    );
    const startupGraceCleanLm = new LockManager({
      baseDir: tmpDir,
      stateFile: legacyGraceStateFile,
      deviceSecret: testSecret,
      offlineUnlockQueue: queue,
      spawnFn: mockSpawn,
      killFn: mockKill,
      isProcessAliveFn: mockIsAlive,
    });
    await startupGraceCleanLm.initFromSavedState();
    assert.strictEqual(startupGraceCleanLm.graceLocked, false);
    assert.strictEqual(startupGraceCleanLm.isOverlayRunning(), false);

    // 8b. Reachability debounce & card visibility: (b) online => no card, (c) 1 fail => no card, (d) 3 fails => card, (e) reconnect => card hidden & unlock event synced
    await lmAfterLockoutRestart.reconcile(true, 'Admin lock active');
    lmAfterLockoutRestart.setServerReachable(true);
    assert.strictEqual(lmAfterLockoutRestart.isOverlayRunning(), true);
    assert.strictEqual(lmAfterLockoutRestart.getOverlayUiState().show_offline_unlock, false);

    lmAfterLockoutRestart.setServerReachable(false); // failure 1
    assert.strictEqual(lmAfterLockoutRestart.serverReachable, true);
    assert.strictEqual(lmAfterLockoutRestart.getOverlayUiState().show_offline_unlock, false);

    lmAfterLockoutRestart.setServerReachable(false); // failure 2
    assert.strictEqual(lmAfterLockoutRestart.serverReachable, true);
    assert.strictEqual(lmAfterLockoutRestart.getOverlayUiState().show_offline_unlock, false);

    lmAfterLockoutRestart.setServerReachable(false); // failure 3 -> offline
    assert.strictEqual(lmAfterLockoutRestart.serverReachable, false);
    assert.strictEqual(lmAfterLockoutRestart.getOverlayUiState().show_offline_unlock, true);

    // Reconnect before unlock hides card again
    lmAfterLockoutRestart.setServerReachable(true);
    assert.strictEqual(lmAfterLockoutRestart.getOverlayUiState().show_offline_unlock, false);

    // Offline again (3 failures) -> unlock locally -> reconnect flushes unlock event
    lmAfterLockoutRestart.setServerReachable(false);
    lmAfterLockoutRestart.setServerReachable(false);
    lmAfterLockoutRestart.setServerReachable(false);
    const offlineChallenge = lmAfterLockoutRestart.getOrCreateChallenge();
    const validOfflineCode = OfflineUnlockCrypto.generateCode(offlineChallenge, testSecret);
    lmAfterLockoutRestart.checkReachableFn = async () => false;
    const unlockedOutcome = await lmAfterLockoutRestart.submitOfflineCode(validOfflineCode);
    assert.strictEqual(unlockedOutcome.ok, true);
    assert.strictEqual(queue.size(), 1);
    const syncedApi = { offlineUnlockEvent: async () => ({ status: 'unlocked', should_relock: false }) };
    assert.strictEqual(await queue.flush(syncedApi, lmAfterLockoutRestart), true);
    assert.strictEqual(queue.size(), 0);
    await lmAfterLockoutRestart.reconcile(false);

    // 8c. HTTP 401 credential/state clear preserves build_config.json & agent.log
    const resetDir = fs.mkdtempSync(path.join(tmpDir, 'reset-401-'));
    fs.writeFileSync(path.join(resetDir, 'build_config.json'), '{"server_url":"https://15.252.184.240"}', 'utf8');
    fs.writeFileSync(path.join(resetDir, 'agent.log'), 'log line\n', 'utf8');
    fs.writeFileSync(path.join(resetDir, 'device_secret.dpapi'), 'blob', 'utf8');
    fs.writeFileSync(path.join(resetDir, 'lock_state.json'), '{}', 'utf8');
    fs.writeFileSync(path.join(resetDir, 'offline_unlock_queue.json'), '[]', 'utf8');
    fs.writeFileSync(path.join(resetDir, 'executed_commands.json'), '[]', 'utf8');
    const cfgObj = { server_url: 'https://15.252.184.240', api_token: 'dvt_123', device_uid: 'DEV-1' };
    clearEnrollmentStateFiles({ baseDir: resetDir, config: cfgObj, saveConfigFn: () => {} });
    assert.strictEqual(cfgObj.api_token, undefined);
    assert.strictEqual(cfgObj.device_uid, undefined);
    assert.strictEqual(fs.existsSync(path.join(resetDir, 'build_config.json')), true);
    assert.strictEqual(fs.existsSync(path.join(resetDir, 'agent.log')), true);
    assert.strictEqual(fs.existsSync(path.join(resetDir, 'device_secret.dpapi')), false);
    assert.strictEqual(fs.existsSync(path.join(resetDir, 'lock_state.json')), false);
    assert.strictEqual(fs.existsSync(path.join(resetDir, 'offline_unlock_queue.json')), false);
    assert.strictEqual(fs.existsSync(path.join(resetDir, 'executed_commands.json')), false);

    // 9. Device without DPAPI secret (pre-Phase-1) degrades cleanly without crashing
    const legacyLm = new LockManager({
      baseDir: tmpDir,
      deviceSecret: '',
      offlineGraceSeconds: 120,
      offlineUnlockQueue: queue,
      spawnFn: mockSpawn,
      killFn: mockKill,
      isProcessAliveFn: mockIsAlive,
    });
    assert.strictEqual(legacyLm.hasSecret(), false);
    assert.strictEqual(legacyLm.getOverlayUiState().has_secret, false);
    const reenrollRes = await legacyLm.submitOfflineCode('12345678');
    assert.strictEqual(reenrollRes.ok, false);
    assert.strictEqual(reenrollRes.reason, 'reenroll_required');

    // 10. CommandExecutor restart dedupe preserved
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
    assert.strictEqual(callOrder[0].startsWith('api:77:success:'), true);
    assert.strictEqual(callOrder[1], 'shutdown:executed');

    const executor2 = new CommandExecutor(mockApi, {
      lockManager: lm,
      executedFile,
      runRestartFn: async () => {
        callOrder.push('shutdown:duplicate');
      },
    });
    await executor2.processCommands([{ id: 77, type: 'restart' }]);
    assert.strictEqual(callOrder.length, 2);

    // 11. Window title helper check
    assert.strictEqual(isIgnoredOverlayWindow('powershell.exe', OVERLAY_WINDOW_TITLE), true);
    assert.strictEqual(isIgnoredOverlayWindow('chrome.exe', 'Dashboard'), false);

    console.log('ALL LOCK MANAGER UNIT TESTS PASSED');
  } finally {
    fs.rmSync(tmpDir, { recursive: true, force: true });
  }
}

runTests().catch((err) => {
  console.error('LOCK MANAGER TEST FAILED:', err);
  process.exit(1);
});
