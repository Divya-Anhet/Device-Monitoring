const assert = require('assert');
const fs = require('fs');
const os = require('os');
const path = require('path');
const { execFileSync } = require('child_process');
const { DpapiSecretStore } = require('./secret_store');

function run() {
  console.log('--- Phase 1 Tests: DPAPI CurrentUser Secrets & C# Service Pipe ---');

  // 1. Verify secret_store.js uses CurrentUser and never LocalMachine
  const secretStoreSrc = fs.readFileSync(path.join(__dirname, 'secret_store.js'), 'utf8');
  assert.ok(secretStoreSrc.includes('DataProtectionScope]::CurrentUser'), 'Expected DPAPI CurrentUser scope');
  assert.ok(!secretStoreSrc.includes('LocalMachine'), 'DPAPI LocalMachine must not be used');

  // 2. Verify DpapiSecretStore stores both api_token and device_secret and preserves them on updates
  const tmpDir = fs.mkdtempSync(path.join(os.tmpdir(), 'phase1-secrets-'));
  try {
    const store = new DpapiSecretStore({
      baseDir: tmpDir,
      protectFn: (plain) => Buffer.from(plain, 'utf8').toString('base64'),
      unprotectFn: (blob) => Buffer.from(blob, 'base64').toString('utf8'),
    });

    store.save({
      apiToken: 'dvt_test_token_123',
      deviceSecret: 'sec_test_secret_456',
      offlineGraceSeconds: 180,
    });

    let loaded = store.load();
    assert.strictEqual(loaded.apiToken, 'dvt_test_token_123');
    assert.strictEqual(loaded.deviceSecret, 'sec_test_secret_456');
    assert.strictEqual(loaded.offlineGraceSeconds, 180);

    // Updating grace seconds preserves both apiToken and deviceSecret
    assert.strictEqual(store.updateOfflineGraceSeconds(240), true);
    loaded = store.load();
    assert.strictEqual(loaded.apiToken, 'dvt_test_token_123');
    assert.strictEqual(loaded.deviceSecret, 'sec_test_secret_456');
    assert.strictEqual(loaded.offlineGraceSeconds, 240);

    store.clear();
    loaded = store.load();
    assert.strictEqual(loaded.apiToken, '');
    assert.strictEqual(loaded.deviceSecret, '');
    console.log('✓ Test 1: DpapiSecretStore stores api_token & device_secret with CurrentUser scope');
  } finally {
    fs.rmSync(tmpDir, { recursive: true, force: true });
  }

  // 3. Verify agent.js strips api_token from config.json and enforces --re-enroll through SYSTEM service
  const agentSrc = fs.readFileSync(path.join(__dirname, 'agent.js'), 'utf8');
  assert.ok(agentSrc.includes('delete sanitized.api_token'), 'saveConfig must strip api_token from config.json');
  assert.ok(agentSrc.includes('--service'), 'agent.js must support --service mode');
  assert.ok(agentSrc.includes('DeviceAgentService.exe --re-enroll'), 'agent.js must require SYSTEM service for --re-enroll');
  console.log('✓ Test 2: agent.js strips api_token from config.json and enforces SYSTEM service --re-enroll');

  // 4. Compile DeviceAgentService.cs to temp dir (never commit .exe) and run --test-pipe
  const tmpSvcDir = fs.mkdtempSync(path.join(os.tmpdir(), 'svc-build-'));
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
    console.log('✓ Test 3: DeviceAgentService.exe compiled to temp & --test-pipe passed');
  } finally {
    try { fs.rmSync(tmpSvcDir, { recursive: true, force: true, maxRetries: 5, retryDelay: 200 }); } catch {}
  }

  console.log('--- ALL PHASE 1 TESTS PASSED ---');
}

run();
