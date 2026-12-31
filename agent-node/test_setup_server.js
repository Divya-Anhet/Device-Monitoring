const assert = require('assert');
const fs = require('fs');
const http = require('http');
const os = require('os');
const path = require('path');
const { startSetupServer, SETUP_PORT, SETUP_HOST } = require('./setup_server');
const { resolveServerUrl, FALLBACK_SERVER_URL } = require('./server_config');

function makeRawRequest({ hostHeader, originHeader, method = 'GET', path = '/setup', body = null }) {
  return new Promise((resolve, reject) => {
    const headers = {};
    if (hostHeader !== undefined) headers['Host'] = hostHeader;
    if (originHeader !== undefined) headers['Origin'] = originHeader;
    if (body) {
      headers['Content-Type'] = 'application/json';
      headers['Content-Length'] = Buffer.byteLength(body);
    }

    const req = http.request({
      hostname: SETUP_HOST,
      port: SETUP_PORT,
      path,
      method,
      headers,
    }, (res) => {
      let data = '';
      res.on('data', (chunk) => { data += chunk; });
      res.on('end', () => {
        resolve({
          status: res.statusCode,
          headers: res.headers,
          body: data,
        });
      });
    });

    req.on('error', reject);
    if (body) req.write(body);
    req.end();
  });
}

