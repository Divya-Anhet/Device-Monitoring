'use strict';

const assert = require('node:assert/strict');
const { spawn } = require('node:child_process');
const { once } = require('node:events');
const fs = require('node:fs');
const http = require('node:http');
const os = require('node:os');
const path = require('node:path');
const readline = require('node:readline');
const { setTimeout: wait } = require('node:timers/promises');

const encodedFrames = ["/9j/4AAQSkZJRgABAQEAYABgAAD/2wBDAAMCAgMCAgMDAwMEAwMEBQgFBQQEBQoHBwYIDAoMDAsKCwsNDhIQDQ4RDgsLEBYQERMUFRUVDA8XGBYUGBIUFRT/2wBDAQMEBAUEBQkFBQkUDQsNFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBT/wAARCAACAAIDASIAAhEBAxEB/8QAHwAAAQUBAQEBAQEAAAAAAAAAAAECAwQFBgcICQoL/8QAtRAAAgEDAwIEAwUFBAQAAAF9AQIDAAQRBRIhMUEGE1FhByJxFDKBkaEII0KxwRVS0fAkM2JyggkKFhcYGRolJicoKSo0NTY3ODk6Q0RFRkdISUpTVFVWV1hZWmNkZWZnaGlqc3R1dnd4eXqDhIWGh4iJipKTlJWWl5iZmqKjpKWmp6ipqrKztLW2t7i5usLDxMXGx8jJytLT1NXW19jZ2uHi4+Tl5ufo6erx8vP09fb3+Pn6/8QAHwEAAwEBAQEBAQEBAQAAAAAAAAECAwQFBgcICQoL/8QAtREAAgECBAQDBAcFBAQAAQJ3AAECAxEEBSExBhJBUQdhcRMiMoEIFEKRobHBCSMzUvAVYnLRChYkNOEl8RcYGRomJygpKjU2Nzg5OkNERUZHSElKU1RVVldYWVpjZGVmZ2hpanN0dXZ3eHl6goOEhYaHiImKkpOUlZaXmJmaoqOkpaanqKmqsrO0tba3uLm6wsPExcbHyMnK0tPU1dbX2Nna4uPk5ebn6Onq8vP09fb3+Pn6/9oADAMBAAIRAxEAPwD8rri4lvLiWeeV555WLySyMWZ2JySSeSSe9FFFVL4mY0f4UfRH/9k=","/9j/4AAQSkZJRgABAQEAYABgAAD/2wBDAAMCAgMCAgMDAwMEAwMEBQgFBQQEBQoHBwYIDAoMDAsKCwsNDhIQDQ4RDgsLEBYQERMUFRUVDA8XGBYUGBIUFRT/2wBDAQMEBAUEBQkFBQkUDQsNFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBT/wAARCAACAAIDASIAAhEBAxEB/8QAHwAAAQUBAQEBAQEAAAAAAAAAAAECAwQFBgcICQoL/8QAtRAAAgEDAwIEAwUFBAQAAAF9AQIDAAQRBRIhMUEGE1FhByJxFDKBkaEII0KxwRVS0fAkM2JyggkKFhcYGRolJicoKSo0NTY3ODk6Q0RFRkdISUpTVFVWV1hZWmNkZWZnaGlqc3R1dnd4eXqDhIWGh4iJipKTlJWWl5iZmqKjpKWmp6ipqrKztLW2t7i5usLDxMXGx8jJytLT1NXW19jZ2uHi4+Tl5ufo6erx8vP09fb3+Pn6/8QAHwEAAwEBAQEBAQEBAQAAAAAAAAECAwQFBgcICQoL/8QAtREAAgECBAQDBAcFBAQAAQJ3AAECAxEEBSExBhJBUQdhcRMiMoEIFEKRobHBCSMzUvAVYnLRChYkNOEl8RcYGRomJygpKjU2Nzg5OkNERUZHSElKU1RVVldYWVpjZGVmZ2hpanN0dXZ3eHl6goOEhYaHiImKkpOUlZaXmJmaoqOkpaanqKmqsrO0tba3uLm6wsPExcbHyMnK0tPU1dbX2Nna4uPk5ebn6Onq8vP09fb3+Pn6/9oADAMBAAIRAxEAPwD8sb+/udVvrm9vbiW8vLmRpp7i4cvJLIxJZ2Y8sxJJJPJJooornw38CHovyNav8SXqz//Z"];
const jpegFrames = encodedFrames.map(value => Buffer.from(value, 'base64'));

