const assert = require('assert');
const http = require('http');
const { startSetupServer, SETUP_PORT, SETUP_HOST } = require('./setup_server');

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
  console.log('--- Testing Agent Local Setup Server ---');

  let enrolledCalled = false;
  let enrolledPayload = null;

  const handle = await startSetupServer({
    prefillUrl: 'http://127.0.0.1:8000',
    onEnroll: async ({ serverUrl, enrollmentToken }) => {
      enrolledCalled = true;
      enrolledPayload = { serverUrl, enrollmentToken };
      return { device_token: 'dvt_mock_test_token', device_uid: 'DEV-TESTMOCK' };
    },
  });

  try {
    // 1. GET /setup should return 200 with HTML and transparency notice
    const getRes = await makeRawRequest({ hostHeader: `127.0.0.1:${SETUP_PORT}`, path: '/setup' });
    assert.strictEqual(getRes.status, 200, 'GET /setup should return 200 OK');
    assert.ok(getRes.body.includes('Transparency & Privacy Policy'), 'Should include Transparency notice');
    assert.ok(getRes.body.includes('Screen viewing ONLY when an administrator requests it AND you approve the on-screen prompt'), 'Should include consented screen viewing notice');
    assert.ok(getRes.body.includes('NO screenshots without your explicit approval, NO screen recording or saved screen images'), 'Should include updated screenshot policy');
    assert.ok(getRes.body.includes('I understand this device is monitored by company IT'), 'Should include consent checkbox');
    console.log('✓ Test 1: GET /setup serves transparency policy and HTML form');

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
        server_url: 'http://127.0.0.1:8000',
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
        server_url: 'http://127.0.0.1:8000',
        enrollment_token: 'INVALID_TOKEN_FORMAT',
      }),
    });
    assert.strictEqual(badTokenRes.status, 422, 'Malformed token must return 422 Unprocessable');
    console.log('✓ Test 4: Token format validation rejects non-matching tokens with 422');

    // 5. Successful Enrollment POST
    const validPostRes = await makeRawRequest({
      method: 'POST',
      path: '/enroll',
      hostHeader: `127.0.0.1:${SETUP_PORT}`,
      originHeader: `http://127.0.0.1:${SETUP_PORT}`,
      body: JSON.stringify({
        server_url: 'http://127.0.0.1:8000',
        enrollment_token: 'ENROLL-1234-5678-90AB',
      }),
    });
    assert.strictEqual(validPostRes.status, 200, 'Valid enrollment must return 200 OK');
    const postData = JSON.parse(validPostRes.body);
    assert.strictEqual(postData.success, true);
    assert.strictEqual(postData.device_uid, 'DEV-TESTMOCK');
    assert.strictEqual(enrolledCalled, true);
    assert.strictEqual(enrolledPayload.enrollmentToken, 'ENROLL-1234-5678-90AB');
    console.log('✓ Test 5: Valid enrollment calls callback and returns success to page');

    console.log('\n--- ALL SETUP SERVER UNIT TESTS PASSED ---');
  } finally {
    await handle.close();
  }
}

runTests().catch((err) => {
  console.error('Test failed:', err);
  process.exit(1);
});
