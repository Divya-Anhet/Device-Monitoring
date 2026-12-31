'use strict';

// Isolated HTTP contract check against Laravel and the Windows screen relay.
// Never captures the local desktop. The fixtures are two synthetic 2x2 JPEGs.
const assert = require('node:assert/strict');
const { execFileSync, spawn } = require('node:child_process');
const { randomBytes } = require('node:crypto');
const { once } = require('node:events');
const fs = require('node:fs');
const net = require('node:net');
const os = require('node:os');
const path = require('node:path');
const vm = require('node:vm');
const { setTimeout: wait } = require('node:timers/promises');

const root = path.resolve(__dirname, '../../..');
const agent = path.join(root, 'agent-node');
const frames = ["/9j/4AAQSkZJRgABAQEAYABgAAD/2wBDAAMCAgMCAgMDAwMEAwMEBQgFBQQEBQoHBwYIDAoMDAsKCwsNDhIQDQ4RDgsLEBYQERMUFRUVDA8XGBYUGBIUFRT/2wBDAQMEBAUEBQkFBQkUDQsNFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBT/wAARCAACAAIDASIAAhEBAxEB/8QAHwAAAQUBAQEBAQEAAAAAAAAAAAECAwQFBgcICQoL/8QAtRAAAgEDAwIEAwUFBAQAAAF9AQIDAAQRBRIhMUEGE1FhByJxFDKBkaEII0KxwRVS0fAkM2JyggkKFhcYGRolJicoKSo0NTY3ODk6Q0RFRkdISUpTVFVWV1hZWmNkZWZnaGlqc3R1dnd4eXqDhIWGh4iJipKTlJWWl5iZmqKjpKWmp6ipqrKztLW2t7i5usLDxMXGx8jJytLT1NXW19jZ2uHi4+Tl5ufo6erx8vP09fb3+Pn6/8QAHwEAAwEBAQEBAQEBAQAAAAAAAAECAwQFBgcICQoL/8QAtREAAgECBAQDBAcFBAQAAQJ3AAECAxEEBSExBhJBUQdhcRMiMoEIFEKRobHBCSMzUvAVYnLRChYkNOEl8RcYGRomJygpKjU2Nzg5OkNERUZHSElKU1RVVldYWVpjZGVmZ2hpanN0dXZ3eHl6goOEhYaHiImKkpOUlZaXmJmaoqOkpaanqKmqsrO0tba3uLm6wsPExcbHyMnK0tPU1dbX2Nna4uPk5ebn6Onq8vP09fb3+Pn6/9oADAMBAAIRAxEAPwD8rri4lvLiWeeV555WLySyMWZ2JySSeSSe9FFFVL4mY0f4UfRH/9k=","/9j/4AAQSkZJRgABAQEAYABgAAD/2wBDAAMCAgMCAgMDAwMEAwMEBQgFBQQEBQoHBwYIDAoMDAsKCwsNDhIQDQ4RDgsLEBYQERMUFRUVDA8XGBYUGBIUFRT/2wBDAQMEBAUEBQkFBQkUDQsNFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBT/wAARCAACAAIDASIAAhEBAxEB/8QAHwAAAQUBAQEBAQEAAAAAAAAAAAECAwQFBgcICQoL/8QAtRAAAgEDAwIEAwUFBAQAAAF9AQIDAAQRBRIhMUEGE1FhByJxFDKBkaEII0KxwRVS0fAkM2JyggkKFhcYGRolJicoKSo0NTY3ODk6Q0RFRkdISUpTVFVWV1hZWmNkZWZnaGlqc3R1dnd4eXqDhIWGh4iJipKTlJWWl5iZmqKjpKWmp6ipqrKztLW2t7i5usLDxMXGx8jJytLT1NXW19jZ2uHi4+Tl5ufo6erx8vP09fb3+Pn6/8QAHwEAAwEBAQEBAQEBAQAAAAAAAAECAwQFBgcICQoL/8QAtREAAgECBAQDBAcFBAQAAQJ3AAECAxEEBSExBhJBUQdhcRMiMoEIFEKRobHBCSMzUvAVYnLRChYkNOEl8RcYGRomJygpKjU2Nzg5OkNERUZHSElKU1RVVldYWVpjZGVmZ2hpanN0dXZ3eHl6goOEhYaHiImKkpOUlZaXmJmaoqOkpaanqKmqsrO0tba3uLm6wsPExcbHyMnK0tPU1dbX2Nna4uPk5ebn6Onq8vP09fb3+Pn6/9oADAMBAAIRAxEAPwD8sb+/udVvrm9vbiW8vLmRpp7i4cvJLIxJZ2Y8sxJJJPJJooornw38CHovyNav8SXqz//Z"].map(base64 => Buffer.from(base64, 'base64'));
const fixtureToken = 'dvt_local_http_fixture_not_enrolled';
const fixtureLogin = 'local-screen-qa@example.test';
const fixturePassword = 'local-fixture-password-only';

