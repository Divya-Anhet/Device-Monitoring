const assert = require('assert');
const fs = require('fs');
const os = require('os');
const path = require('path');
const { execFileSync } = require('child_process');
const {
  validateHelperMessage,
  SlidingWindowRateLimiter,
  ServiceSessionCoordinator,
} = require('./ipc_bridge');
const { acquireSingleInstanceLock } = require('./single_instance');
const { LockManager } = require('./lock_manager');
const OfflineUnlockCrypto = require('./offline_unlock_crypto');

async function run() {
  console.log('--- Phase 2 Tests: IPC, Helper Liveness, Fast User Switching, Reboot, Pipe Rejection ---');

  // 1. Strict schema, size limit, and rate limit validation
  assert.strictEqual(validateHelperMessage('not json').ok, false);
  assert.strictEqual(validateHelperMessage(JSON.stringify({ type: 'unknown', session_id: 1 })).ok, false);
  assert.strictEqual(validateHelperMessage(JSON.stringify({ type: 'helper_heartbeat', session_id: -1 })).ok, false);
  assert.strictEqual(
    validateHelperMessage(JSON.stringify({ type: 'helper_heartbeat', session_id: 1, pad: 'x'.repeat(70000) })).ok,
    false
  );
  assert.strictEqual(
    validateHelperMessage(JSON.stringify({ type: 'offline_unlock_attempt', session_id: 1, challenge: 'bad', code: '12345678' })).ok,
    false
  );
  assert.strictEqual(
    validateHelperMessage(JSON.stringify({ type: 'helper_heartbeat', session_id: 1 })).ok,
    true
  );

  const limiter = new SlidingWindowRateLimiter({ unlockLimit: 3, windowMs: 10000 });
  assert.strictEqual(limiter.allow(1, 'offline_unlock_attempt', 1000), true);
  assert.strictEqual(limiter.allow(1, 'offline_unlock_attempt', 1001), true);
  assert.strictEqual(limiter.allow(1, 'offline_unlock_attempt', 1002), true);
  assert.strictEqual(limiter.allow(1, 'offline_unlock_attempt', 1003), false);
  console.log('✓ Test 1: Strict IPC schema, size limits, and rate limits pass');

  // 2. Kill and suspend helper repeatedly while locked -> WTSDisconnectSession emitted every time
  let fakeNow = 100000;
  const emitted = [];
  const lockDirectives = [];
  const coordinator = new ServiceSessionCoordinator({
    heartbeatTimeoutMs: 5000,
    nowFn: () => fakeNow,
    emitFn: (obj) => emitted.push(obj),
    handlers: {
      onSessionConnectedWhileLocked: (sid) => lockDirectives.push(sid),
    },
  });

  coordinator.setLocked(true, { message: 'Locked', challenge: '123456' });
  for (let cycle = 1; cycle <= 5; cycle++) {
    // Helper connects and sends heartbeat
    coordinator.handleRawLine(JSON.stringify({ type: 'helper_heartbeat', session_id: 1, timestamp: fakeNow }));
    assert.strictEqual(lockDirectives.length, cycle, `Cycle ${cycle}: helper reconnect while locked must re-push lock`);

    // Simulate kill
    coordinator.handleRawLine(JSON.stringify({ type: 'helper_exited', session_id: 1, pid: 1000 + cycle }));
    assert.ok(
      emitted.some((e) => e.type === 'disconnect_session' && e.session_id === 1 && e.reason === 'helper_exited_while_locked'),
      `Cycle ${cycle}: kill while locked must disconnect session`
    );
    emitted.length = 0;

    // Helper respawns, then gets suspended (no heartbeat for > 5000ms)
    coordinator.handleRawLine(JSON.stringify({ type: 'helper_heartbeat', session_id: 1, timestamp: fakeNow }));
    fakeNow += 6000;
    const disconnected = coordinator.checkHeartbeats();
    assert.deepStrictEqual(disconnected, [1], `Cycle ${cycle}: suspended helper while locked must disconnect session`);
    assert.ok(
      emitted.some((e) => e.type === 'disconnect_session' && e.session_id === 1 && e.reason === 'helper_heartbeat_timeout')
    );
    emitted.length = 0;
  }
  console.log('✓ Test 2: Repeated helper kill and suspend while locked triggers disconnect & re-lock (5 cycles)');

  // 3. Fast user switching (Session 1 -> Session 2) + one helper per session
  const switchEmitted = [];
  const switchLocks = [];
  const switchCoord = new ServiceSessionCoordinator({
    emitFn: (obj) => switchEmitted.push(obj),
    handlers: {
      onSessionConnectedWhileLocked: (sid) => switchLocks.push(sid),
    },
  });
  switchCoord.setLocked(true, { message: 'Locked' });
  switchCoord.handleRawLine(JSON.stringify({ type: 'helper_heartbeat', session_id: 1 }));
  switchCoord.handleRawLine(JSON.stringify({ type: 'helper_heartbeat', session_id: 2 }));
  assert.strictEqual(switchCoord.activeSessionId, 2);
  assert.deepStrictEqual(switchLocks, [1, 2]);
  switchCoord.setLocked(false);
  assert.strictEqual(switchEmitted.filter((e) => e.type === 'unlock').length, 2);

  // One helper per session lock check (second process in same session must fail to acquire)
  const lockPath = path.join(os.tmpdir(), `helper-single-${Date.now()}.lock`);
  const l1 = acquireSingleInstanceLock({ lockFile: lockPath });
  assert.strictEqual(l1.acquired, true);
  const childCode = `const { acquireSingleInstanceLock } = require('./single_instance'); const r = acquireSingleInstanceLock({ lockFile: ${JSON.stringify(lockPath)} }); process.exit(r.acquired ? 0 : 42);`;
  let secondExit = 0;
  try {
    execFileSync(process.execPath, ['-e', childCode], { cwd: __dirname, stdio: 'ignore' });
  } catch (err) {
    secondExit = err.status;
  }
  assert.strictEqual(secondExit, 42, 'Second helper process in same session must be blocked');
  l1.release();
  console.log('✓ Test 3: Fast user switching & single-helper-per-session lock pass');

  // 4. Reboot while locked + service-side offline unlock verification/rate-limiting
  const tmpDataDir = fs.mkdtempSync(path.join(os.tmpdir(), 'phase2-reboot-'));
  try {
    const secret = 'test_device_secret_value';
    const lm1 = new LockManager({
      baseDir: tmpDataDir,
      deviceSecret: secret,
      spawnFn: () => ({ pid: 1, killed: false, stdout: { on: () => {} }, stdin: { write: () => {}, destroyed: false }, on: () => {}, kill: () => {} }),
      killFn: () => {},
      isProcessAliveFn: () => true,
      enableIpcServer: false,
      cleanupOrphanOverlaysFn: () => 0,
    });
    await lm1.reconcile(true, 'Reboot lock test');
    assert.strictEqual(lm1.adminLocked, true);

    // Simulate reboot: new LockManager reads lock_state.json from DataDir
    const lm2 = new LockManager({
      baseDir: tmpDataDir,
      deviceSecret: secret,
      spawnFn: () => ({ pid: 2, killed: false, stdout: { on: () => {} }, stdin: { write: () => {}, destroyed: false }, on: () => {}, kill: () => {} }),
      killFn: () => {},
      isProcessAliveFn: () => true,
      enableIpcServer: false,
      cleanupOrphanOverlaysFn: () => 0,
      checkReachableFn: async () => false,
    });
    lm2.setServerReachable(false);
    await lm2.initFromSavedState();
    assert.strictEqual(lm2.adminLocked, true);

    const rebootLocks = [];
    const rebootCoord = new ServiceSessionCoordinator({
      handlers: {
        onSessionConnectedWhileLocked: (sid) => rebootLocks.push(sid),
      },
    });
    rebootCoord.setLocked(lm2.adminLocked, { message: lm2.lockMessage, challenge: lm2.challenge });
    rebootCoord.handleRawLine(JSON.stringify({ type: 'helper_heartbeat', session_id: 1 }));
    assert.deepStrictEqual(rebootLocks, [1]);

    // Verify service-side rate limit on wrong offline unlock attempts
    for (let i = 0; i < 5; i++) {
      const bad = await lm2.submitOfflineCode('00000000');
      assert.strictEqual(bad.ok, false);
    }
    const validCode = OfflineUnlockCrypto.generateCode(lm2.challenge, secret);
    const lockedOut = await lm2.submitOfflineCode(validCode);
    assert.strictEqual(lockedOut.ok, false, 'Service LockManager must enforce 60s lockout after 5 failed attempts');
    console.log('✓ Test 4: Reboot while locked & service-side offline unlock rate-limiting pass');
  } finally {
    fs.rmSync(tmpDataDir, { recursive: true, force: true });
  }

  // 5. Second unauthorized process trying to connect to C# named pipe is rejected
  const tmpSvcDir = fs.mkdtempSync(path.join(os.tmpdir(), 'phase2-svc-'));
  try {
    const svcExe = path.join(tmpSvcDir, 'DeviceAgentService.exe');
    const cscPs = `$csc = Get-ChildItem 'C:\\Windows\\Microsoft.NET\\Framework64' -Recurse -Filter 'csc.exe' | Sort-Object FullName -Descending | Select-Object -First 1 -ExpandProperty FullName; & $csc /nologo /target:exe /optimize+ /r:System.ServiceProcess.dll "/out:${svcExe}" "${path.join(__dirname, 'service', 'DeviceAgentService.cs')}"; exit $LASTEXITCODE`;
    execFileSync('powershell.exe', ['-NoProfile', '-Command', cscPs], { encoding: 'utf8' });
    let out = '';
    for (let attempt = 0; attempt < 5; attempt++) {
      try {
        out = execFileSync(svcExe, ['--test-pipe'], { encoding: 'utf8' });
        break;
      } catch (err) {
        if (err.code === 'EPERM' && attempt < 4) {
          Atomics.wait(new Int32Array(new SharedArrayBuffer(4)), 0, 0, 300);
          continue;
        }
        throw err;
      }
    }
    assert.ok(out.includes('PASS:'), `Expected pipe self-test PASS, got: ${out}`);
    console.log('✓ Test 5: Unauthorized second process rejected by C# named pipe PID check');
  } finally {
    try { fs.rmSync(tmpSvcDir, { recursive: true, force: true, maxRetries: 5, retryDelay: 200 }); } catch {}
  }

  console.log('--- ALL PHASE 2 TESTS PASSED ---');
}

run().catch((err) => {
  console.error(err);
  process.exit(1);
});
