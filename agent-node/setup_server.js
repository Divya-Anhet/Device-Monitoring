const http = require('http');
const { spawn } = require('child_process');
const logger = require('./logger');
const { FALLBACK_SERVER_URL } = require('./server_config');

const SETUP_PORT = 7878;
const SETUP_HOST = '127.0.0.1';

function escapeHtmlAttr(str) {
  return String(str || '')
    .replace(/&/g, '&amp;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#39;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;');
}

/**
 * HTML setup page with transparency declaration and token-only enrollment form.
 */
function getSetupHtml(serverUrl = 'http://127.0.0.1:8000') {
  const escapedServerUrl = escapeHtmlAttr(serverUrl);
  return `<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Device Monitoring Setup - Endpoint Enrollment</title>
  <style>
    :root {
      --bg: #0f172a;
      --card-bg: #1e293b;
      --border: #334155;
      --primary: #4f46e5;
      --primary-hover: #4338ca;
      --text: #f8fafc;
      --text-muted: #94a3b8;
      --success: #10b981;
      --danger: #ef4444;
      --warning: #f59e0b;
    }
    * { box-sizing: border-box; margin: 0; padding: 0; }
    body {
      font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif;
      background: var(--bg);
      color: var(--text);
      display: flex;
      align-items: center;
      justify-content: center;
      min-height: 100vh;
      padding: 24px;
    }
    .container {
      width: 100%;
      max-width: 600px;
      background: var(--card-bg);
      border: 1px solid var(--border);
      border-radius: 16px;
      box-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.5);
      overflow: hidden;
    }
    .header {
      padding: 28px 32px 20px;
      border-bottom: 1px solid var(--border);
    }
    .badge {
      display: inline-block;
      padding: 4px 10px;
      background: rgba(79, 70, 229, 0.15);
      border: 1px solid rgba(99, 102, 241, 0.3);
      color: #818cf8;
      font-size: 12px;
      font-weight: 600;
      border-radius: 9999px;
      margin-bottom: 12px;
    }
    h1 {
      font-size: 22px;
      font-weight: 700;
      color: var(--text);
      margin-bottom: 6px;
    }
    p.subtitle {
      color: var(--text-muted);
      font-size: 14px;
    }
    .content {
      padding: 28px 32px;
    }
    .transparency-box {
      background: rgba(15, 23, 42, 0.6);
      border: 1px solid var(--border);
      border-radius: 12px;
      padding: 18px 20px;
      margin-bottom: 24px;
    }
    .transparency-box h2 {
      font-size: 13px;
      text-transform: uppercase;
      letter-spacing: 0.05em;
      color: var(--text-muted);
      margin-bottom: 12px;
    }
    .list-group {
      margin-bottom: 12px;
    }
    .list-title {
      font-size: 13px;
      font-weight: 600;
      display: flex;
      align-items: center;
      gap: 6px;
      margin-bottom: 6px;
    }
    .list-title.collected { color: var(--success); }
    .list-title.never { color: var(--danger); }
    ul {
      list-style-type: none;
      padding-left: 20px;
      font-size: 12px;
      color: var(--text-muted);
      line-height: 1.6;
    }
    ul li::before {
      content: "•";
      color: var(--text-muted);
      display: inline-block;
      width: 1em;
      margin-left: -1em;
    }
    .form-group {
      margin-bottom: 20px;
    }
    label {
      display: block;
      font-size: 13px;
      font-weight: 500;
      color: var(--text);
      margin-bottom: 6px;
    }
    input[type="text"], input[type="url"] {
      width: 100%;
      padding: 11px 14px;
      background: #0f172a;
      border: 1px solid var(--border);
      border-radius: 8px;
      color: #fff;
      font-size: 14px;
      transition: border-color 0.15s ease;
    }
    input[type="text"]:focus, input[type="url"]:focus {
      outline: none;
      border-color: var(--primary);
    }
    input[readonly] {
      background: #0b1220;
      color: var(--text-muted);
      cursor: not-allowed;
      border-style: dashed;
    }
    .token-input {
      font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
      letter-spacing: 0.08em;
    }
    .hint {
      font-size: 11px;
      color: var(--text-muted);
      margin-top: 5px;
    }
    .checkbox-group {
      display: flex;
      align-items: flex-start;
      gap: 10px;
      margin: 22px 0;
      padding: 12px 14px;
      background: rgba(79, 70, 229, 0.08);
      border: 1px solid rgba(99, 102, 241, 0.2);
      border-radius: 8px;
      cursor: pointer;
    }
    .checkbox-group input {
      margin-top: 3px;
      accent-color: var(--primary);
      width: 16px;
      height: 16px;
      cursor: pointer;
    }
    .checkbox-group label {
      font-size: 13px;
      color: #e2e8f0;
      margin-bottom: 0;
      cursor: pointer;
      line-height: 1.4;
    }
    button[type="submit"] {
      width: 100%;
      padding: 13px;
      background: var(--primary);
      border: none;
      border-radius: 8px;
      color: #fff;
      font-size: 14px;
      font-weight: 600;
      cursor: pointer;
      transition: background 0.15s ease, opacity 0.15s ease;
    }
    button[type="submit"]:hover:not(:disabled) {
      background: var(--primary-hover);
    }
    button[type="submit"]:disabled {
      opacity: 0.45;
      cursor: not-allowed;
    }
    .alert {
      padding: 12px 16px;
      border-radius: 8px;
      font-size: 13px;
      margin-bottom: 20px;
      display: none;
    }
    .alert.error {
      display: block;
      background: rgba(239, 68, 68, 0.15);
      border: 1px solid rgba(239, 68, 68, 0.3);
      color: #fca5a5;
    }
    .alert.success {
      display: block;
      background: rgba(16, 185, 129, 0.15);
      border: 1px solid rgba(16, 185, 129, 0.3);
      color: #6ee7b7;
    }
    .success-view {
      display: none;
      text-align: center;
      padding: 24px 0 10px;
    }
    .success-icon {
      width: 54px;
      height: 54px;
      background: rgba(16, 185, 129, 0.15);
      border: 2px solid var(--success);
      color: var(--success);
      border-radius: 50%;
      display: inline-flex;
      align-items: center;
      justify-content: center;
      font-size: 26px;
      margin-bottom: 16px;
    }
  </style>
</head>
<body>
  <div class="container">
    <div class="header">
      <span class="badge">Endpoint Provisioning</span>
      <h1>Device Monitoring Agent Setup</h1>
      <p class="subtitle">Complete enrollment to begin telemetry sync with your IT administrator.</p>
    </div>

    <div class="content">
      <div id="alertBox" class="alert"></div>

      <div id="setupFormView">
        <div class="transparency-box">
          <h2>Transparency & Privacy Policy</h2>
          
          <div class="list-group">
            <div class="list-title collected">
              <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"></polyline></svg>
              What is collected:
            </div>
            <ul>
              <li>Device hardware & operating system telemetry (RAM, Disk, Battery, Model)</li>
              <li>Active foreground application name and window title</li>
              <li>App usage duration, logon/logoff/lock/unlock events, and idle time</li>
              <li>Installed software application inventory &amp; Remote Lock, Unlock and Restart commands</li>
              <li>Screen viewing ONLY when an administrator requests it AND you approve the on-screen prompt; a visible indicator is shown for the whole session and you can stop it at any time. The server temporarily holds the latest frame during viewing. The frame is removed when the session ends.</li>
            </ul>
          </div>

          <div class="list-group">
            <div class="list-title never">
              <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="18" y1="6" x2="6" y2="18"></line><line x1="6" y1="6" x2="18" y2="18"></line></svg>
              What is NEVER collected:
            </div>
            <ul>
              <li>NO keylogging, passwords, or keyboard inputs</li>
              <li>NO screenshots without your explicit approval and NO screen recording</li>
              <li>NO webcam or microphone activation</li>
              <li>NO clipboard contents or private message interception</li>
            </ul>
          </div>
        </div>

        <form id="enrollForm">
          <div class="form-group">
            <label for="serverUrl">Monitoring Server URL (Pre-configured)</label>
            <input type="url" id="serverUrl" name="server_url" readonly tabindex="-1" value="${escapedServerUrl}">
            <div class="hint">Pre-configured monitoring endpoint fixed at build time.</div>
          </div>

          <div class="form-group">
            <label for="enrollToken">Enrollment Token</label>
            <input type="text" id="enrollToken" class="token-input" name="enrollment_token" required placeholder="ENROLL-XXXX-XXXX-XXXX" maxlength="25">
            <div class="hint">The one-time token provided by your system administrator.</div>
          </div>

          <div class="checkbox-group" onclick="document.getElementById('consentCheck').click();">
            <input type="checkbox" id="consentCheck" onclick="event.stopPropagation(); toggleSubmit();">
            <label for="consentCheck">I understand this device is monitored by company IT under the transparent policy above.</label>
          </div>

          <button type="submit" id="submitBtn" disabled>Enroll Device</button>
        </form>
      </div>

      <div id="successView" class="success-view">
        <div class="success-icon">✓</div>
        <h2 style="font-size: 20px; font-weight: 700; color: #fff; margin-bottom: 8px;">Device Enrolled Successfully</h2>
        <p style="font-size: 14px; color: var(--text-muted); line-height: 1.5; margin-bottom: 20px;">
          Your workstation has been authenticated and linked. The agent is now actively transmitting telemetry and monitoring foreground app usage in the background.<br><br>
          You may safely close this browser window.
        </p>
      </div>
    </div>
  </div>

  <script>
    const form = document.getElementById('enrollForm');
    const tokenInput = document.getElementById('enrollToken');
    const consentCheck = document.getElementById('consentCheck');
    const submitBtn = document.getElementById('submitBtn');
    const alertBox = document.getElementById('alertBox');
    const setupFormView = document.getElementById('setupFormView');
    const successView = document.getElementById('successView');

    function toggleSubmit() {
      const isValidToken = /^ENROLL-[A-Z0-9]{4}-[A-Z0-9]{4}-[A-Z0-9]{4}$/i.test(tokenInput.value.trim());
      submitBtn.disabled = !(consentCheck.checked && isValidToken);
    }

    tokenInput.addEventListener('input', (e) => {
      // Auto uppercase token
      e.target.value = e.target.value.toUpperCase();
      toggleSubmit();
    });

    form.addEventListener('submit', async (e) => {
      e.preventDefault();
      alertBox.className = 'alert';
      alertBox.textContent = '';

      const serverUrl = document.getElementById('serverUrl').value.trim().replace(/\\/+$/, '');
      const enrollmentToken = tokenInput.value.trim().toUpperCase();

      if (!/^ENROLL-[A-Z0-9]{4}-[A-Z0-9]{4}-[A-Z0-9]{4}$/.test(enrollmentToken)) {
        alertBox.className = 'alert error';
        alertBox.textContent = 'Token format invalid. Must match ENROLL-XXXX-XXXX-XXXX.';
        return;
      }

      submitBtn.disabled = true;
      submitBtn.textContent = 'Enrolling Device...';

      try {
        const response = await fetch('/enroll', {
          method: 'POST',
          headers: {
            'Content-Type': 'application/json',
          },
          body: JSON.stringify({
            enrollment_token: enrollmentToken,
          }),
        });

        const data = await response.json();

        if (response.ok && data.success) {
          setupFormView.style.display = 'none';
          successView.style.display = 'block';
        } else {
          alertBox.className = 'alert error';
          alertBox.textContent = data.message || 'Enrollment failed. Please check the token and try again.';
          submitBtn.disabled = false;
          submitBtn.textContent = 'Enroll Device';
        }
      } catch (err) {
        alertBox.className = 'alert error';
        alertBox.textContent = 'Network error connecting to local agent. Please ensure the agent is running.';
        submitBtn.disabled = false;
        submitBtn.textContent = 'Enroll Device';
      }
    });
  </script>
</body>
</html>`;
}