async function until(check, timeout = 12000) {
  const end = Date.now() + timeout;
  for (;;) {
    const result = await check();
    if (result) return result;
    if (Date.now() >= end) throw new Error('Timed out waiting for local fixture state: ' + check);
    await wait(100);
  }
}

async function openHeadlessViewer(temp, origin, cookies, location) {
  const binary = process.env.GAP_QA_HEADLESS;
  if (!binary) return null;
  const profile = path.join(temp, 'first-frame-browser');
  const browser = spawn(binary, [
    '--headless=new', '--disable-gpu', '--remote-debugging-port=0',
    '--remote-debugging-address=127.0.0.1', '--user-data-dir=' + profile,
    '--disable-background-networking', '--disable-component-update', '--disable-sync',
    '--disable-extensions', '--no-first-run', '--no-default-browser-check',
    '--host-resolver-rules=MAP * ~NOTFOUND, EXCLUDE localhost, EXCLUDE 127.0.0.1',
    'about:blank',
  ], { cwd: temp, windowsHide: true, stdio: 'ignore' });
  let socket;
  const issued = new Map();
  const close = async () => {
    socket?.close();
    if (browser.exitCode === null) {
      const completed = once(browser, 'exit');
      browser.kill();
      await completed;
    }
  };
  try {
    const portFile = path.join(profile, 'DevToolsActivePort');
    await until(() => fs.existsSync(portFile), 30000);
    const port = Number(fs.readFileSync(portFile, 'utf8').split(/\r?\n/, 1)[0]);
    const targets = await (await fetch('http://127.0.0.1:' + port + '/json/list')).json();
    socket = new WebSocket(targets.find(target => target.type === 'page').webSocketDebuggerUrl);
    await once(socket, 'open');
    socket.addEventListener('message', event => {
      const message = JSON.parse(event.data);
      const handler = issued.get(message.id);
      if (handler) handler(message);
    });
    let sequence = 0;
    const cdp = (method, params = {}) => new Promise((resolve, reject) => {
      const id = ++sequence;
      const timer = setTimeout(() => {
        issued.delete(id);
        reject(new Error('Browser fixture command timed out: ' + method));
      }, 5000);
      issued.set(id, message => {
        clearTimeout(timer);
        issued.delete(id);
        if (message.error) reject(new Error(message.error.message));
        else resolve(message.result);
      });
      socket.send(JSON.stringify({ id, method, params }));
    });
    const value = async expression => {
      const result = await cdp('Runtime.evaluate', { expression, returnByValue: true });
      return result.result?.value;
    };
    await cdp('Network.enable');
    await cdp('Network.setCookies', { cookies: [...cookies].map(([name, value]) => ({ name, value, url: origin })) });
    await cdp('Page.navigate', { url: origin + location });

    const pixel = "(() => {\n  const image = document.querySelector('img[alt=\"Live employee workstation view\"]');\n  if (!image || image.naturalWidth !== 2 || !image.getAttribute('src')?.startsWith('blob:')) return null;\n  const canvas = document.createElement('canvas');\n  canvas.width = canvas.height = 2;\n  const ctx = canvas.getContext('2d');\n  ctx.drawImage(image, 0, 0);\n  return Array.from(ctx.getImageData(0, 0, 2, 2).data).join(',');\n})()";
    const first = await until(() => value(pixel), 15000);
    await until(async () => {
      const current = await value(pixel);
      return current && current !== first;
    });
    console.log('PASS headless Chrome decoded changing JPEG pixels in the actual Laravel viewer.');
    return {
      async verifyStopped() {
        await until(() => value("(() => {\n  const image = document.querySelector('img[alt=\"Live employee workstation view\"]');\n  return image && !image.getAttribute('src') && document.body.innerText.includes('Session ended');\n})()"));
        console.log('PASS headless Chrome cleared the frame after administrator stop.');
      },
      close,
    };
  } catch (error) {
    await close();
    throw error;
  }
}

