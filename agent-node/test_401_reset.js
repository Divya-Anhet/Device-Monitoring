const assert = require('assert');
const http = require('http');
const fs = require('fs');
const os = require('os');
const path = require('path');

const ApiClient = require('./api');
const { clearEnrollmentStateFiles } = require('./agent');

async function run() {
  const tmpDir = fs.mkdtempSync(path.join(os.tmpdir(), 'dm-401-test-'));
  const configPath = path.join(tmpDir, 'config.json');
  fs.writeFileSync(path.join(tmpDir, 'build_config.json'), '{"server_url":"http://127.0.0.1"}', 'utf8');
  fs.writeFileSync(path.join(tmpDir, 'agent.log'), 'boot\n', 'utf8');
  fs.writeFileSync(path.join(tmpDir, 'secrets.dpapi'), 'secret', 'utf8');
  fs.writeFileSync(path.join(tmpDir, 'device_secret.dpapi'), 'secret2', 'utf8');
  fs.writeFileSync(path.join(tmpDir, 'lock_state.json'), '{"locked":false}', 'utf8');
  fs.writeFileSync(path.join(tmpDir, 'offline_unlock_queue.json'), '[]', 'utf8');
  fs.writeFileSync(path.join(tmpDir, 'executed_commands.json'), '[]', 'utf8');

  const config = {
    server_url: 'http://127.0.0.1',
    api_token: 'dead-token-123',
    device_uid: 'WIN-TEST-401',
    enrolled: true,
  };
  fs.writeFileSync(configPath, JSON.stringify(config), 'utf8');

  let serverRequests = 0;
  let tokenRevoked = false;
  const server = http.createServer((req, res) => {
    serverRequests++;
    const auth = req.headers.authorization || '';
    if (!tokenRevoked && auth === 'Bearer valid-token-001') {
      res.writeHead(200, { 'Content-Type': 'application/json' });
      res.end(JSON.stringify({ status: 'ok', commands: [] }));
      return;
    }
    if (auth === 'Bearer new-token-999') {
      res.writeHead(200, { 'Content-Type': 'application/json' });
      res.end(JSON.stringify({ status: 'ok', commands: [] }));
      return;
    }
    res.writeHead(401, { 'Content-Type': 'application/json' });
    res.end(JSON.stringify({ message: 'Unauthenticated.' }));
  });

  await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
  const { port } = server.address();

  try {
    config.api_token = 'valid-token-001';
    fs.writeFileSync(configPath, JSON.stringify(config), 'utf8');

    const apiClient = new ApiClient({
      server_url: `http://127.0.0.1:${port}`,
      api_token: config.api_token,
      device_uid: config.device_uid,
    });
    let unauthorizedCalls = 0;
    let lastEndpoint = null;

    apiClient.setOnUnauthorized((endpoint) => {
      unauthorizedCalls++;
      lastEndpoint = endpoint;
      clearEnrollmentStateFiles({
        baseDir: tmpDir,
        config,
        saveConfigFn: (next) => fs.writeFileSync(configPath, JSON.stringify(next), 'utf8'),
      });
      apiClient.setCredentials(null, null);
    });

    // 1. Valid token succeeds with 200 OK
    const okRes = await apiClient.heartbeat({ status: 'online' });
    assert.strictEqual(okRes.status, 'ok');
    assert.strictEqual(unauthorizedCalls, 0);

    // 2. Revoked token triggers 401 and full credential cleanup
    tokenRevoked = true;
    await assert.rejects(() => apiClient.heartbeat({ status: 'online' }), (err) => err.status === 401);
    await new Promise((r) => setTimeout(r, 50));

    assert.strictEqual(serverRequests, 2);
    assert.strictEqual(unauthorizedCalls, 1);
    assert.strictEqual(lastEndpoint, '/heartbeat');
    assert.strictEqual(apiClient.apiToken, null);
    assert.strictEqual(apiClient.deviceUid, null);

    const savedConfig = JSON.parse(fs.readFileSync(configPath, 'utf8'));
    assert.strictEqual(savedConfig.api_token, undefined);
    assert.strictEqual(savedConfig.device_uid, undefined);
    assert.strictEqual(savedConfig.enrolled, undefined);

    assert.strictEqual(fs.existsSync(path.join(tmpDir, 'build_config.json')), true);
    assert.strictEqual(fs.existsSync(path.join(tmpDir, 'agent.log')), true);
    assert.strictEqual(fs.existsSync(path.join(tmpDir, 'secrets.dpapi')), false);
    assert.strictEqual(fs.existsSync(path.join(tmpDir, 'device_secret.dpapi')), false);
    assert.strictEqual(fs.existsSync(path.join(tmpDir, 'lock_state.json')), false);
    assert.strictEqual(fs.existsSync(path.join(tmpDir, 'offline_unlock_queue.json')), false);
    assert.strictEqual(fs.existsSync(path.join(tmpDir, 'executed_commands.json')), false);

    // 3. Subsequent 401 without token must not re-fire onUnauthorized (prevents infinite retry loop)
    await assert.rejects(() => apiClient.heartbeat({ status: 'online' }), (err) => err.status === 401);
    await new Promise((r) => setTimeout(r, 50));
    assert.strictEqual(unauthorizedCalls, 1);

    // 4. Re-enrollment after reset with new token succeeds cleanly
    apiClient.setCredentials('new-token-999', config.device_uid || 'WIN-TEST-401');
    const reenrolled = await apiClient.heartbeat({ status: 'online' });
    assert.strictEqual(reenrolled.status, 'ok');

    console.log('ALL 401 TOKEN-RESET HARDENING TESTS PASSED');
  } finally {
    server.close();
    fs.rmSync(tmpDir, { recursive: true, force: true });
  }
}

run().catch((err) => {
  console.error(err);
  process.exit(1);
});