/**
 * Open local setup URL in default Windows browser.
 */
function openBrowser(url) {
  return new Promise((resolve, reject) => {
    try {
      const child = spawn('cmd.exe', ['/c', 'start', '', url], {
        detached: true,
        stdio: 'ignore',
      });
      child.on('error', reject);
      child.unref();
      resolve(true);
    } catch (err) {
      reject(err);
    }
  });
}

/**
 * Start the local setup server on 127.0.0.1:7878.
 *
 * @param {Object} options
 * @param {string} [options.serverUrl]
 * @param {string} [options.prefillUrl]
 * @param {Function} options.onEnroll
 * @returns {Promise<{server: http.Server, close: Function}>}
 */
function startSetupServer({ serverUrl, prefillUrl, onEnroll }) {
  const fixedServerUrl = String(serverUrl || prefillUrl || FALLBACK_SERVER_URL).trim().replace(/\/+$/, '');
  let enrollmentState = 'ready';
  return new Promise((resolve, reject) => {
    const server = http.createServer(async (req, res) => {
      const host = req.headers['host'] || '';
      const allowedHosts = [`127.0.0.1:${SETUP_PORT}`, `localhost:${SETUP_PORT}`];

      // DNS Rebinding Protection: Host header must strictly match 127.0.0.1:7878 or localhost:7878
      if (!allowedHosts.includes(host)) {
        res.writeHead(403, { 'Content-Type': 'text/plain' });
        res.end('Forbidden: Invalid Host header (DNS rebinding protection).');
        return;
      }

      const parsedUrl = new URL(req.url, `http://${host}`);

      // Serve Setup UI (GET / or GET /setup)
      if (req.method === 'GET' && (parsedUrl.pathname === '/' || parsedUrl.pathname === '/setup')) {
        res.writeHead(200, {
          'Content-Type': 'text/html; charset=utf-8',
          'Cache-Control': 'no-store, no-cache, must-revalidate',
        });
        res.end(getSetupHtml(fixedServerUrl));
        return;
      }

      // Handle Enrollment POST (/enroll)
      if (req.method === 'POST' && parsedUrl.pathname === '/enroll') {
        const origin = req.headers['origin'] || '';
        const allowedOrigins = [`http://127.0.0.1:${SETUP_PORT}`, `http://localhost:${SETUP_PORT}`];

        // Origin check: must originate from the local setup page
        if (origin && !allowedOrigins.includes(origin)) {
          res.writeHead(403, { 'Content-Type': 'application/json' });
          res.end(JSON.stringify({ success: false, message: 'Forbidden: Invalid request origin.' }));
          return;
        }

        let body = '';
        req.on('data', (chunk) => {
          body += chunk;
          if (body.length > 1e5) { // 100 KB limit
            res.writeHead(413, { 'Content-Type': 'application/json' });
            res.end(JSON.stringify({ success: false, message: 'Payload too large.' }));
            req.destroy();
          }
        });

        req.on('end', async () => {
          let claimed = false;
          try {
            const data = JSON.parse(body || '{}');
            const { enrollment_token } = data;

            if (!enrollment_token) {
              res.writeHead(422, { 'Content-Type': 'application/json' });
              res.end(JSON.stringify({ success: false, message: 'Enrollment Token is required.' }));
              return;
            }

            const enrollmentTokenFormat = enrollment_token.trim();
            if (!/^ENROLL-[A-Z0-9]{4}-[A-Z0-9]{4}-[A-Z0-9]{4}$/i.test(enrollmentTokenFormat)) {
              res.writeHead(422, { 'Content-Type': 'application/json' });
              res.end(JSON.stringify({ success: false, message: 'Invalid token format. Must be ENROLL-XXXX-XXXX-XXXX.' }));
              return;
            }

            if (enrollmentState !== 'ready') {
              res.writeHead(409, { 'Content-Type': 'application/json' });
              res.end(JSON.stringify({ success: false, message: 'An enrollment attempt is in progress or has been accepted. Check the Agent status before retrying.' }));
              return;
            }
            enrollmentState = 'pending';
            claimed = true;
            // Execute enrollment always using the fixed build/config Server URL (never client-supplied override)
            const result = await onEnroll({
              serverUrl: fixedServerUrl,
              enrollmentToken: enrollmentTokenFormat.toUpperCase(),
            });

            enrollmentState = 'accepted';
            res.writeHead(200, { 'Content-Type': 'application/json' });
            res.end(JSON.stringify({
              success: true,
              message: 'Device Enrolled Successfully',
              device_uid: result.device_uid,
            }));
          } catch (err) {
            if (claimed) enrollmentState = err.enrollmentAccepted ? 'accepted' : 'ready';
            logger.warn('Setup enrollment error', err.message);
            res.writeHead(err.status && err.status >= 400 && err.status < 600 ? err.status : 400, {
              'Content-Type': 'application/json',
            });
            res.end(JSON.stringify({
              success: false,
              message: err.message || 'Enrollment request failed.',
            }));
          }
        });
        return;
      }

      // Not found for other routes
      res.writeHead(404, { 'Content-Type': 'text/plain' });
      res.end('Not Found');
    });

    server.listen(SETUP_PORT, SETUP_HOST, () => {
      logger.info(`Setup server listening on http://${SETUP_HOST}:${SETUP_PORT}/setup`);
      resolve({
        server,
        close: () => new Promise((resClose) => server.close(resClose)),
      });
    });

    server.on('error', (err) => {
      reject(err);
    });
  });
}

module.exports = {
  SETUP_PORT,
  SETUP_HOST,
  getSetupHtml,
  openBrowser,
  startSetupServer,
};
