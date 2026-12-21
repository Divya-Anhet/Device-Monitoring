const DEFAULT_SERVER_ORIGIN = 'https://monitor.araza.co.in';
const alarmName = 'send-browser-activity';
const maxPending = 1000;
const unsupportedBrowser = 'This browser does not provide both the browser history and completed download APIs required for reporting.';
let pendingWork = Promise.resolve();

function isAllowedServerOrigin(origin) {
  try {
    const parsed = new URL(origin);
    if (parsed.protocol === 'https:') return true;
    return parsed.protocol === 'http:' && ['localhost', '127.0.0.1'].includes(parsed.hostname.toLowerCase());
  } catch {
    return false;
  }
}

function serialize(work) {
  const result = pendingWork.then(work);
  pendingWork = result.catch(error => console.warn('Chrome reporting operation failed:', error.name));
  return result;
}

async function updateBadge(text, color) {
  await chrome.action.setBadgeBackgroundColor({ color });
  await chrome.action.setBadgeText({ text });
}

async function postEvents(settings, events) {
  if (!isAllowedServerOrigin(settings.origin)) {
    throw new Error('Refusing non-HTTPS server URL: ' + settings.origin);
  }
  const endpoint = settings.origin + '/api/v1/devices/' + settings.uid + '/browser-activity';

  return fetch(endpoint, {
    method: 'POST',
    headers: {
      Authorization: 'Bearer ' + settings.token,
      Accept: 'application/json',
      'Content-Type': 'application/json'
    },
    body: JSON.stringify({ events }),
    credentials: 'omit',
    redirect: 'error',
    signal: AbortSignal.timeout(8000)
  });
}

async function enable(settings) {
  if (!registerActivityListeners()) return { ok: false, problem: unsupportedBrowser };

  let response;
  try {
    response = await postEvents(settings, []);
  } catch {
    return { ok: false, problem: 'Cannot reach the Device Monitoring server. Check the server URL and make sure it is running.' };
  }

  if (response.status === 401) {
    return { ok: false, problem: 'The server rejected this device ID or browser key. Check that they came from the same device.' };
  }

  if (response.status !== 204) {
    return { ok: false, problem: 'The server could not verify the browser key (HTTP ' + response.status + ').' };
  }

  await chrome.storage.local.set({ settings: { ...settings, enabledAt: Date.now() }, queue: [], problem: '' });
  await chrome.alarms.create(alarmName, { periodInMinutes: 0.5 });
  await updateBadge('ON', '#166534');
  return { ok: true };
}

async function disable(problem = '') {
  await chrome.storage.local.remove(['settings', 'queue']);
  await chrome.storage.local.set({ problem });
  await chrome.alarms.clear(alarmName);
  await updateBadge(problem ? '!' : '', '#b91c1c');
}

function enqueue(event, occurredAt, startedAt = occurredAt) {
  return serialize(async () => {
    const { settings, queue = [] } = await chrome.storage.local.get(['settings', 'queue']);
    if (!settings || startedAt < settings.enabledAt) return;
    const recordedEvent = {
      ...event,
      event_id: crypto.randomUUID(),
      occurred_at: new Date(occurredAt).toISOString()
    };
    await chrome.storage.local.set({ queue: [...queue, recordedEvent].slice(-maxPending) });
  });
}

async function flush() {
  const { settings, queue = [] } = await chrome.storage.local.get(['settings', 'queue']);
  if (!settings || !queue.length) return;

  const batch = queue.slice(0, 50);
  try {
    const response = await postEvents(settings, batch);

    if (response.status === 401) {
      await disable('The browser key is no longer valid. Ask your admin for a new key.');
    } else if (response.status === 204) {
      await chrome.storage.local.set({ queue: queue.slice(batch.length), problem: '' });
      await updateBadge('ON', '#166534');
    } else {
      await chrome.storage.local.set({ problem: 'Upload failed (HTTP ' + response.status + ').' });
      await updateBadge('!', '#b91c1c');
    }
  } catch {
    await chrome.storage.local.set({ problem: 'Cannot reach the server. Reporting will retry.' });
    await updateBadge('!', '#b91c1c');
  }
}

