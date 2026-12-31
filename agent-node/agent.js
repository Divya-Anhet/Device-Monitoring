const fs = require('fs');
const path = require('path');
const readline = require('readline');
const os = require('os');
const { v4: uuidv4 } = require('uuid');
const { spawn, execFile } = require('child_process');
const { promisify } = require('util');
const execFileAsync = promisify(execFile);

const logger = require('./logger');
const queue = require('./queue');
const ApiClient = require('./api');
const { getEnrollmentData, getHeartbeatTelemetry } = require('./sysinfo');
const CommandExecutor = require('./commands');
const { LockManager } = require('./lock_manager');
const { ScreenManager } = require('./screen_manager');
const RustDeskManager = require('./rustdesk_manager');
const { RemoteSupport } = require('./remote_support');
const { DpapiSecretStore } = require('./secret_store');
const { OfflineUnlockQueue } = require('./offline_unlock_queue');
const WindowTracker = require('./window_tracker');
const SessionMonitor = require('./session_monitor');
const AppScanner = require('./app_scanner');
const { formatDateTime } = require('./date_helper');
const { flushActivityQueue } = require('./activity_uploader');
const { startSetupServer, openBrowser, SETUP_PORT, SETUP_HOST } = require('./setup_server');
const { acquireSingleInstanceLock } = require('./single_instance');
const { resolveServerUrl } = require('./server_config');
const { ServiceSessionCoordinator } = require('./ipc_bridge');
const { ServiceScreenRelay } = require('./service_screen_relay');
const { HeartbeatLoop } = require('./heartbeat_loop');
const { PolicyManager } = require('./policy_manager');
const { WebsitePolicy } = require('./website_policy');
const { legacyBlockedUrls } = require('./policy_manager');
const pkg = require('./package.json');

const isMockMode = process.argv.includes('--mock');
const isServiceMode = process.argv.includes('--service');
const isReEnrollMode = process.argv.includes('--re-enroll');
const REENROLL_REQUIRED_EXIT = 78;
const DATA_DIR = process.env.DEVICE_MONITORING_DATA_DIR
  ? path.resolve(process.env.DEVICE_MONITORING_DATA_DIR)
  : isServiceMode
    ? path.join(process.env.ProgramData || 'C:\\ProgramData', 'DeviceAgent')
    : __dirname;

try {
  if (!fs.existsSync(DATA_DIR)) {
    fs.mkdirSync(DATA_DIR, { recursive: true });
  }
} catch (err) {
  logger.warn(`Could not create DATA_DIR (${DATA_DIR})`, err.message);
}

const CONFIG_FILE = path.join(DATA_DIR, 'config.json');

function loadConfig() {
  try {
    if (fs.existsSync(CONFIG_FILE)) {
      return JSON.parse(fs.readFileSync(CONFIG_FILE, 'utf8'));
    }
  } catch (err) {
    logger.warn('Failed to read config.json', err.message);
  }
  return {};
}

function saveConfig(config, { required = false } = {}) {
  try {
    const sanitized = { ...(config || {}) };
    delete sanitized.api_token;
    fs.writeFileSync(CONFIG_FILE, JSON.stringify(sanitized, null, 2), 'utf8');
  } catch (err) {
    logger.error('Failed to save config.json', err.message);
    if (required) throw err;
  }
}

function clearEnrollmentStateFiles({ baseDir = DATA_DIR, config = {}, saveConfigFn = saveConfig, requireAdmin = false } = {}) {
  if (config && typeof config === 'object') {
    delete config.api_token;
    delete config.device_uid;
    if (requireAdmin) {
      config.enrolled = true;
      config.requires_reenrollment = true;
    } else {
      delete config.enrolled;
      delete config.requires_reenrollment;
    }
    saveConfigFn(config);
  }

  const filesToRemove = [
    'secrets.dpapi',
    'device_secret.dpapi',
    'lock_state.json',
    'offline_unlock_queue.json',
    'executed_commands.json',
  ];
  for (const filename of filesToRemove) {
    const target = path.join(baseDir, filename);
    try {
      if (fs.existsSync(target)) {
        fs.unlinkSync(target);
      }
    } catch (err) {
      logger.warn(`Failed to remove ${filename} during 401 reset`, err.message);
    }
  }
}

function askQuestion(query) {
  const rl = readline.createInterface({
    input: process.stdin,
    output: process.stdout,
  });

  return new Promise((resolve) => {
    rl.question(query, (ans) => {
      rl.close();
      resolve(ans.trim());
    });
  });
}

/**
 * Print transparency banner and trigger Windows toast notification
 */
