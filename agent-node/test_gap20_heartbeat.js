'use strict';

const assert = require('node:assert/strict');
const { once } = require('node:events');
const fs = require('node:fs');
const http = require('node:http');
const os = require('node:os');
const path = require('node:path');
const { setTimeout: wait } = require('node:timers/promises');

async function run() {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'device-agent-gap20-'));
  process.env.DEVICE_MONITORING_DATA_DIR = dir;
  const ApiClient = require('./api');
  const { HeartbeatLoop } = require('./heartbeat_loop');
  const { OfflineUnlockQueue } = require('./offline_unlock_queue');
  const { ServiceScreenRelay } = require('./service_screen_relay');
  const { ScreenManager } = require('./screen_manager');

  const server = http.createServer((req, res) => {
    req.resume();
    if (req.url.endsWith('/disconnected')) return res.destroy();
    if (req.url.endsWith('/no-headers')) return;
    if (req.url.endsWith('/no-body')) {
      res.writeHead(200, { 'Content-Type': 'application/json' });
      return res.write('{"pending":');
    }
    res.writeHead(200, { 'Content-Type': 'application/json' });
    res.end('{"status":"acknowledged"}');
  });

  try {
    server.listen(0, '127.0.0.1');
    await once(server, 'listening');
    const client = new ApiClient({ server_url: 'http://127.0.0.1:' + server.address().port });
    for (const endpoint of ['/no-headers', '/no-body']) {
      await assert.rejects(client.request(endpoint, { signal: new AbortController().signal, timeoutMs: 100 }), { name: 'TimeoutError' });
    }
    await assert.rejects(client.request('/disconnected', { timeoutMs: 500 }));
    assert.equal((await client.request('/healthy')).status, 'acknowledged');
    const cancel = new AbortController();
    const pending = client.request('/no-body', { timeoutMs: 2000, signal: cancel.signal });
    cancel.abort();
    await assert.rejects(pending, { name: 'AbortError' });

    const journal = new OfflineUnlockQueue({ baseDir: dir });
    journal.enqueue(Date.now() - 12000);
    let uploaded = 0;
    const drained = await journal.flush({
      async offlineUnlockEvent() {
        if (++uploaded === 1) journal.enqueue();
        return {};
      },
    });
    assert.equal(drained, true);
    assert.equal(uploaded, 2, 'An event added while an earlier upload was pending must survive');

    let inFlight = 0;
    let attempts = 0;
    let failures = 0;
    const timings = [];
    const loop = new HeartbeatLoop(async signal => {
      assert.equal(++inFlight, 1);
      timings.push(Date.now());
      attempts++;
      try {
        if (attempts === 1) {
          await client.request('/no-headers', { signal, timeoutMs: 1050 });
        } else if (attempts === 2) {
          await client.request('/no-body', { signal, timeoutMs: 100 });
        } else {
          await client.request('/healthy', { signal, timeoutMs: 500 });
          loop.stop();
        }
      } finally {
        inFlight--;
      }
    }, { intervalSeconds: 1, onFailure: () => { failures++; } });
    loop.start();
    try {
      for (let i = 0; i < 100 && attempts < 3; i++) await wait(50);
      assert.equal(attempts, 3);
      assert.equal(failures, 2);
      assert.ok(timings[1] - timings[0] >= 1050);
    } finally {
      loop.stop();
    }
    const directives = [];
    const ended = [];
    const relay = new ServiceScreenRelay({
      respondScreenSession: async () => ({}),
      endScreenSession: async (...args) => ended.push(args),
    }, directive => directives.push(directive), { leaseMs: 100 });
    relay.update({ id: 10, status: 'requested', approval_scope: 'fixture-scope' }, 9);
    await relay.consent({ session_id: 9, screen_session_id: 10, decision: 'allow' });
    relay.update({ id: 10, status: 'active', approval_scope: 'other-scope' }, 9);
    assert.equal(directives.at(-1).type, 'screen_stop');
    assert.deepEqual(ended.at(-1), [10, 'approval_scope_changed']);
    relay.update({ id: 11, status: 'requested' }, 9);
    await wait(150);
    assert.equal(directives.at(-1).type, 'screen_stop');
    assert.deepEqual(ended.at(-1), [11, 'screen_authorization_lost']);
    const cadenceStarted = [];
    const cadence = new HeartbeatLoop(async signal => {
      cadenceStarted.push(Date.now());
      await client.request('/healthy', { signal, timeoutMs: 500 });
      const nextSeconds = [5, 3, 5][cadenceStarted.length - 1];
      if (nextSeconds) cadence.setIntervalSeconds(nextSeconds);
      else cadence.stop();
    }, { intervalSeconds: 1 });
    cadence.start();
    try {
      for (let i = 0; i < 400 && cadenceStarted.length < 4; i++) await wait(50);
      assert.equal(cadenceStarted.length, 4);
      const elapsed = cadenceStarted.slice(1).map((started, index) => started - cadenceStarted[index]);
      elapsed.forEach((value, index) => assert.ok(Math.abs(value - [5000, 3000, 5000][index]) < 1500));
      console.log('Observed 5s -> 3s -> 5s heartbeat start gaps in ms:', elapsed);
    } finally {
      cadence.stop();
    }

    let trigger;
    let killed = 0;
    let uploadCalls = 0;
    const endedAfterFailure = [];
    const manager = new ScreenManager({
      apiClient: {
        respondScreenSession: async () => ({ status: 'active' }),
        uploadScreenFrame: async () => { uploadCalls++; },
        endScreenSession: async (...args) => endedAfterFailure.push(args),
      },
      spawnConsentFn: async () => true,
      spawnIndicatorFn: () => ({ ready: Promise.resolve(true) }),
      captureFrameFn: async () => null,
      killProcessFn: () => { killed++; },
      setIntervalFn: callback => { trigger = callback; return 1; },
      setTimeoutFn: () => 1,
      clearIntervalFn: () => {},
      clearTimeoutFn: () => {},
    });
    await manager.handleHeartbeat({ id: 12, status: 'requested' });
    manager.lastFrameAt = Date.now() - 26000;
    trigger();
    await wait(10);
    assert.deepEqual(endedAfterFailure, [[12, 'frame_stream_lost']]);
    assert.equal(killed, 1);
    assert.equal(uploadCalls, 0);
    console.log('PASS GAP-20/GAP-21: header/body deadlines, abort, single flight, reconnect, journal append, scope revocation, helper lease and bounded capture failure.');
  } finally {
    server.closeAllConnections();
    await new Promise(resolve => server.close(resolve));
    fs.rmSync(dir, { recursive: true, force: true, maxRetries: 5 });
  }
}

run().catch(error => { console.error(error); process.exitCode = 1; });