async function restoreReporting() {
  const { settings, problem } = await chrome.storage.local.get(['settings', 'problem']);
  if (!settings) return;

  if (await chrome.permissions.contains({
    permissions: ['history', 'downloads'], origins: [settings.hostPattern]
  })) {
    if (!registerActivityListeners()) {
      await disable(unsupportedBrowser);
      return;
    }
    if (!await chrome.alarms.get(alarmName)) {
      await chrome.alarms.create(alarmName, { periodInMinutes: 0.5 });
    }
    await updateBadge(problem ? '!' : 'ON', problem ? '#b91c1c' : '#166534');
  } else {
    await disable('Browser permissions were removed. Enable reporting again to resume.');
  }
}

async function applyManagedPolicy() {
  if (!chrome.storage?.managed) return;
  try {
    const managed = await chrome.storage.managed.get(['server_url', 'device_uid', 'browser_key']);
    if (!managed || !managed.device_uid || !managed.browser_key) return;
    const origin = isAllowedServerOrigin(managed.server_url) ? new URL(managed.server_url).origin : DEFAULT_SERVER_ORIGIN;
    const hostPattern = origin + '/*';
    await chrome.storage.local.set({
      settings: { origin, hostPattern, uid: managed.device_uid, token: managed.browser_key, enabledAt: Date.now(), managed: true },
      problem: ''
    });
    if (!await chrome.alarms.get(alarmName)) {
      await chrome.alarms.create(alarmName, { periodInMinutes: 0.5 });
    }
    await updateBadge('ON', '#166534');
  } catch {}
}

chrome.runtime.onStartup.addListener(() => serialize(async () => { await applyManagedPolicy(); await restoreReporting(); }));
chrome.runtime.onInstalled.addListener(() => serialize(async () => { await applyManagedPolicy(); await restoreReporting(); }));
chrome.permissions.onRemoved.addListener(() => serialize(restoreReporting));
chrome.alarms.onAlarm.addListener(alarm => {
  if (alarm.name === alarmName) serialize(flush);
});

chrome.runtime.onMessage.addListener((message, sender, reply) => {
  if (sender.id !== chrome.runtime.id || !sender.url) return false;
  const page = new URL(sender.url);
  if (page.protocol !== 'chrome-extension:' || page.hostname !== chrome.runtime.id || page.pathname !== '/popup.html') {
    return false;
  }
  if (message.action !== 'enable' && message.action !== 'disable') return false;

  serialize(() => message.action === 'enable' ? enable(message.settings) : disable())
    .then(
      result => reply(result ?? { ok: true }),
      error => {
        const token = message.settings?.token;
        const detail = String(error?.message || error);
        reply({ ok: false, problem: 'Extension startup failed. ' + (token ? detail.replaceAll(token, '[browser key]') : detail) });
      }
    );
  return true;
});

function handleVisit(item) {
  if (!item.url || item.incognito || !Number.isFinite(item.lastVisitTime)) return;
  let url;
  try {
    url = new URL(item.url);
  } catch {
    return;
  }
  if (url.protocol !== 'https:' && url.protocol !== 'http:') return;
  const page = url.origin + url.pathname;
  if (page.length <= 4096) enqueue({ type: 'visit', url: page }, item.lastVisitTime);
}

function handleDownload(change) {
  if (change.state?.current !== 'complete') return;
  const completedAt = Date.now();

  chrome.downloads.search({ id: change.id }).then(([item]) => {
    if (!item || item.incognito || !item.filename || !Number.isFinite(Date.parse(item.startTime))) return;
    const startedAt = Date.parse(item.startTime);
    const fileName = item.filename.split(/[/\\]/).pop().trim();
    if (fileName && fileName.length <= 255) enqueue({ type: 'download', file_name: fileName }, completedAt, startedAt);
  }).catch(error => console.warn('Chrome download reporting failed:', error.name));
}

function registerActivityListeners() {
  const visited = chrome.history?.onVisited;
  const changed = chrome.downloads?.onChanged;
  if (!visited?.addListener || !changed?.addListener || typeof chrome.downloads.search !== 'function') return false;

  if (!visited.hasListener(handleVisit)) visited.addListener(handleVisit);
  if (!changed.hasListener(handleDownload)) changed.addListener(handleDownload);
  return true;
}

chrome.permissions.onAdded.addListener(registerActivityListeners);
registerActivityListeners();
