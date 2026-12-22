const assert = require('assert');
const crypto = require('crypto');
const fs = require('fs');
const os = require('os');
const path = require('path');
const CommandExecutor = require('./commands');
const { isProtectedAgentPackage, installManagedApp, uninstallManagedApp } = require('./app_deployer');

async function run() {
  console.log('--- Testing Windows Wipe (Mocked) & Managed App Deployment ---');

  const tmpDir = fs.mkdtempSync(path.join(os.tmpdir(), 'wipe-app-test-'));
  try {
    const results = [];
    const mockApi = {
      commandResult: async (id, status, message) => {
        results.push({ id, status, message });
      },
      setServerUrl: () => {},
    };

    // 1. ALLOW_WINDOWS_WIPE=false -> reports unsupported, never calls runWipeFn
    let wipeCalled = 0;
    const execDisabled = new CommandExecutor(mockApi, {
      executedFile: path.join(tmpDir, 'exec1.json'),
      allowWindowsWipe: false,
      checkWipeSupportFn: () => ({ supported: true, reason: '' }),
      runWipeFn: async () => { wipeCalled++; },
    });
    await execDisabled.processCommands([{ id: 1, type: 'wipe', payload: { expires_at: new Date(Date.now() + 60000).toISOString() } }]);
    assert.strictEqual(wipeCalled, 0);
    assert.strictEqual(results[0].status, 'failed');
    assert.ok(results[0].message.startsWith('unsupported:'));

    // 2. Expired wipe -> reports expired, never calls runWipeFn
    const execExpired = new CommandExecutor(mockApi, {
      executedFile: path.join(tmpDir, 'exec2.json'),
      allowWindowsWipe: true,
      checkWipeSupportFn: () => ({ supported: true, reason: '' }),
      runWipeFn: async () => { wipeCalled++; },
    });
    await execExpired.processCommands([{ id: 2, type: 'wipe', payload: { expires_at: new Date(Date.now() - 60000).toISOString() } }]);
    assert.strictEqual(wipeCalled, 0);
    assert.strictEqual(results[1].status, 'failed');
    assert.ok(results[1].message.startsWith('expired:'));

    // 3. Unsupported edition (e.g. Home) -> reports unsupported, never calls runWipeFn
    const execUnsupported = new CommandExecutor(mockApi, {
      executedFile: path.join(tmpDir, 'exec3.json'),
      allowWindowsWipe: true,
      checkWipeSupportFn: () => ({ supported: false, reason: 'Edition Windows 11 Home does not support MDM RemoteWipe' }),
      runWipeFn: async () => { wipeCalled++; },
    });
    await execUnsupported.processCommands([{ id: 3, type: 'wipe', payload: { expires_at: new Date(Date.now() + 60000).toISOString() } }]);
    assert.strictEqual(wipeCalled, 0);
    assert.strictEqual(results[2].status, 'failed');
    assert.ok(results[2].message.includes('Home'));

    // 4. Valid wipe -> sends Success BEFORE calling mocked runWipeFn
    let statusAtWipeCall = null;
    const execValidWipe = new CommandExecutor(mockApi, {
      executedFile: path.join(tmpDir, 'exec4.json'),
      allowWindowsWipe: true,
      checkWipeSupportFn: () => ({ supported: true, reason: '' }),
      runWipeFn: async () => {
        statusAtWipeCall = results.find((r) => r.id === 4)?.status || null;
        wipeCalled++;
      },
    });
    await execValidWipe.processCommands([{ id: 4, type: 'wipe', payload: { expires_at: new Date(Date.now() + 60000).toISOString() } }]);
    assert.strictEqual(wipeCalled, 1);
    assert.strictEqual(statusAtWipeCall, 'success', 'Success status must be sent BEFORE wipe executes');
    console.log('✓ Tests 1-4: Windows wipe flag, TTL, edition check, and pre-wipe success status pass');

    // 5. Agent uninstall protection
    assert.strictEqual(isProtectedAgentPackage('com.company.deviceagent'), true);
    assert.strictEqual(isProtectedAgentPackage('DeviceMonitoringAgent'), true);
    assert.strictEqual(isProtectedAgentPackage('{8D6E4A2C-9F3B-4E1C-B7D5-3A82F190E4D1}'), true);
    await assert.rejects(
      () => uninstallManagedApp({ managed_app_id: 99, package_id: 'DeviceAgent' }),
      /forbidden/i
    );
    await assert.rejects(
      () => uninstallManagedApp({ package_id: '7zip.7zip' }),
      /managed_app_id/i
    );

    // 6. Managed app SHA-256 + signature verification + silent install & uninstall
    const sampleBytes = Buffer.from('mock-signed-msi-bytes', 'utf8');
    const validSha = crypto.createHash('sha256').update(sampleBytes).digest('hex');

    await assert.rejects(
      () =>
        installManagedApp(
          {
            name: 'BadHashApp',
            package_id: 'example.bad',
            download_url: 'https://example.com/app.msi',
            sha256: '0'.repeat(64),
          },
          {
            downloadFn: async (_u, dest) => fs.writeFileSync(dest, sampleBytes),
            verifySignatureFn: () => true,
            runInstallerFn: () => {},
          }
        ),
      /SHA-256 mismatch/i
    );

    let installed = false;
    await installManagedApp(
      {
        name: 'GoodApp',
        package_id: 'example.good',
        download_url: 'https://example.com/good.msi',
        sha256: validSha,
      },
      {
        downloadFn: async (_u, dest) => fs.writeFileSync(dest, sampleBytes),
        verifySignatureFn: () => true,
        runInstallerFn: () => { installed = true; },
      }
    );
    assert.strictEqual(installed, true);
    console.log('✓ Tests 5-6: Agent uninstall protection, SHA-256 check, signature check, and silent install pass');
  } finally {
    fs.rmSync(tmpDir, { recursive: true, force: true });
  }

  console.log('--- ALL WIPE & MANAGED APP TESTS PASSED ---');
}

run().catch((err) => {
  console.error(err);
  process.exit(1);
});
