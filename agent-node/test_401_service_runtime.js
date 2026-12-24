const assert = require('node:assert/strict');
const { spawn } = require('node:child_process');
const fs = require('node:fs');
const http = require('node:http');
const os = require('node:os');
const path = require('node:path');
const { DpapiSecretStore } = require('./secret_store');

async function run() {
  if (process.platform !== 'win32') {
    console.log('SKIP: native Windows DPAPI required');
    return;
  }
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'dm-service-401-'));
  const config = path.join(dir, 'config.json');
  const setup = path.join(dir, 'setup-test-hook.cjs');
  const children = new Set();
  let valid = 0;
  let rejected = 0;
  let reenrolled = 0;
  let newHeartbeat = 0;
  const server = http.createServer((req, res) => {
    const respond = (code, data) => {
      res.writeHead(code, { 'Content-Type': 'application/json' });
      res.end(JSON.stringify(data));
    };
    req.resume();
    if (req.url.endsWith('/enroll')) {
      reenrolled++;
      return respond(200, { device_uid: 'WINDOWS-401-FIXTURE', device_token: 'fixture-new-token' });
    }
    if (req.headers.authorization === 'Bearer fixture-old-token') {
      if (valid === 0) {
        valid++;
        return respond(200, { commands: [], heartbeat_interval: 1 });
      }
      rejected++;
      return respond(401, { message: 'Credentials revoked in fixture' });
    }
    if (req.headers.authorization === 'Bearer fixture-new-token') {
      if (req.url.endsWith('/heartbeat')) newHeartbeat++;
      return respond(200, { commands: [], heartbeat_interval: 1 });
    }
    return respond(401, { message: 'Missing fixture credentials' });
  });
  await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
  const origin = 'http://127.0.0.1:' + server.address().port;
  function launch(flags = [], simulateSetup = false) {
    const argv = simulateSetup ? ['--require', setup] : [];
    const child = spawn(process.execPath, [...argv, path.join(__dirname, 'agent.js'), '--service', '--mock', ...flags], {
      env: { ...process.env, DEVICE_MONITORING_DATA_DIR: dir, DEVICE_MONITORING_SERVER_URL: origin },
      stdio: ['ignore', 'pipe', 'pipe'],
      windowsHide: true,
    });
    children.add(child);
    let output = '';
    child.stdout.on('data', data => { output += data; });
    child.stderr.on('data', data => { output += data; });
    const completion = new Promise((resolve, reject) => {
      child.once('error', reject);
      child.once('close', (code) => {
        children.delete(child);
        resolve({ code, output });
      });
    });
    return { child, completion };
  }
  try {
    fs.writeFileSync(config, JSON.stringify({ server_url: origin, device_uid: 'WINDOWS-401-FIXTURE', enrolled: true }));
    fs.writeFileSync(path.join(dir, 'build_config.json'), 'fixture package metadata');
    fs.writeFileSync(path.join(dir, 'agent.log'), 'previous fixture log\n');
    fs.writeFileSync(path.join(dir, 'unrelated.txt'), 'keep');
    fs.writeFileSync(path.join(dir, 'device_secret.dpapi'), 'obsolete fixture file');
    fs.writeFileSync(path.join(dir, 'executed_commands.json'), '[]');
    const secrets = new DpapiSecretStore({ baseDir: dir });
    secrets.save({ apiToken: 'fixture-old-token' });

    const first = await launch().completion;
    assert.equal(first.code, 78, first.output);
    assert.equal(valid, 1);
    assert.equal(rejected, 1);
    for (const name of ['secrets.dpapi', 'device_secret.dpapi', 'lock_state.json', 'executed_commands.json']) {
      assert.equal(fs.existsSync(path.join(dir, name)), false, name);
    }
    assert.equal(JSON.parse(fs.readFileSync(config, 'utf8')).requires_reenrollment, true);
    assert.equal(fs.readFileSync(path.join(dir, 'build_config.json'), 'utf8'), 'fixture package metadata');
    assert.match(fs.readFileSync(path.join(dir, 'agent.log'), 'utf8'), /previous fixture log/);
    assert.equal(fs.readFileSync(path.join(dir, 'unrelated.txt'), 'utf8'), 'keep');

    assert.equal((await launch().completion).code, 78);
    assert.equal(rejected, 1);
    assert.equal(reenrolled, 0);

    // Simulate only the administrator submitting the setup page. The actual Agent
    // enrollment request, startup guard, DPAPI writes and heartbeats still run.
    fs.writeFileSync(setup, [
      'const setup = require(' + JSON.stringify(require.resolve('./setup_server')) + ');',
      'setup.openBrowser = async () => {};',
      'setup.startSetupServer = async ({ serverUrl, onEnroll }) => {',
      '  await onEnroll({ serverUrl, enrollmentToken: "authorized-fixture-ticket" });',
      '  return { close: async () => {} };',
      '};',
    ].join('\n'));

    assert.equal((await launch(['--re-enroll']).completion).code, 0);
    const recovery = launch([], true);
    for (let attempt = 0; attempt < 100 && newHeartbeat === 0; attempt++) {
      await new Promise(resolve => setTimeout(resolve, 100));
    }
    assert.equal(reenrolled, 1);
    assert.ok(newHeartbeat > 0);
    assert.equal(secrets.load().apiToken, 'fixture-new-token');
    recovery.child.kill();
    await recovery.completion;
    console.log('Valid service heartbeat → revoked 401 → runtime DPAPI cleanup → authorized setup → new heartbeat: PASS');
  } finally {
    for (const child of children) child.kill();
    await new Promise(resolve => server.close(resolve));
    fs.rmSync(dir, { recursive: true, force: true, maxRetries: 5 });
  }
}
run().catch(error => { console.error(error); process.exitCode = 1; });
