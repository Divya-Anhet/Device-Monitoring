'use strict';

const assert = require('node:assert/strict');
const { spawn } = require('node:child_process');
const { once } = require('node:events');
const fs = require('node:fs');
const http = require('node:http');
const net = require('node:net');
const os = require('node:os');
const path = require('node:path');
const { setTimeout: delay } = require('node:timers/promises');

async function until(fn, timeout = 15000) {
  const end = Date.now() + timeout;
  while (Date.now() < end) {
    if (await fn()) return;
    await delay(75);
  }
  throw new Error('Fixture condition timed out: ' + fn);
}

async function run() {
  assert.equal(process.platform, 'win32');
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'deviceagent-fresh-fixture-'));
  process.env.DEVICE_MONITORING_DATA_DIR = root;
  const { DpapiSecretStore } = require('./secret_store');
  const enrollmentCalls = [];
  const heartbeatTokens = new Map();
  const children = new Set();
  let release;
  const holdFirstEnrollment = new Promise(resolve => { release = resolve; });
  const backend = http.createServer(async (req, res) => {
    const chunks = [];
    for await (const chunk of req) chunks.push(chunk);
    const reply = (payload) => {
      res.setHeader('Content-Type', 'application/json');
      res.end(JSON.stringify(payload));
    };
    if (req.url === '/api/v1/devices/enroll') {
      const input = JSON.parse(Buffer.concat(chunks));
      const index = enrollmentCalls.push(input);
      if (index === 1) await holdFirstEnrollment;
      return reply({ device_uid: 'DEV-FIXTURE' + index, device_token: 'fresh-fixture-' + index });
    }
    if (req.url === '/api/v1/devices/heartbeat') {
      const token = req.headers.authorization;
      heartbeatTokens.set(token, (heartbeatTokens.get(token) || 0) + 1);
      return reply({ status: 'acknowledged', heartbeat_interval: 1 });
    }
    reply({ accepted: 1 });
  });

  async function stop(proc) {
    if (proc.exitCode !== null || proc.signalCode !== null) return;
    const stopped = once(proc, 'exit');
    proc.kill();
    await stopped;
  }

  try {
    backend.listen(0, '127.0.0.1');
    await once(backend, 'listening');
    const origin = 'http://127.0.0.1:' + backend.address().port;
    const reserved = net.createServer().listen(0, '127.0.0.1');
    await once(reserved, 'listening');
    const setupPort = reserved.address().port;
    await new Promise(resolve => reserved.close(resolve));
    const setup = 'http://127.0.0.1:' + setupPort;
    const app = path.join(root, 'application');
    fs.mkdirSync(app);
    for (const file of fs.readdirSync(__dirname)) {
      if ((file.endsWith('.js') && !file.startsWith('test_')) || file === 'package.json') {
        fs.copyFileSync(path.join(__dirname, file), path.join(app, file));
      }
    }
    // Keep the fixture away from the enrolled device's real port.
    const setupSource = path.join(app, 'setup_server.js');
    const implementation = fs.readFileSync(setupSource, 'utf8');
    assert.ok(implementation.includes('const SETUP_PORT = 7878;'));
    fs.writeFileSync(setupSource, implementation.replace('const SETUP_PORT = 7878;', 'const SETUP_PORT = ' + setupPort + ';'));
    const launch = data => {
      const proc = spawn(process.execPath, [path.join(app, 'agent.js'), '--service', '--mock'], {
        cwd: app, windowsHide: true, stdio: ['ignore', 'pipe', 'pipe'],
        env: { ...process.env, NODE_PATH: path.join(__dirname, 'node_modules'),
          DEVICE_MONITORING_DATA_DIR: data, DEVICE_MONITORING_SERVER_URL: origin },
      });
      children.add(proc);
      proc.stdout.resume();
      proc.stderr.resume();
      return proc;
    };
    const register = (token) => fetch(setup + '/enroll', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', Origin: setup },
      body: JSON.stringify({ enrollment_token: token }),
      signal: AbortSignal.timeout(10000),
    });

    const states = [];
    for (const index of [1, 2]) {
      const data = path.join(root, 'device-' + index);
      states.push(data);
      fs.mkdirSync(data);
      fs.writeFileSync(path.join(data, 'state-layout-v1'), '');
      const proc = launch(data);
      await until(async () => {
        try {
          const response = await fetch(setup + '/setup', { signal: AbortSignal.timeout(500) });
          return response.ok && (await response.text()).includes('name="enrollment_token"');
        } catch { return false; }
      });
      const ticket = index === 1 ? 'ENROLL-AAAA-BBBB-1111' : 'ENROLL-CCCC-DDDD-2222';
      const request = register(ticket);
      if (index === 1) {
        await until(() => enrollmentCalls.length === 1);
        const duplicate = await register('ENROLL-EEEE-FFFF-3333');
        assert.equal(duplicate.status, 409);
        await duplicate.json();
        assert.equal(enrollmentCalls.length, 1);
        release();
      }
      const response = await request;
      assert.equal(response.status, 200);
      assert.equal((await response.json()).device_uid, 'DEV-FIXTURE' + index);
      await until(() => heartbeatTokens.has('Bearer fresh-fixture-' + index));
      const config = JSON.parse(fs.readFileSync(path.join(data, 'config.json'), 'utf8'));
      assert.equal(config.device_uid, 'DEV-FIXTURE' + index);
      assert.equal(config.api_token, undefined);
      assert.equal(new DpapiSecretStore({ baseDir: data }).load().apiToken, 'fresh-fixture-' + index);
      assert.ok(fs.existsSync(path.join(data, 'offline_queue.json')));
      assert.ok(!fs.existsSync(path.join(app, 'offline_queue.json')));
      await stop(proc);
    }

    const beforeRestart = heartbeatTokens.get('Bearer fresh-fixture-1');
    const restarted = launch(states[0]);
    await until(() => heartbeatTokens.get('Bearer fresh-fixture-1') > beforeRestart);
    assert.equal(enrollmentCalls.length, 2, 'Restart must reuse the fixture enrollment.');
    assert.notEqual(enrollmentCalls[0].hardware_uuid, enrollmentCalls[1].hardware_uuid);
    await stop(restarted);
    console.log('PASS fresh loopback: one in-flight enrollment, two assigned fixture UIDs, DPAPI persistence, same-UID restart, and protected-layout activity queue.');
  } finally {
    release();
    for (const proc of children) await stop(proc);
    backend.closeAllConnections();
    await new Promise(resolve => backend.close(resolve));
    fs.rmSync(root, { recursive: true, force: true, maxRetries: 5 });
  }
}

run().catch(err => { console.error(err); process.exitCode = 1; });