function showTransparencyNotice() {
  console.log(`
\x1b[36m========================================================================================\x1b[0m
\x1b[1m\x1b[33m[TRANSPARENCY NOTICE - CORPORATE IT DEVICE MONITORING]\x1b[0m
 This workstation is actively monitored by Company IT for operational security and inventory.
 
 \x1b[32m✔ WHAT IS COLLECTED:\x1b[0m
   - Device status, hardware metrics (RAM, Disk, Battery, Model, OS)
   - Active foreground application name and window title
   - App usage duration, user login/logout/lock/unlock events, and idle time
   - Installed applications inventory
   - Remote Lock, Unlock and Restart commands
   - Screen viewing ONLY when an administrator requests it AND you approve the on-screen prompt; a visible indicator is shown for the whole session and you can stop it at any time. Screen images are never recorded or saved.

 \x1b[31m✖ WHAT IS NEVER COLLECTED (STRICT PRIVACY POLICY):\x1b[0m
   - NO keystrokes or password logging
   - NO screenshots without your explicit approval, NO screen recording or saved screen images
   - NO webcam or microphone capture
   - NO clipboard contents or private message intercept
\x1b[36m========================================================================================\x1b[0m
`);

  // Windows Toast / Balloon notification using PowerShell
  if (!isMockMode) {
    try {
      const psScript = `
        [reflection.assembly]::loadwithpartialname('System.Windows.Forms') | Out-Null
        $notify = New-Object System.Windows.Forms.NotifyIcon
        $notify.Icon = [System.Drawing.SystemIcons]::Information
        $notify.Visible = $True
        $notify.ShowBalloonTip(5000, 'IT Monitoring Active', 'This device is monitored by company IT (Telemetry, app usage & lock control).', [System.Windows.Forms.ToolTipIcon]::Info)
      `;
      spawn('powershell.exe', ['-NoProfile', '-Command', psScript], { detached: true, stdio: 'ignore' }).unref();
    } catch (e) {}
  }
}

/**
 * Perform actual device enrollment handshake against the Laravel API.
 * Shared between Browser Setup flow and Terminal Fallback flow.
 */
async function performEnrollment(apiClient, enrollmentToken, config, secretStore = null) {
  logger.info('Gathering system information for enrollment handshake...');
  const enrollmentPayload = isMockMode
    ? {
        enrollment_token: enrollmentToken,
        hardware_uuid: 'mock-guid-' + Math.random().toString(36).substring(2, 9),
        platform: 'windows',
        os_name: 'Microsoft Windows 11 Pro (Mock)',
        os_version: '10.0.22631',
        device_name: 'DEMO-LAPTOP-MOCK',
        serial_number: 'MOCK-SR-9988',
      }
    : await getEnrollmentData(enrollmentToken);

  enrollmentPayload.accepted_consent = true;
  logger.info('Sending enrollment request to server...');
  const enrollResult = await apiClient.enroll(enrollmentPayload);

  const nextConfig = {
    ...config,
    api_token: enrollResult?.device_token,
    device_uid: enrollResult?.device_uid,
    enrolled: true,
  };
  try {
    if (typeof nextConfig.api_token !== 'string' || !nextConfig.api_token ||
        typeof nextConfig.device_uid !== 'string' || !nextConfig.device_uid) {
      throw new Error('The enrollment response is missing required device credentials.');
    }
    if (secretStore) {
      secretStore.save({
        apiToken: nextConfig.api_token,
        deviceSecret: enrollResult.device_secret || '',
        offlineGraceSeconds: enrollResult.offline_grace_seconds || 120,
      });
    }
    saveConfig(nextConfig, { required: true });
  } catch {
    const err = new Error('The server accepted enrollment, but this device could not save enrollment locally. Contact IT before retrying.');
    err.status = 503;
    err.enrollmentAccepted = true;
    throw err;
  }
  Object.assign(config, nextConfig);
  apiClient.setCredentials(config.api_token, config.device_uid);
  logger.info(`Device successfully enrolled! Assigned UID: [${config.device_uid}]`);

  return enrollResult;
}

/**
 * Handle initial enrollment either via local setup web page or console fallback.
 */
