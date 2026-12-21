const form = document.querySelector('#setup');
const stop = document.querySelector('#disable');
const openSetup = document.querySelector('#open-setup');
const setupPage = new URLSearchParams(location.search).has('setup');
const status = document.querySelector('#status');

function parseServer(value) {
  try {
    return new URL(value);
  } catch {
    return null;
  }
}

async function render() {
  const { settings, problem } = await chrome.storage.local.get(['settings', 'problem']);
  form.hidden = Boolean(settings) || !setupPage;
  openSetup.hidden = Boolean(settings) || setupPage;
  stop.hidden = !settings;
  status.textContent = problem || (settings ? 'Enabled for ' + settings.uid : 'Reporting is off.');
}

openSetup.addEventListener('click', () => {
  chrome.tabs.create({ url: chrome.runtime.getURL('popup.html?setup=1') });
});

form.addEventListener('submit', async event => {
  event.preventDefault();
  const data = new FormData(form);
  const uid = data.get('uid').trim();
  const token = data.get('token').trim();
  const address = parseServer(data.get('server'));
  const localServer = address?.protocol === 'http:' && ['localhost', '127.0.0.1'].includes(address.hostname);

  if (!address || (!localServer && address.protocol !== 'https:') || address.username || address.password
    || address.pathname !== '/' || address.search || address.hash) {
    status.textContent = 'Enter an HTTPS server URL or a local HTTP address, without a path.';
    return;
  }

  const hostPattern = address.protocol + '//' + address.hostname + '/*';
  const permissions = { permissions: ['history', 'downloads'], origins: [hostPattern] };
  const submit = form.querySelector('button');
  submit.disabled = true;
  status.textContent = 'Waiting for browser permissions…';

  let stage = 'Browser permission request';
  try {
    if (!await chrome.permissions.request(permissions)) {
      status.textContent = 'Allow both browser history and download permissions to enable reporting.';
      return;
    }

    stage = 'Extension startup';
    status.textContent = 'Checking the browser key with the server…';
    const result = await chrome.runtime.sendMessage({
      action: 'enable',
      settings: { origin: address.origin, hostPattern, uid, token }
    });
    if (!result?.ok) {
      status.textContent = result?.problem || 'The extension did not respond. Reload it from the Extensions page.';
      return;
    }

    form.reset();
    await render();
  } catch (error) {
    const detail = error?.message?.replaceAll(token, '[browser key]') || 'Unknown error';
    status.textContent = stage + ' failed. ' + detail;
  } finally {
    submit.disabled = false;
  }
});

stop.addEventListener('click', async () => {
  stop.disabled = true;

  try {
    const { settings } = await chrome.storage.local.get('settings');
    const result = await chrome.runtime.sendMessage({ action: 'disable' });
    if (!result?.ok) throw new Error('Disable failed');

    if (settings) {
      await chrome.permissions.remove({
        permissions: ['history', 'downloads'], origins: [settings.hostPattern]
      });
    }
    await render();
  } catch {
    status.textContent = 'Could not complete the change. Reopen this panel to check reporting status.';
  } finally {
    stop.disabled = false;
  }
});

chrome.storage.onChanged.addListener(changes => {
  if (changes.settings || changes.problem) render();
});

render();