async function runTests() {
  console.log('--- Testing Agent Local Setup Server & Fixed Server URL ---');

  // 0. Server URL precedence: env override > config.json > build_config.json > fallback (https://monitor.araza.co.in)
  const tmpCfgDir = fs.mkdtempSync(path.join(os.tmpdir(), 'server-cfg-test-'));
  try {
    assert.strictEqual(FALLBACK_SERVER_URL, 'https://monitor.araza.co.in');
    assert.strictEqual(resolveServerUrl({ baseDir: tmpCfgDir, env: {} }).url, 'https://monitor.araza.co.in');

    fs.writeFileSync(
      path.join(tmpCfgDir, 'build_config.json'),
      JSON.stringify({ server_url: 'https://monitor.araza.co.in///' }),
      'utf8'
    );
    const fromBuild = resolveServerUrl({ baseDir: tmpCfgDir, env: {} });
    assert.strictEqual(fromBuild.url, 'https://monitor.araza.co.in');
    assert.strictEqual(fromBuild.source, 'build_config');

    const fromConfig = resolveServerUrl({
      baseDir: tmpCfgDir,
      config: { server_url: 'http://192.168.1.50:8000/' },
      env: {},
    });
    assert.strictEqual(fromConfig.url, 'http://192.168.1.50:8000');
    assert.strictEqual(fromConfig.source, 'config');

    const fromEnv = resolveServerUrl({
      baseDir: tmpCfgDir,
      config: { server_url: 'http://192.168.1.50:8000' },
      env: { SERVER_URL: 'http://127.0.0.1:8090/' },
    });
    assert.strictEqual(fromEnv.url, 'http://127.0.0.1:8090');
    assert.strictEqual(fromEnv.source, 'env');
    console.log('✓ Test 0: Server URL precedence (env > config > build_config > fallback) passes');
  } finally {
    fs.rmSync(tmpCfgDir, { recursive: true, force: true });
  }

  let enrolledCalled = false;
  let enrolledPayload = null;
  const fixedUrl = 'https://monitor.araza.co.in';

  const handle = await startSetupServer({
    serverUrl: 'https://monitor.araza.co.in/',
    onEnroll: async ({ serverUrl, enrollmentToken }) => {
      enrolledCalled = true;
      enrolledPayload = { serverUrl, enrollmentToken };
      return { device_token: 'dvt_mock_test_token', device_uid: 'DEV-TESTMOCK' };
    },
  });

  try {
    // 1. GET /setup should return 200 with HTML, transparency notice, and readonly fixed server URL
    const getRes = await makeRawRequest({ hostHeader: `127.0.0.1:${SETUP_PORT}`, path: '/setup' });
    assert.strictEqual(getRes.status, 200, 'GET /setup should return 200 OK');
    assert.ok(getRes.body.includes('Transparency & Privacy Policy'), 'Should include Transparency notice');
    assert.ok(getRes.body.includes('Screen viewing ONLY when an administrator requests it AND you approve the on-screen prompt'), 'Should include consented screen viewing notice');
    assert.ok(getRes.body.includes('NO screenshots without your explicit approval and NO screen recording'), 'Should include updated screenshot policy');
    assert.ok(getRes.body.includes('The server temporarily holds the latest frame'), 'The notice should disclose temporary frame storage');
    assert.ok(getRes.body.includes('I understand this device is monitored by company IT'), 'Should include consent checkbox');
    assert.ok(getRes.body.includes(`id="serverUrl" name="server_url" readonly`), 'Server URL input must be readonly');
    assert.ok(getRes.body.includes(`value="${fixedUrl}"`), 'Server URL input must display configured build URL');
    console.log('✓ Test 1: GET /setup serves transparency policy, readonly Server URL, and token form');

    // 2. DNS Rebinding Protection: Invalid Host header rejected with 403
    const rebindingRes = await makeRawRequest({ hostHeader: 'evil-attacker.com', path: '/setup' });
    assert.strictEqual(rebindingRes.status, 403, 'Invalid Host header must be rejected with 403');
    console.log('✓ Test 2: DNS Rebinding Protection (Host header check) passes (403)');

    // 3. Invalid Origin on POST /enroll rejected with 403
    const originRes = await makeRawRequest({
      method: 'POST',
      path: '/enroll',
      hostHeader: `127.0.0.1:${SETUP_PORT}`,
      originHeader: 'http://evil-attacker.com',
      body: JSON.stringify({
        enrollment_token: 'ENROLL-AAAA-BBBB-CCCC',
      }),
    });
    assert.strictEqual(originRes.status, 403, 'Invalid Origin header must be rejected with 403');
    console.log('✓ Test 3: Origin header check rejects external POST with 403');

    // 4. Token format validation test: Bad token format rejected with 422
    const badTokenRes = await makeRawRequest({
      method: 'POST',
      path: '/enroll',
      hostHeader: `127.0.0.1:${SETUP_PORT}`,
      originHeader: `http://127.0.0.1:${SETUP_PORT}`,
      body: JSON.stringify({
        enrollment_token: 'INVALID_TOKEN_FORMAT',
      }),
    });
    assert.strictEqual(badTokenRes.status, 422, 'Malformed token must return 422 Unprocessable');
    console.log('✓ Test 4: Token format validation rejects non-matching tokens with 422');

    // 5. Successful Token-Only Enrollment POST ignores any spoofed client server_url
    const validPostRes = await makeRawRequest({
      method: 'POST',
      path: '/enroll',
      hostHeader: `127.0.0.1:${SETUP_PORT}`,
      originHeader: `http://127.0.0.1:${SETUP_PORT}`,
      body: JSON.stringify({
        server_url: 'http://evil-spoofed.example',
        enrollment_token: 'ENROLL-1234-5678-90AB',
      }),
    });
    assert.strictEqual(validPostRes.status, 200, 'Valid enrollment must return 200 OK');
    const postData = JSON.parse(validPostRes.body);
    assert.strictEqual(postData.success, true);
    assert.strictEqual(postData.device_uid, 'DEV-TESTMOCK');
    assert.strictEqual(enrolledCalled, true);
    assert.strictEqual(enrolledPayload.serverUrl, fixedUrl, 'Must use fixed build serverUrl, not request body');
    assert.strictEqual(enrolledPayload.enrollmentToken, 'ENROLL-1234-5678-90AB');
    console.log('✓ Test 5: Token-only enrollment uses fixed serverUrl and succeeds');

    console.log('\n--- ALL SETUP SERVER UNIT TESTS PASSED ---');
  } finally {
    await handle.close();
  }
}

runTests().catch((err) => {
  console.error('Test failed:', err);
  process.exit(1);
});