async function ensureEnrolled(config, apiClient, secretStore) {
  if (config.api_token) {
    logger.info(`Using existing device credentials. UID: [${config.device_uid || 'Unknown'}]`);
    return;
  }

  if (isServiceMode && config.enrolled === true && !isReEnrollMode) {
    logger.error('Device was previously enrolled, but DPAPI credentials are missing/revoked. Admin re-enrollment (--re-enroll) is required; setup server remains disabled.');
    process.exit(REENROLL_REQUIRED_EXIT);
  }

  const fixedServerUrl = config.server_url;
  const setupUrl = `http://${SETUP_HOST}:${SETUP_PORT}/setup`;
  let setupHandle = null;

  try {
    // Start local setup server
    setupHandle = await startSetupServer({
      serverUrl: fixedServerUrl,
      onEnroll: async ({ serverUrl, enrollmentToken }) => {
        config.server_url = serverUrl || fixedServerUrl;
        apiClient.serverUrl = config.server_url;
        const result = await performEnrollment(apiClient, enrollmentToken, config, secretStore);

        // Allow response to send back to browser before shutting down setup server
        setTimeout(async () => {
          if (setupHandle) {
            logger.info('Shutting down local setup server...');
            await setupHandle.close().catch(() => {});
            setupHandle = null;
          }
        }, 800);

        return result;
      },
    });

    console.log(`\n\x1b[32m[SETUP READY]\x1b[0m Open browser to complete device enrollment:`);
    console.log(`\x1b[1m\x1b[36m   -> ${setupUrl}\x1b[0m\n`);

    // Setup opens this page in the interactive employee session.
    let browserOpened = false;
    if (!isServiceMode) {
      try {
        await openBrowser(setupUrl);
        browserOpened = true;
      } catch {
        logger.warn('Open the local setup URL in your browser to enroll.');
      }
    }
    // Wait until enrollment completes via the web setup page
    await new Promise((resolve) => {
      const checkInterval = setInterval(() => {
        if (config.api_token) {
          clearInterval(checkInterval);
          resolve();
        }
      }, 500);

      if (!isServiceMode) {
        // Console fallback option if user presses Ctrl+C or wants terminal entry
        // Provide fallback prompt after 15 seconds or immediately if browser failed
        const fallbackDelay = browserOpened ? 15000 : 2000;
        setTimeout(async () => {
          if (!config.api_token && setupHandle) {
            console.log(`\x1b[33m[TIP]\x1b[0m Setup page still waiting at ${setupUrl}.`);
            console.log(`      Or you can enter the enrollment token directly in this console:`);
            const terminalToken = await askQuestion('Enter Enrollment Token (or leave blank to keep using browser): ');
            if (terminalToken && !config.api_token) {
              try {
                await performEnrollment(apiClient, terminalToken.trim().toUpperCase(), config, secretStore);
                if (setupHandle) {
                  await setupHandle.close().catch(() => {});
                  setupHandle = null;
                }
                resolve();
              } catch (err) {
                logger.error(`Console enrollment failed: ${err.message}`);
              }
            }
          }
        }, fallbackDelay);
      }
    });
  } catch (err) {
    logger.warn(`Could not start setup web server (${err.message}). Falling back to console prompt.`);
    if (setupHandle) {
      await setupHandle.close().catch(() => {});
      setupHandle = null;
    }

    if (isServiceMode) throw err;

    // Console fallback (fixed server URL from build/env/config; user enters token only)
    config.server_url = fixedServerUrl;
    apiClient.serverUrl = fixedServerUrl;
    console.log(`\nMonitoring Server URL (fixed): ${fixedServerUrl}`);

    const token = await askQuestion('Enter Enrollment Token (e.g. ENROLL-XXXX-XXXX-XXXX): ');
    if (!token) {
      logger.error('Enrollment token required. Exiting.');
      process.exit(1);
    }
    await performEnrollment(apiClient, token.trim().toUpperCase(), config, secretStore);
  }
}

