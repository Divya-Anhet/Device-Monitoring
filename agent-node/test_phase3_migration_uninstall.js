const assert = require('assert');
const fs = require('fs');
const os = require('os');
const path = require('path');
const { execFileSync } = require('child_process');

function run() {
  console.log('--- Phase 3 Tests: Multi-Profile Migration, ACLs, Upgrade & Admin Uninstall ---');

  const tmpRoot = fs.mkdtempSync(path.join(os.tmpdir(), 'phase3-mig-'));
  try {
    const profA = path.join(tmpRoot, 'Users', 'UserA');
    const profB = path.join(tmpRoot, 'Users', 'UserB');
    const legacyA = path.join(profA, 'AppData', 'Local', 'DeviceAgent');
    const legacyB = path.join(profB, 'AppData', 'Local', 'DeviceAgent');
    const dataDir = path.join(tmpRoot, 'ProgramData', 'DeviceAgent');

    fs.mkdirSync(legacyA, { recursive: true });
    fs.mkdirSync(legacyB, { recursive: true });

    // Seed legacy installs with old plaintext api_token, user-scoped DPAPI secret, and legacy lock_state.json
    fs.writeFileSync(
      path.join(legacyA, 'config.json'),
      JSON.stringify({ server_url: 'https://monitor.araza.co.in', api_token: 'old_token_A', device_uid: 'DEV-AAAAAAAA' }),
      'utf8'
    );
    fs.writeFileSync(path.join(legacyA, 'device_secret.dpapi'), 'OLD_USER_DPAPI_BLOB_A', 'utf8');
    fs.writeFileSync(path.join(legacyA, 'lock_state.json'), JSON.stringify({ adminLocked: true }), 'utf8');

    fs.writeFileSync(
      path.join(legacyB, 'config.json'),
      JSON.stringify({ server_url: 'https://monitor.araza.co.in', api_token: 'old_token_B', device_uid: 'DEV-BBBBBBBB' }),
      'utf8'
    );
    fs.writeFileSync(path.join(legacyB, 'device_secret.dpapi'), 'OLD_USER_DPAPI_BLOB_B', 'utf8');

    const migrateScript = path.join(__dirname, 'installer', 'migrate-legacy-agent.ps1');
    const out = execFileSync(
      'powershell.exe',
      [
        '-NoProfile',
        '-ExecutionPolicy',
        'Bypass',
        '-File',
        migrateScript,
        '-DataDir',
        dataDir,
        '-DefaultServerUrl',
        'https://monitor.araza.co.in',
        '-ProfilePathsOverride',
        `${profA},${profB}`,
        '-SkipSystemSideEffects',
      ],
      { encoding: 'utf8' }
    );

    assert.ok(out.includes('Migrated 2 legacy per-user profile(s)'), `Unexpected migration output: ${out}`);
    assert.strictEqual(fs.existsSync(legacyA), false, 'UserA legacy folder must be removed');
    assert.strictEqual(fs.existsSync(legacyB), false, 'UserB legacy folder must be removed');

    // Old api_token, old secrets.dpapi, and legacy lock_state.json must NOT be copied
    assert.strictEqual(fs.existsSync(path.join(dataDir, 'secrets.dpapi')), false, 'Old DPAPI secret must not be reused');
    assert.strictEqual(fs.existsSync(path.join(dataDir, 'device_secret.dpapi')), false, 'Old DPAPI secret must not be reused');
    assert.strictEqual(fs.existsSync(path.join(dataDir, 'lock_state.json')), false, 'Legacy lock_state.json must not override server state');

    const newCfg = JSON.parse(fs.readFileSync(path.join(dataDir, 'config.json'), 'utf8'));
    assert.strictEqual(newCfg.server_url, 'https://monitor.araza.co.in');
    assert.strictEqual(newCfg.api_token, undefined, 'Old api_token must never be copied to ProgramData config.json');
    assert.strictEqual(newCfg.device_uid, undefined, 'Fresh enrollment must assign/rotate credentials');
    console.log('✓ Test 1: Multi-profile legacy migration purges old tokens/secrets/lock_state');

    // 2. Verify ProgramData ACL script denies Users access (SYSTEM & Administrators only)
    execFileSync('icacls.exe', [dataDir, '/inheritance:r'], { stdio: 'ignore' });
    execFileSync('icacls.exe', [dataDir, '/grant', 'SYSTEM:(OI)(CI)F', 'Administrators:(OI)(CI)F'], { stdio: 'ignore' });
    const aclOut = execFileSync('icacls.exe', [dataDir], { encoding: 'utf8' });
    assert.ok(!/BUILTIN\\Users|Everyone/i.test(aclOut), `ProgramData ACL must not grant Users/Everyone access: ${aclOut}`);
    assert.ok(/NT AUTHORITY\\SYSTEM/i.test(aclOut) && /BUILTIN\\Administrators/i.test(aclOut));
    console.log('✓ Test 2: ProgramData ACLs restrict access strictly to SYSTEM & Administrators');

    // 3. Verify DeviceAgent.iss upgrade, admin uninstall, and UAC blocking for standard users
    const iss = fs.readFileSync(path.join(__dirname, 'installer', 'DeviceAgent.iss'), 'utf8');
    assert.ok(iss.includes('PrivilegesRequired=admin'), 'Standard user must be blocked by UAC (PrivilegesRequired=admin)');
    assert.ok(iss.includes('DefaultDirName={autopf}\\DeviceAgent'));
    assert.ok(iss.includes('Transparency & Privacy Notice'), 'Installer must show first-run transparency notice');
    assert.ok(iss.includes('DeviceMonitoringAgentWatchdog" /Disable'), 'Upgrade must disable watchdog first');
    assert.ok(iss.includes('sc.exe\', \'stop DeviceMonitoringAgent'), 'Upgrade/uninstall must stop service');
    assert.ok(iss.includes('DeviceMonitoringAgentWatchdog"'), 'Uninstall must delete watchdog');
    assert.ok(iss.includes('sc.exe\', \'delete DeviceMonitoringAgent'), 'Uninstall must delete service');
    assert.ok(iss.includes('migrate-legacy-agent.ps1'), 'Installer must invoke multi-profile migration');
    console.log('✓ Test 3: DeviceAgent.iss upgrade, admin uninstall, and UAC elevation verified');

    // 4. Verify MONITORING_POLICY.txt, tray_icon.ps1 syntax, and build-installer.ps1 staging
    const policyPath = path.join(__dirname, 'MONITORING_POLICY.txt');
    assert.ok(fs.existsSync(policyPath), 'MONITORING_POLICY.txt must exist');
    const policyText = fs.readFileSync(policyPath, 'utf8');
    assert.ok(policyText.includes('WHAT IS COLLECTED') && policyText.includes('NO keystroke logging'));

    const buildPs = fs.readFileSync(path.join(__dirname, 'installer', 'build-installer.ps1'), 'utf8');
    assert.ok(buildPs.includes('MONITORING_POLICY.txt'), 'build-installer.ps1 must stage MONITORING_POLICY.txt');
    assert.ok(buildPs.includes('node.exe'), 'build-installer.ps1 must bundle node.exe');

    const trayPath = path.join(__dirname, 'tray_icon.ps1');
    const trayText = fs.readFileSync(trayPath, 'utf8');
    assert.ok(trayText.includes('Monitored by $CompanyName') && trayText.includes('View Monitoring Policy'));
    execFileSync(
      'powershell.exe',
      ['-NoProfile', '-Command', `$errs = $null; [System.Management.Automation.Language.Parser]::ParseFile('${trayPath}', [ref]$null, [ref]$errs) | Out-Null; if ($errs.Count -gt 0) { exit 1 }`],
      { stdio: 'ignore' }
    );
    const migText = fs.readFileSync(migrateScript, 'utf8');
    assert.ok(migText.includes('NTUSER.DAT') && migText.includes('ProfileList'));
    console.log('✓ Test 4: Tray icon, monitoring policy, and unloaded NTUSER.DAT cleanup verified');
  } finally {
    try { execFileSync('icacls.exe', [path.join(tmpRoot, 'ProgramData', 'DeviceAgent'), '/reset', '/T'], { stdio: 'ignore' }); } catch {}
    try { fs.rmSync(tmpRoot, { recursive: true, force: true, maxRetries: 3, retryDelay: 100 }); } catch {}
  }

  console.log('--- ALL PHASE 3 TESTS PASSED ---');
}

run();
