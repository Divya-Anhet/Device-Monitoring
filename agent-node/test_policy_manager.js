const assert = require('assert');
const { CHROME_BASE, EDGE_BASE, buildRegistryOperations, PolicyManager } = require('./policy_manager');

async function run() {
  console.log('--- Testing Windows PolicyManager (Mocked Registry) ---');

  const policy = {
    id: 10,
    name: 'Corp Web Policy',
    version: 3,
    settings: {
      blocked_urls: ['facebook.com', '*.tiktok.com'],
      disable_incognito: true,
    },
  };

  // 1. Verify exact Chrome & Edge registry operations
  const ops = buildRegistryOperations(policy);
  assert.ok(ops.some((o) => o.action === 'set' && o.key === `${CHROME_BASE}\\URLBlocklist` && o.name === '1' && o.value === 'facebook.com'));
  assert.ok(ops.some((o) => o.action === 'set' && o.key === `${EDGE_BASE}\\URLBlocklist` && o.name === '2' && o.value === '*.tiktok.com'));
  assert.ok(ops.some((o) => o.action === 'set' && o.key === CHROME_BASE && o.name === 'IncognitoModeAvailability' && o.value === '1'));
  assert.ok(ops.some((o) => o.action === 'set' && o.key === EDGE_BASE && o.name === 'InPrivateModeAvailability' && o.value === '1'));
  console.log('✓ Test 1: Chrome & Edge URLBlocklist and Incognito/InPrivate registry ops generated');

  // 2. Apply policy & report applied status
  const reported = [];
  const appliedOps = [];
  const pm = new PolicyManager({
    apiClient: {
      reportPolicyStatus: async (id, version, status, settingResults) => {
        reported.push({ id, version, status, settingResults });
      },
    },
    execRegFn: (op) => appliedOps.push(op),
  });

  const res1 = await pm.applyPolicy(policy);
  assert.strictEqual(res1.status, 'applied');
  assert.strictEqual(reported.length, 1);
  assert.strictEqual(reported[0].status, 'applied');

  // Same version cached -> no duplicate registry writes
  const resCached = await pm.applyPolicy(policy);
  assert.strictEqual(resCached, null);
  console.log('✓ Test 2: PolicyManager applies registry ops, reports status, and caches version');

  // 3. Partial failure reports partial status per setting
  const pmPartial = new PolicyManager({
    apiClient: {
      reportPolicyStatus: async (id, version, status, settingResults) => {
        reported.push({ id, version, status, settingResults });
      },
    },
    execRegFn: (op) => {
      if (op.setting === 'disable_incognito') {
        throw new Error('Mock reg failure');
      }
    },
  });
  const resPartial = await pmPartial.applyPolicy({ ...policy, version: 4 });
  assert.strictEqual(resPartial.status, 'partial');
  assert.strictEqual(resPartial.setting_results.url_blocklist, 'applied');
  assert.strictEqual(resPartial.setting_results.disable_incognito, 'failed');
  console.log('✓ Test 3: Partial registry failure reports per-setting status');

  console.log('--- ALL POLICY MANAGER TESTS PASSED ---');
}

run().catch((err) => {
  console.error(err);
  process.exit(1);
});