async function main() {
  if (process.argv.includes('--version') || process.argv.includes('-v')) {
    console.log(pkg.version);
    process.exit(0);
  }

  const servicePulse = () => process.stdout.write('@@IPC_OUT@@{"type":"agent_pulse"}\n');
  const pulseTimer = isServiceMode ? setInterval(servicePulse, 5000) : null;
  pulseTimer?.unref();
  if (isServiceMode) servicePulse();

  const instanceLock = acquireSingleInstanceLock({
    lockFile: path.join(DATA_DIR, 'agent.lock'),
  });

  if (!instanceLock.acquired) {
    // Another agent instance is already active; exit silently
    process.exit(0);
  }

  process.on('exit', () => {
    instanceLock.release();
  });

  if (!isServiceMode) {
    showTransparencyNotice();
  }

  if (isMockMode) {
    logger.info('*** RUNNING IN MOCK MODE (--mock) ***');
  }

  let config = loadConfig();
  const resolvedServer = resolveServerUrl({ config, baseDir: __dirname });
  config.server_url = resolvedServer.url;
  logger.info(`Configured monitoring server URL [${resolvedServer.url}] (source=${resolvedServer.source})`);
  const secretStore = new DpapiSecretStore({ baseDir: DATA_DIR });

  if (isReEnrollMode) {
    if (!isServiceMode) {
      logger.error('--re-enroll must run through the SYSTEM service (run: DeviceAgentService.exe --re-enroll). Refusing to write secrets under user DPAPI.');
      process.exit(1);
    }
    logger.info('Service --re-enroll requested: clearing stored enrollment credentials and state.');
    clearEnrollmentStateFiles({ baseDir: DATA_DIR, config });
    process.exit(0);
  }

  if (isServiceMode && config.requires_reenrollment === true) {
    clearEnrollmentStateFiles({ config, requireAdmin: true });
    logger.warn('Administrator re-enrollment is required. The setup server remains disabled.');
    process.exit(REENROLL_REQUIRED_EXIT);
  }

  const storedSecrets = secretStore.load();
  if (isServiceMode && storedSecrets.apiToken && !config.device_uid) {
    logger.error('Stored enrollment credentials have no matching Device UID. Administrator review is required.');
    process.exit(REENROLL_REQUIRED_EXIT);
  }
  if (storedSecrets.apiToken && !config.api_token) {
    config.api_token = storedSecrets.apiToken;
  }
  const offlineUnlockQueue = new OfflineUnlockQueue({ baseDir: DATA_DIR });
  const apiClient = new ApiClient(config);
  const executedFile = path.join(DATA_DIR, 'executed_commands.json');
  if (isServiceMode && DATA_DIR !== __dirname && config.command_journal_migrated !== true) {
    const legacyJournal = path.join(__dirname, 'executed_commands.json');
    if (config.enrolled && config.api_token && fs.existsSync(legacyJournal) && !fs.existsSync(executedFile)) {
      fs.copyFileSync(legacyJournal, executedFile, fs.constants.COPYFILE_EXCL);
    }
    config.command_journal_migrated = true;
    saveConfig(config);
  }

  // Run initial enrollment if unauthenticated
  await ensureEnrolled(config, apiClient, secretStore);

  // Runtime State
  let currentUsername = os.userInfo()?.username || process.env.USERNAME || 'demo.user';
  let currentLockedState = false;
  let serviceScreenRelay = null;

  // Initialize Modules
  let sessionCoordinator = null;
  let serviceActivityFlushTimer = null;
  let pendingServiceActivityFlush = null;
  const serviceNoopProc = () => ({ pid: 99999, killed: false, stdout: { on: () => {} }, stdin: { write: () => {}, destroyed: false }, on: () => {}, kill: () => {} });
  const lockManager = new LockManager({
    baseDir: DATA_DIR,
    overlayScript: path.join(__dirname, 'lock_overlay.ps1'),
    config,
    isMockMode,
    secretStore,
    offlineUnlockQueue,
    ...(isServiceMode
      ? {
          spawnFn: serviceNoopProc,
          killFn: () => {},
          isProcessAliveFn: () => true,
          enableIpcServer: false,
          cleanupOrphanOverlaysFn: () => 0,
        }
      : {}),
    checkReachableFn: () => apiClient.checkServerReachable(),
    onLockChange: (activityType) => {
      currentLockedState = activityType === 'lock';
      if (sessionCoordinator) {
        sessionCoordinator.setLocked(currentLockedState, {
          message: lockManager.lockMessage,
          challenge: lockManager.challenge || '000000',
        });
      }
      queue.push({
        client_event_id: uuidv4(),
        type: activityType,
        windows_username: currentUsername,
        started_at: formatDateTime(new Date()),
      });
    },
  });

  if (!lockManager.hasSecret()) {
    logger.warn('Offline unlock disabled: no DPAPI device_secret stored (re-enroll required).');
  }

  const pendingRemoteConsents = new Map();
  const resolvePendingRemoteConsent = (channel, sessionId, decision) => {
    const key = `${channel}:${sessionId}`;
    const entry = pendingRemoteConsents.get(key);
    if (!entry) return;
    clearTimeout(entry.timer);
    pendingRemoteConsents.delete(key);
    entry.resolve(decision);
  };

  const requestHelperRemoteConsent = ({ channel, sessionId, adminName, timeoutSeconds }) => {
    if (!sessionCoordinator || !sessionCoordinator.activeSessionId) {
      return Promise.resolve('deny');
    }
    const key = `${channel}:${sessionId}`;
    if (pendingRemoteConsents.has(key)) {
      resolvePendingRemoteConsent(channel, sessionId, 'deny');
    }
    const timeoutMs = (Math.max(5, Number(timeoutSeconds) || 120) + 10) * 1000;
    return new Promise((resolve) => {
      const timer = setTimeout(() => {
        pendingRemoteConsents.delete(key);
        resolve('timeout');
      }, timeoutMs);
      pendingRemoteConsents.set(key, { resolve, timer });
      sessionCoordinator.sendToService({
        type: 'remote_consent_request',
        session_id: sessionCoordinator.activeSessionId,
        remote_session_id: sessionId,
        channel,
        admin_name: adminName || 'Administrator',
        timeout_seconds: Math.max(5, Number(timeoutSeconds) || 120),
      });
    });
  };

  let configuredServerHost = '';
  try {
    configuredServerHost = new URL(config.server_url).hostname;
  } catch {}

  const rustdeskManager = new RustDeskManager({
    apiClient,
    baseDir: __dirname,
    serverHost: configuredServerHost,
    isMockMode,
    ...(isServiceMode ? {
      promptConsentFn: ({ adminName, sessionId, timeoutSeconds }) =>
        requestHelperRemoteConsent({ channel: 'remote_session', sessionId, adminName, timeoutSeconds }),
      showBannerFn: ({ adminName }) => {
        if (sessionCoordinator && sessionCoordinator.activeSessionId) {
          sessionCoordinator.sendToService({
            type: 'remote_banner_start',
            session_id: sessionCoordinator.activeSessionId,
            admin_name: adminName || 'Administrator',
          });
        }
      },
      hideBannerFn: () => {
        if (sessionCoordinator && sessionCoordinator.activeSessionId) {
          sessionCoordinator.sendToService({
            type: 'remote_banner_stop',
            session_id: sessionCoordinator.activeSessionId,
          });
        }
      },
    } : {}),
  });

  const commandExecutor = new CommandExecutor(apiClient, {
    executedFile,
    lockManager,
    rustdeskManager,
    isMockMode,
    onServerUrlUpdated: (newUrl) => {
      config.server_url = newUrl;
      saveConfig(config);
    },
  });

  // Restore saved lock state immediately before first heartbeat (even if offline)
  await lockManager.initFromSavedState();
  if (!lockManager.lastSuccessfulHeartbeatAt) {
    lockManager.recordHeartbeatSuccess();
  }
  lockManager.startWatchdog();

  const remoteSupport = new RemoteSupport(apiClient, isServiceMode ? {
    promptFn: async (request, signal) => {
      if (signal?.aborted) return null;
      const decision = await requestHelperRemoteConsent({
        channel: 'remote_support',
        sessionId: request.id,
        adminName: request.requested_by_name || 'Administrator',
        timeoutSeconds: Math.max(1, Math.min(180, Math.floor(request.seconds_remaining || 60))),
      });
      if (signal?.aborted) return null;
      return decision === 'allow' ? true : (decision === 'deny' ? false : null);
    },
    launchFn: (exePath) => {
      if (sessionCoordinator && sessionCoordinator.activeSessionId) {
        sessionCoordinator.sendToService({
          type: 'remote_launch_app',
          session_id: sessionCoordinator.activeSessionId,
          exe_path: exePath,
        });
      }
    },
  } : {});
  const policyManager = new PolicyManager({ apiClient });
  const websitePolicy = new WebsitePolicy(DATA_DIR);
  let websiteStatus = {};
  let websiteSyncDue = 0;
  let websiteSyncPending = false;
  let websiteRestrictionAssigned = false;

  async function syncWebsitePolicy(legacyPolicy) {
    if (websiteSyncPending || Date.now() < websiteSyncDue || process.platform !== 'win32') return;
    if (!apiClient.serverUrl.startsWith('https://')) return;
    const identity = [apiClient.serverUrl, apiClient.deviceUid, apiClient.apiToken];
    websiteSyncPending = true;
    websiteSyncDue = Date.now() + 60000;
    try {
      const reply = await apiClient.request('/website-policy/sync', {
        method: 'POST',
        redirect: 'error',
        body: JSON.stringify(websiteStatus),
      });
      if (identity[0] !== apiClient.serverUrl || identity[1] !== apiClient.deviceUid || identity[2] !== apiClient.apiToken) return;
      const snapshot = reply?.website_policy;
      if (snapshot) {
        const result = websitePolicy.apply(snapshot, legacyBlockedUrls(legacyPolicy).length > 0);
        if (result) {
          websiteStatus = result;
          websiteRestrictionAssigned = snapshot.mode === 'allowlist' || snapshot.mode === 'blocklist';
        }
      }
    } catch (error) {
      if (error?.status !== 404) logger.warn('Website policy synchronization will retry');
    } finally {
      websiteSyncPending = false;
    }
  }
  const screenManager = new ScreenManager({
    baseDir: __dirname,
    apiClient,
    lockManager,
    isMockMode,
  });
  const windowTracker = new WindowTracker(apiClient);
  const sessionMonitor = new SessionMonitor((sessionType, user) => {
    if (user) currentUsername = user;
    if (sessionType === 'lock') currentLockedState = true;
    if (sessionType === 'unlock') currentLockedState = false;
    if (sessionType === 'logout') currentUsername = null;
  });
  const appScanner = new AppScanner(apiClient);
  const foregroundBySession = new Map();

  // Send Initial Login Activity if not in queue
  queue.push({
    client_event_id: uuidv4(),
    type: 'login',
    windows_username: currentUsername,
    started_at: formatDateTime(new Date()),
  });

  // Start Tracker & Scanners
  if (isServiceMode) {
    serviceScreenRelay = new ServiceScreenRelay(apiClient, msg => sessionCoordinator.sendToService(msg));
    sessionCoordinator = new ServiceSessionCoordinator({
      handlers: {
        onSessionConnectedWhileLocked: (sid) => {
          sessionCoordinator.sendToService({
            type: 'lock',
            session_id: sid,
            message: lockManager.lockMessage,
            challenge: lockManager.challenge || '000000',
          });
        },
        onActivity: (msg) => {
          queue.push(msg.activity);
        },
        onForeground: (msg) => {
          foregroundBySession.set(msg.session_id, { activity: msg.activity, receivedAt: Date.now() });
        },
        onSessionEvent: (msg) => {
          if (msg.username) currentUsername = msg.username;
          if (msg.event_type === 'lock') currentLockedState = true;
          if (msg.event_type === 'unlock') currentLockedState = false;
          if (msg.event_type === 'logout') currentUsername = null;
          queue.push({
            client_event_id: uuidv4(),
            type: msg.event_type,
            windows_username: currentUsername,
            started_at: msg.timestamp || formatDateTime(new Date()),
            ...(msg.duration_seconds ? { duration_seconds: msg.duration_seconds } : {}),
          });
        },
        onScreenConsentResult: msg => serviceScreenRelay.consent(msg),
        onScreenFrame: msg => serviceScreenRelay.frame(msg),
        onScreenStop: msg => serviceScreenRelay.helperStopped(msg),
        onHelperLost: sid => serviceScreenRelay.helperLost(sid),
        onRemoteConsentResult: (msg) => {
          resolvePendingRemoteConsent(msg.channel || 'remote_session', msg.remote_session_id, msg.decision);
        },
        onOfflineUnlockAttempt: async (msg) => {
          const result = await lockManager.submitOfflineCode(msg.code);
          if (result && result.ok) {
            sessionCoordinator.setLocked(false);
          } else {
            sessionCoordinator.sendToService({
              type: 'lock_error',
              session_id: msg.session_id,
              message: result?.message || 'Invalid unlock code',
            });
          }
        },
      },
    });

    if (lockManager.adminLocked || lockManager.graceLocked) {
      sessionCoordinator.setLocked(true, {
        message: lockManager.lockMessage,
        challenge: lockManager.challenge || '000000',
      });
    }

    const stdinRl = readline.createInterface({ input: process.stdin });
    stdinRl.on('line', (line) => sessionCoordinator.handleRawLine(line));
    setInterval(() => sessionCoordinator.checkHeartbeats(), 2000);
    if (!isMockMode) appScanner.start();
    serviceActivityFlushTimer = setInterval(() => {
      if (pendingServiceActivityFlush) return;
      pendingServiceActivityFlush = flushActivityQueue(apiClient, queue)
        .catch(err => logger.warn('Windows service activity upload failed', err.message))
        .finally(() => { pendingServiceActivityFlush = null; });
    }, 10000);
  } else if (!isMockMode) {
    await windowTracker.init();
    windowTracker.start(() => currentUsername);
    sessionMonitor.start();
    appScanner.start();
  } else {
    // In mock mode, generate random mock active windows & idle events
    const mockApps = [
      { name: 'Google Chrome', proc: 'chrome.exe', title: 'Laravel Documentation - Google Chrome' },
      { name: 'Visual Studio Code', proc: 'Code.exe', title: 'agent.js - Device Monitoring' },
      { name: 'Slack', proc: 'slack.exe', title: 'Slack | #general | Acme Corp' },
    ];
    setInterval(() => {
      const randomApp = mockApps[Math.floor(Math.random() * mockApps.length)];
      const startTime = new Date(Date.now() - 30000);
      const endTime = new Date();
      queue.push({
        client_event_id: uuidv4(),
        type: 'app_focus',
        windows_username: currentUsername,
        app_name: randomApp.name,
        process_name: randomApp.proc,
        window_title: randomApp.title,
        started_at: formatDateTime(startTime),
        ended_at: formatDateTime(endTime),
        duration_seconds: 30,
      });
    }, 15000);

    // Initial mock app sync
    setTimeout(async () => {
      try {
        await apiClient.syncApplications([
          { name: 'Google Chrome', version: '124.0.6367.60', publisher: 'Google LLC', size: '320 MB' },
          { name: 'Visual Studio Code', version: '1.89.0', publisher: 'Microsoft Corporation', size: '450 MB' },
          { name: 'Slack', version: '4.38.125', publisher: 'Slack Technologies', size: '180 MB' },
        ]);
        logger.info('[Mock] Synchronized 3 sample applications');
      } catch (e) {
        logger.error('[Mock] Failed to sync mock apps', e.message);
      }
    }, 2000);
  }

  // Heartbeat transport has its own clock and cancellation lifecycle.
  let shuttingDown = false;
  let reauthInProgress = false;

  async function handleUnauthorizedReset(sourceEndpoint = 'api') {
    if (shuttingDown || reauthInProgress) return;
    reauthInProgress = true;
    logger.warn(`Received HTTP 401 from ${sourceEndpoint}; clearing local enrollment credentials.`);
    apiClient.setCredentials(null, null);
    clearEnrollmentStateFiles({ config, requireAdmin: isServiceMode });

    try {
      heartbeat.stop();
      serviceScreenRelay?.close();
      if (!isMockMode) {
        windowTracker.stop();
        sessionMonitor.stop();
        appScanner.stop();
      }
      await screenManager.shutdown();
      rustdeskManager.endActiveSession();

      lockManager.stopWatchdog();
      lockManager.closeIpcServer();
      lockManager.adminLocked = false;
      lockManager.graceLocked = false;
      lockManager.stopOverlay();
      lockManager.writeSignalFile();

      if (isServiceMode) {
        logger.warn('Administrator re-enrollment is required. The setup server remains disabled.');
        process.exit(REENROLL_REQUIRED_EXIT);
      }

      await ensureEnrolled(config, apiClient, secretStore);
      lockManager.reloadSecretStore();
      lockManager.startWatchdog();

      if (!isMockMode) {
        await windowTracker.init();
        windowTracker.start(() => currentUsername);
        sessionMonitor.start();
        appScanner.start();
      }
      heartbeat.start();
    } finally {
      reauthInProgress = false;
    }
  }

  apiClient.setOnUnauthorized((endpoint) => handleUnauthorizedReset(endpoint));

  let telemetrySample = {};
  let telemetryPending = false;
  let capabilities = { tamper_protection: 'limited', extension_policy_enforced: false, remote_control: isMockMode };
  let capabilityRefreshAt = 0;
  let queueFlush = null;
  let controlPending = false;
  let latestControl = null;
  const pendingCommands = new Map();

  function refreshTelemetry() {
    if (isMockMode || telemetryPending) return;
    telemetryPending = true;
    getHeartbeatTelemetry().then(sample => { telemetrySample = sample; })
      .catch(() => logger.warn('Windows telemetry refresh failed'))
      .finally(() => { telemetryPending = false; });

    if (process.platform !== 'win32' || Date.now() < capabilityRefreshAt) return;
    capabilityRefreshAt = Date.now() + 60000;
    const options = { timeout: 3000, windowsHide: true };
    Promise.allSettled([
      execFileAsync('sc.exe', ['query', 'DeviceMonitoringAgent'], options),
      execFileAsync('reg.exe', ['query', 'HKLM\\SOFTWARE\\Policies\\Google\\Chrome\\ExtensionInstallForcelist'], options),
      rustdeskManager.isInstalled() ? execFileAsync('sc.exe', ['query', 'RustDesk'], options) : null,
    ]).then(([service, registry, rustdesk]) => {
      capabilities = {
        tamper_protection: service.status === 'fulfilled' && /RUNNING/i.test(service.value.stdout) ? 'full' : 'limited',
        extension_policy_enforced: registry.status === 'fulfilled',
        remote_control: /RUNNING/i.test(rustdesk.value?.stdout || ''),
      };
    });
  }

  const heartbeat = new HeartbeatLoop(async signal => {
    const overlayRunning = lockManager.isOverlayRunning();
    const locked = Boolean(currentLockedState || overlayRunning);
    refreshTelemetry();
    const telemetry = {
      ...telemetrySample,
      locked_state: locked,
      current_username: currentUsername,
      capabilities: {
        ...capabilities,
        device_owner: false,
        screen_view: true,
        screen_view_requires_consent: true,
      },
    };
    const now = Date.now();
    for (const [id, sample] of foregroundBySession) {
      if (now - sample.receivedAt > 12000) foregroundBySession.delete(id);
    }
    if (!isMockMode || sessionCoordinator) {
      const foreground = sessionCoordinator
        ? foregroundBySession.get(sessionCoordinator.activeSessionId)?.activity
        : windowTracker.foregroundObservation(now);
      telemetry.windows_foreground = locked ? null : (foreground ?? null);
    }

    const res = await apiClient.heartbeat(telemetry, signal);
    if (signal.aborted) return;
    if (res?.status !== 'acknowledged' && !res?.heartbeat_interval) throw new Error('Invalid heartbeat response');
    heartbeat.setIntervalSeconds(res.heartbeat_interval);

    const screenSession = res.admin_locked || locked ? null : res.screen_session || null;
    if (serviceScreenRelay) {
      const helper = serviceScreenRelay.current?.helperId || sessionCoordinator.activeSessionId;
      serviceScreenRelay.update(screenSession, sessionCoordinator.isSessionLive(helper) ? helper : null);
    } else {
      screenManager.handleHeartbeat(screenSession).catch(() => logger.warn('Screen manager update failed'));
    }
    if (res.screen_session) {
      logger.debug('Screen session heartbeat state', {
        server_session_id: res.screen_session.id,
        server_status: res.screen_session.status,
        ...(serviceScreenRelay?.diagnostics() || { active_session_id: screenManager.activeSessionId }),
      });
    }

    lockManager.setServerReachable(true);
    lockManager.recordHeartbeatSuccess();
    for (const command of res.pending_commands || []) pendingCommands.set(command.id, command);
    latestControl = res;
    void applyLatestControl();
  }, {
    onFailure(err) {
      if (err?.status === 401) return;
      lockManager.setServerReachable(false);
      lockManager.evaluateGraceTimeout().catch(() => logger.error('Offline grace evaluation failed'));
    },
  });

  async function applyLatestControl() {
    if (controlPending || !latestControl || shuttingDown || reauthInProgress) return;
    controlPending = true;
    const res = latestControl;
    latestControl = null;
    try {
      await lockManager.clearGraceLock();
      if (res.offline_grace_lock_enabled !== undefined) {
        lockManager.setOfflineGraceLockEnabled(Boolean(res.offline_grace_lock_enabled));
      }
      if (res.offline_grace_seconds) lockManager.setOfflineGraceSeconds(res.offline_grace_seconds);

      // Keep lock reconciliation behind the offline-unlock journal. If a flush
      // succeeds, reconcile from a later heartbeat with fresh server lock state.
      const readyForAdminReconcile = !queueFlush && offlineUnlockQueue.isEmpty();
      if (!readyForAdminReconcile && !queueFlush) {
        queueFlush = offlineUnlockQueue.flush(apiClient, lockManager)
          .catch(() => logger.warn('Offline unlock queue flush failed'))
          .finally(() => { queueFlush = null; });
      }
      if (readyForAdminReconcile) {
        if (typeof res.admin_locked === 'boolean') {
          await lockManager.reconcile(res.admin_locked, res.lock_message);
        }
        if (pendingCommands.size) {
          const commands = [...pendingCommands.values()];
          pendingCommands.clear();
          await commandExecutor.processCommands(commands, res.lock_message, () => { currentLockedState = true; });
        }
      }
      if (rustdeskManager.activeSessionId && (res.admin_locked || res.active_remote_session_id !== rustdeskManager.activeSessionId)) {
        rustdeskManager.endActiveSession();
      }

      if (!isMockMode) {
        remoteSupport.update(res.admin_locked || !readyForAdminReconcile ? null : res.remote_support)
          .catch(err => logger.warn(`Remote support request failed (HTTP ${err.status || 'unavailable'})`));
      }

      if (!isMockMode) {
        // Resolve browser policy ownership before the legacy policy can write the same registry lists.
        const policyIdentity = [apiClient.serverUrl, apiClient.deviceUid, apiClient.apiToken];
        if (!websiteSyncPending) {
          syncWebsitePolicy(res.policy).then(() => {
            if (!res.policy || policyIdentity[0] !== apiClient.serverUrl ||
                policyIdentity[1] !== apiClient.deviceUid || policyIdentity[2] !== apiClient.apiToken) return;
            const websiteOwnsLists = websitePolicy.hasOwnedValues() ||
              (websiteRestrictionAssigned && legacyBlockedUrls(res.policy).length === 0);
            return policyManager.applyPolicy(res.policy, websiteOwnsLists);
          }).catch((err) => logger.warn(`Policy apply error: ${err?.message || err}`));
        }
      }

    } catch {
      logger.warn('Heartbeat control processing failed');
    } finally {
      controlPending = false;
      if (latestControl) void applyLatestControl();
    }
  }

  heartbeat.start();

  // Periodic queue flush for mock mode
  if (isMockMode && !isServiceMode) {
    setInterval(async () => {
      if (queue.size() > 0) {
        await flushActivityQueue(apiClient, queue, { logPrefix: '[Mock]' });
      }
    }, 15000);
  }

  // Graceful Exit Handler
  async function handleExit(signal) {
    shuttingDown = true;
    logger.info(`Received ${signal}. Shutting down agent gracefully...`);
    heartbeat.stop();
    if (pulseTimer) clearInterval(pulseTimer);
    serviceScreenRelay?.close('agent_stopped');
    if (serviceActivityFlushTimer) clearInterval(serviceActivityFlushTimer);
    await screenManager.shutdown();
    lockManager.shutdown();
    windowTracker.stop();
    sessionMonitor.stop();
    appScanner.stop();

    // Close session with logout event
    queue.push({
      client_event_id: uuidv4(),
      type: 'logout',
      windows_username: currentUsername,
      started_at: formatDateTime(new Date()),
    });

    // Let the periodic upload finish before draining the same queue on exit.
    if (pendingServiceActivityFlush) await pendingServiceActivityFlush;
    if (queue.size() > 0) {
      logger.info(`Flushing final ${queue.size()} activities to server...`);
      await flushActivityQueue(apiClient, queue, { logPrefix: '[ExitFlush]' });
    }

    logger.info('Agent stopped.');
    instanceLock.release();
    process.exit(0);
  }

  process.on('SIGINT', () => handleExit('SIGINT'));
  process.on('SIGTERM', () => handleExit('SIGTERM'));
}

if (require.main === module) {
  main().catch((err) => {
    logger.error('Fatal agent error', err);
    process.exit(1);
  });
}

module.exports = {
  clearEnrollmentStateFiles,
};