async function until(condition, timeoutMs = 15000) {
  const deadline = Date.now() + timeoutMs;
  while (!condition()) {
    if (Date.now() >= deadline) throw new Error('Fixture condition exceeded its deadline: ' + condition);
    await wait(50);
  }
}

async function run() {
  const temp = fs.mkdtempSync(path.join(os.tmpdir(), 'device-agent-gap21-'));
  process.env.DEVICE_MONITORING_DATA_DIR = temp;
  const { SessionHelperAgent } = require('./session_helper_agent');
  const helper = new SessionHelperAgent({ sessionId: 9, username: 'qa-fixture' });
  const sessions = new Map();
  const heartbeat = [];
  const received = new Set();
  const intervals = new Set();
  let activeSession = null;
  let activityBatches = 0;
  let activityOverlap = false;
  let activitySending = false;
  let holdNextHeartbeat = false;
  let recoveredAfterHang = false;
  let heartbeatHang = false;
  let heartbeatAborted = false;
  let harnessError = null;
  let captureCount = 0;
  let banners = 0;
  let child;
  let childReady = false;

  const server = http.createServer(async (req, res) => {
    try {
      assert.equal(req.headers.authorization, 'Bearer fixture-screen-only');
      const chunks = [];
      for await (const chunk of req) chunks.push(chunk);
      const body = Buffer.concat(chunks);
      const reply = (status, data) => {
        res.writeHead(status, { 'Content-Type': 'application/json' });
        res.end(JSON.stringify(data));
      };
      if (req.url.endsWith('/heartbeat')) {
        heartbeat.push(Date.now());
        const fg = JSON.parse(body).windows_foreground;
        if (fg) received.add(fg.app_name);
        if (activitySending) activityOverlap = true;
        if (holdNextHeartbeat) {
          holdNextHeartbeat = false;
          heartbeatHang = true;
          res.writeHead(200, { 'Content-Type': 'application/json' });
          res.write('{"status":');
          res.once('close', () => { heartbeatAborted = !res.writableEnded; });
          return;
        }
        if (heartbeatHang) recoveredAfterHang = true;
        const interval = activeSession ? 3 : 5;
        intervals.add(interval);
        return reply(200, {
          status: 'acknowledged',
          heartbeat_interval: interval,
          screen_session: activeSession && {
            id: activeSession.id,
            status: activeSession.status,
            requested_by_name: 'QA Fixture Admin',
            requires_consent: true,
            frame_interval: 1,
            max_duration: 30,
            consent_timeout: 20,
          },
        });
      }
      if (req.url.endsWith('/activities')) {
        activityBatches++;
        activitySending = true;
        await wait(3000);
        activitySending = false;
        return reply(200, { accepted: JSON.parse(body).activities.length });
      }
      if (req.url.endsWith('/applications')) return reply(200, {});
      if (req.url.endsWith('/offline-unlock-event')) return reply(200, { should_relock: false });
      const match = /\/screen-sessions\/(\d+)\/(respond|frame|end)$/.exec(req.url);
      assert.ok(match, req.url);
      const session = sessions.get(Number(match[1]));
      assert.ok(session);
      if (match[2] === 'respond') {
        const decision = JSON.parse(body);
        assert.equal(decision.consent_mode, 'interactive');
        if (session.status === 'requested') session.status = decision.allow ? 'active' : 'denied';
        if (!decision.allow) activeSession = null;
        return reply(200, { status: session.status });
      }
      if (match[2] === 'end') {
        session.status = 'ended';
        session.reason = JSON.parse(body).reason;
        if (activeSession === session) activeSession = null;
        return reply(200, { status: 'ended' });
      }
      assert.equal(req.headers['content-type'], 'image/jpeg');
      assert.ok(jpegFrames.some(frame => frame.equals(body)), 'Expected intact fixture JPEG bytes');
      if (session.status !== 'active') {
        return reply(422, { continue: false });
      }
      assert.equal(banners, 1, 'Visible-indicator fixture must be ready during capture and upload');
      session.frames.push(body.toString('base64'));
      return reply(200, { continue: true, frame_count: session.frames.length });
    } catch (err) {
      harnessError = err;
      res.destroy();
    }
  });

  try {
    server.listen(0, '127.0.0.1');
    await once(server, 'listening');
    const origin = 'http://127.0.0.1:' + server.address().port;
    for (const file of fs.readdirSync(__dirname)) {
      if (file.endsWith('.js') && !file.startsWith('test_') || file === 'package.json') {
        fs.copyFileSync(path.join(__dirname, file), path.join(temp, file));
      }
    }
    fs.writeFileSync(path.join(temp, 'config.json'), JSON.stringify({
      server_url: origin,
      device_uid: 'DEV-QAFIX123',
      api_token: 'fixture-screen-only',
      enrolled: true,
      command_journal_migrated: true,
    }));

    helper.screenManager.spawnConsentFn = async () => activeSession?.decision === 'allow';
    helper.screenManager.spawnIndicatorFn = () => {
      banners++;
      return { ready: Promise.resolve(true) };
    };
    helper.screenManager.killProcessFn = () => { banners--; };
    helper.screenManager.captureFrameFn = async (id, signal) => {
      const session = sessions.get(id);
      assert.ok(['active', 'ended'].includes(session.status), 'The helper must only capture after local and server approval');
      assert.equal(banners, 1);
      captureCount++;
      if (session.blockCapture) {
        session.capturePending = true;
        if (!signal.aborted) await new Promise(resolve => signal.addEventListener('abort', resolve, { once: true }));
        session.captureAborted = true;
        return null;
      }
      return jpegFrames[captureCount % jpegFrames.length];
    };

    child = spawn(process.execPath, [path.join(temp, 'agent.js'), '--service', '--mock'], {
      cwd: temp, windowsHide: true, stdio: ['pipe', 'pipe', 'pipe'],
      env: { ...process.env, NODE_PATH: path.join(__dirname, 'node_modules'), DEVICE_MONITORING_SERVER_URL: origin },
    });
    child.stderr.resume();
    child.stdin.on('error', error => { if (child.exitCode === null && !child.killed) harnessError = error; });
    child.once('exit', code => { if (!child.killed) harnessError = new Error('Fixture agent exited with ' + code); });
    const output = readline.createInterface({ input: child.stdout });
    output.on('line', line => {
      if (!line.startsWith('@@IPC_OUT@@')) return;
      const message = JSON.parse(line.slice('@@IPC_OUT@@'.length));
      if (message.type === 'agent_pulse') childReady = true;
      Promise.resolve(helper.handleDirective(message)).catch(err => { harnessError = err; });
    });
    helper.send = msg => !child.killed && child.stdin.write('9\t' + JSON.stringify(msg) + '\n');
    await until(() => childReady && heartbeat.length >= 1);
    const apps = ['Notepad', 'Calculator', 'Chrome'];
    let sample = 0;
    const publishForeground = () => {
      const app = apps[sample++ % apps.length];
      const time = '2026-12-31 12:00:00';
      helper.send({ type: 'helper_heartbeat', session_id: 9 });
      helper.send({
        type: 'foreground', session_id: 9,
        activity: { app_name: app, window_title: app + ' QA fixture', process_name: app + '.exe', started_at: time },
      });
      helper.send({
        type: 'activity', session_id: 9,
        activity: { client_event_id: 'fixture-' + sample, type: 'app_focus', app_name: app, started_at: time },
      });
    };
    publishForeground();
    const publish = setInterval(publishForeground, 1000);
    publish.unref();
    const startSession = (decision, blockCapture = false) => {
      const session = { id: sessions.size + 1, status: 'requested', frames: [], decision, blockCapture };
      sessions.set(session.id, session);
      activeSession = session;
      return session;
    };
    const stopSession = session => { session.status = 'ended'; activeSession = null; };
    const soakSeconds = Number(process.env.DEVICE_AGENT_SOAK_SECONDS || 0);
    const started = Date.now();

    try {
      const first = startSession('allow');
      await until(() => first.frames.length >= 2 || harnessError);
      if (harnessError) throw harnessError;
      assert.equal(new Set(first.frames).size, 2, 'Two changing JPEG frames');
      stopSession(first);
      await until(() => banners === 0);
      const countAfterStop = first.frames.length;

      const denied = startSession('deny');
      const beforeDenial = captureCount;
      await until(() => denied.status === 'denied');
      assert.equal(denied.frames.length, 0);
      assert.equal(captureCount, beforeDenial);

      const blocked = startSession('allow', true);
      await until(() => blocked.capturePending);
      stopSession(blocked);
      await until(() => blocked.captureAborted && banners === 0);
      assert.equal(blocked.frames.length, 0);
      assert.equal(first.frames.length, countAfterStop, 'Server recorded no frames after revocation');
      assert.equal(banners, 0);

      holdNextHeartbeat = true;
      await until(() => heartbeatHang);
      await until(() => heartbeatAborted && recoveredAfterHang, 18000);
      await until(() => activityBatches >= 1 && received.size >= 3 && activityOverlap, 20000);
      assert.deepEqual([...intervals].sort(), [3, 5]);
      assert.ok(activityOverlap, 'Activity upload overlapped a heartbeat exchange');

      while (Date.now() - started < soakSeconds * 1000) {
        const repeated = startSession('allow');
        await until(() => repeated.frames.length >= 3 || harnessError);
        if (harnessError) throw harnessError;
        stopSession(repeated);
        await until(() => banners === 0);
        await wait(15000);
        console.log(JSON.stringify({ elapsed_seconds: Math.floor((Date.now() - started) / 1000), heartbeats: heartbeat.length, sessions: sessions.size }));
      }
    } finally {
      clearInterval(publish);
    }

    if (harnessError) throw harnessError;
    const observed = heartbeat.slice(1).map((value, idx) => value - heartbeat[idx]);
    assert.ok(heartbeat.length >= 8);
    assert.ok(Math.max(...observed) <= 13000, 'One body timeout plus local scheduler delay');
    assert.equal(banners, 0);
    console.log(JSON.stringify({
      result: 'PASS',
      elapsed_seconds: Math.floor((Date.now() - started) / 1000),
      heartbeat_attempts: heartbeat.length, largest_heartbeat_gap_ms: Math.max(...observed), intervals: [...intervals],
      sessions: sessions.size, frames: [...sessions.values()].reduce((n, session) => n + session.frames.length, 0),
      activity_batches: activityBatches, foreground_applications: [...received].sort(),
      recovered_after_body_timeout: recoveredAfterHang, denied_frames: 0, pending_capture_cancelled: true,
    }));
  } finally {
    if (child && child.exitCode === null) {
      const exited = once(child, 'exit');
      child.kill();
      await exited;
    }
    server.closeAllConnections();
    await new Promise(resolve => server.close(resolve));
    fs.rmSync(temp, { recursive: true, force: true, maxRetries: 5 });
  }
}

run().catch(error => { console.error(error); process.exitCode = 1; });