async function run() {
  const temp = fs.mkdtempSync(path.join(os.tmpdir(), 'device-gap-laravel-'));
  const storage = path.join(temp, 'storage');
  process.env.DEVICE_MONITORING_DATA_DIR = temp;
  const ApiClient = require(path.join(agent, 'api'));
  const { SessionHelperAgent } = require(path.join(agent, 'session_helper_agent'));
  const { ServiceScreenRelay } = require(path.join(agent, 'service_screen_relay'));
  const { ServiceSessionCoordinator } = require(path.join(agent, 'ipc_bridge'));
  const { HeartbeatLoop } = require(path.join(agent, 'heartbeat_loop'));
  let server;
  let heartbeat;
  let relay;
  let browserFixture;
  let serverLog = '';

  try {
    const listener = net.createServer().listen(0, '127.0.0.1');
    await once(listener, 'listening');
    const port = listener.address().port;
    await new Promise(resolve => listener.close(resolve));
    const origin = 'http://127.0.0.1:' + port;
    for (const relative of ['app/private', 'framework/cache/data', 'framework/sessions', 'framework/views', 'logs']) {
      fs.mkdirSync(path.join(storage, relative), { recursive: true });
    }
    const database = path.join(temp, 'qa.sqlite');
    fs.writeFileSync(database, '');
    const env = {
      ...process.env,
      APP_ENV: 'local',
      APP_DEBUG: 'false',
      LOG_CHANNEL: 'single',
      QA_FIXTURE_ROOT: root,
      APP_KEY: 'base64:' + randomBytes(32).toString('base64'),
      APP_URL: origin,
      APP_CONFIG_CACHE: path.join(temp, 'config-cache.php'),
      APP_ROUTES_CACHE: path.join(temp, 'routes-cache.php'),
      APP_EVENTS_CACHE: path.join(temp, 'events-cache.php'),
      LARAVEL_STORAGE_PATH: storage,
      VIEW_COMPILED_PATH: path.join(storage, 'framework/views'),
      DB_CONNECTION: 'sqlite', DB_DATABASE: database, DB_URL: '',
      SESSION_DRIVER: 'file', SESSION_DOMAIN: '', SESSION_SECURE_COOKIE: 'false',
      CACHE_STORE: 'file', QUEUE_CONNECTION: 'sync', MAIL_MAILER: 'array',
      SCREEN_VIEW_FRAME_INTERVAL: '1',
      QA_FIXTURE_TOKEN: fixtureToken,
      QA_FIXTURE_EMAIL: fixtureLogin,
      QA_FIXTURE_PASSWORD: fixturePassword,
    };
    const php = args => execFileSync('php.exe', args, { cwd: root, env, encoding: 'utf8', windowsHide: true, timeout: 60000 });
    php(['artisan', 'migrate', '--force']);
    const seedPath = path.join(temp, 'seed.php');
    fs.writeFileSync(seedPath, "<?php\n$root = $argv[1];\nrequire $root . '/vendor/autoload.php';\n$app = require $root . '/bootstrap/app.php';\n$app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap();\nif (config('database.default') !== 'sqlite' || !str_contains(config('database.connections.sqlite.database'), 'device-gap-laravel-')) {\n    throw new RuntimeException('Isolated SQLite fixture required.');\n}\nApp\\Models\\User::factory()->create([\n    'name' => 'Local HTTP Fixture Admin',\n    'email' => getenv('QA_FIXTURE_EMAIL'),\n    'role' => 'super_admin',\n    'password' => Illuminate\\Support\\Facades\\Hash::make(getenv('QA_FIXTURE_PASSWORD')),\n    'two_factor_enabled' => false,\n]);\n$employee = App\\Models\\Employee::factory()->create();\n$device = App\\Models\\Device::factory()->enrolled()->create([\n    'employee_id' => $employee->id,\n    'platform' => 'windows',\n    'last_seen_at' => now(),\n    'api_token_hash' => hash('sha256', getenv('QA_FIXTURE_TOKEN')),\n    'admin_locked' => false,\n]);\necho $device->id;\n");
    const deviceId = Number(php([seedPath, root]).trim());
    assert.ok(deviceId > 0);

    const router = path.join(temp, 'router.php');
    fs.writeFileSync(router, "<?php\n$root = getenv('QA_FIXTURE_ROOT');\n$target = realpath($root . '/public' . parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));\nif ($target && is_file($target) && str_starts_with($target, realpath($root . '/public') . DIRECTORY_SEPARATOR) && !str_ends_with($target, '.php')) {\n    return false;\n}\nrequire $root . '/vendor/autoload.php';\n$app = require $root . '/bootstrap/app.php';\n$app->useStoragePath(getenv('LARAVEL_STORAGE_PATH'));\n$app->handleRequest(Illuminate\\Http\\Request::capture());\n");
    server = spawn('php.exe', ['-S', '127.0.0.1:' + port, '-t', 'public', router], {
      cwd: root, env, windowsHide: true, stdio: ['ignore', 'ignore', 'pipe'],
    });
    server.stderr.on('data', chunk => { serverLog = (serverLog + chunk.toString()).slice(-5000); });
    await until(async () => {
      try { return (await fetch(origin + '/up', { signal: AbortSignal.timeout(500) })).ok; }
      catch { return false; }
    });

    const cookies = new Map();
    async function adminGetOrPost(endpoint, { method = 'GET', body } = {}) {
      const headers = {
        Cookie: [...cookies].map(([key, value]) => key + '=' + value).join('; '),
        Accept: 'application/json',
      };
      if (method === 'POST') {
        headers['Content-Type'] = 'application/json';
        headers['X-XSRF-TOKEN'] = decodeURIComponent(cookies.get('XSRF-TOKEN'));
      }
      const response = await fetch(origin + endpoint, {
        method, headers, redirect: 'manual', signal: AbortSignal.timeout(5000),
        body: body === undefined ? undefined : JSON.stringify(body),
      });
      for (const cookie of response.headers.getSetCookie()) {
        const pair = cookie.split(';', 1)[0];
        const at = pair.indexOf('=');
        cookies.set(pair.slice(0, at), pair.slice(at + 1));
      }
      return response;
    }

    assert.equal((await adminGetOrPost('/admin/login')).status, 200);
    const login = await adminGetOrPost('/admin/login', {
      method: 'POST', body: { email: fixtureLogin, password: fixturePassword },
    });
    assert.equal(login.status, 302);

    const api = new ApiClient({ server_url: origin, api_token: fixtureToken });
    const helper = new SessionHelperAgent({ sessionId: 9, username: 'local-http-fixture' });
    let allow = true;
    let banner = false;
    let captures = 0;
    let acknowledgements = 0;
    helper.screenManager.spawnConsentFn = async () => allow;
    helper.screenManager.spawnIndicatorFn = () => {
      banner = true;
      return { ready: Promise.resolve(true) };
    };
    helper.screenManager.killProcessFn = () => { banner = false; };
    helper.screenManager.captureFrameFn = async () => {
      assert.ok(banner);
      return frames[captures++ % frames.length];
    };
    const coordinator = new ServiceSessionCoordinator({
      emitFn: directive => { void helper.handleDirective(directive); },
      handlers: {
        onScreenConsentResult: message => relay.consent(message),
        onScreenFrame: message => relay.frame(message),
        onScreenStop: message => relay.helperStopped(message),
      },
    });
    relay = new ServiceScreenRelay(api, directive => coordinator.sendToService(directive));
    helper.send = msg => coordinator.handleRawLine('9\t' + JSON.stringify(msg)).accepted;
    heartbeat = new HeartbeatLoop(async signal => {
      helper.send({ type: 'helper_heartbeat', session_id: 9 });
      const result = await api.heartbeat({
        capabilities: { screen_view: true, screen_view_requires_consent: true },
        windows_foreground: {
          app_name: 'Notepad', window_title: 'Local synthetic fixture',
          started_at: new Date().toISOString().replace(/\.\d{3}Z$/, '+00:00'),
        },
      }, signal);
      acknowledgements++;
      heartbeat.setIntervalSeconds(result.heartbeat_interval);
      relay.update(result.screen_session, 9);
    }, { intervalSeconds: 1 });
    heartbeat.start();
    await until(() => acknowledgements > 0);

    const request = async () => {
      const response = await adminGetOrPost('/admin/devices/' + deviceId + '/screen-sessions', { method: 'POST', body: {} });
      assert.equal(response.status, 201, 'Authenticated administrator can request capture');
      return (await response.json()).session_id;
    };

    const id = await request();
    const location = '/admin/screen-sessions/' + id;
    const status = async endpoint => {
      const response = await adminGetOrPost(endpoint + '/status');
      assert.equal(response.status, 200);
      return response.json();
    };
    const state = await until(async () => {
      const value = await status(location);
      return value.frame_count >= 2 && value;
    }, 20000);
    assert.equal(state.stream_state, 'streaming');
    assert.ok(state.first_frame_at);
    assert.ok(Date.parse(state.last_frame_at) > Date.parse(state.first_frame_at));
    const frame = await adminGetOrPost(location + '/frame');
    assert.equal(frame.status, 200);
    assert.equal(frame.headers.get('content-type'), 'image/jpeg');
    const delivered = Buffer.from(await frame.arrayBuffer());
    assert.ok(frames.some(expected => expected.equals(delivered)));
    assert.equal((await fetch(origin + location + '/frame', { redirect: 'manual' })).status, 302);

    const page = await adminGetOrPost(location);
    assert.equal(page.status, 200);
    const markup = await page.text();
    const script = /(<script>\s*)(function screenSessionViewer[\s\S]+?)<\/script>/.exec(markup);
    assert.ok(script, 'Rendered viewer script');
    const context = {
      document: { hidden: false }, setTimeout, clearTimeout, setInterval, clearInterval, AbortController, URL,
      fetch: async (url, opts) => fetch(origin + url, {
        ...opts, headers: { ...opts.headers, Cookie: [...cookies].map(([key, val]) => key + '=' + val).join('; ') },
      }),
    };
    vm.runInNewContext(script[2], context);
    const ui = context.screenSessionViewer(state, location + '/status', location + '/frame', 1000);
    await ui.loadNextFrame();
    assert.ok(ui.frameSrc, 'Viewer received a candidate image');
    const blob = await fetch(ui.frameSrc);
    const uiBytes = Buffer.from(await blob.arrayBuffer());
    assert.ok(frames.some(expected => expected.equals(uiBytes)));
    ui.displayed = true;
    assert.equal(ui.streamLabel(), 'Viewing');
    browserFixture = await openHeadlessViewer(temp, origin, cookies, location);
    assert.equal((await adminGetOrPost(location + '/stop', { method: 'POST', body: {} })).status, 200);
    await ui.pollStatus();
    assert.equal(ui.frameSrc, null);
    await browserFixture?.verifyStopped();
    await until(() => !banner);
    assert.equal((await adminGetOrPost(location + '/frame')).status, 404);
    await assert.rejects(api.uploadScreenFrame(id, frames[0]), { status: 422 });

    allow = false;
    const beforeDeny = captures;
    const denyId = await request();
    const denied = await until(async () => {
      const value = await status('/admin/screen-sessions/' + denyId);
      return value.status === 'denied' && value;
    });
    assert.equal(denied.frame_count, 0);
    assert.equal(captures, beforeDeny);
    assert.equal(banner, false);
    assert.ok(acknowledgements >= 3);
    console.log('PASS real Laravel loopback: authenticated request, explicit consent, two JPEG frames, timestamps, viewer image data, protected retrieval, stop, post-stop rejection, denial and continuous heartbeat.');
  } catch (error) {
    const logDir = path.join(storage, 'logs');
    if (fs.existsSync(logDir)) {
      for (const file of fs.readdirSync(logDir).filter(name => name.endsWith('.log'))) {
        const entries = fs.readFileSync(path.join(logDir, file), 'utf8').split(/\r?\n/);
        console.error(entries.filter(line => /\.ERROR:/.test(line)).map(line => line.split(' {"exception"')[0]).slice(-4).join('\n'));
      }
    }
    if (serverLog) console.error(serverLog.split(/\r?\n/).slice(-8).join('\n'));
    throw error;
  } finally {
    heartbeat?.stop();
    relay?.close();
    await browserFixture?.close();
    if (server && server.exitCode === null) {
      const stopped = once(server, 'exit');
      server.kill();
      await stopped;
    }
    fs.rmSync(temp, { recursive: true, force: true, maxRetries: 5 });
  }
}

run().catch(error => { console.error(error); process.exitCode = 1; });
