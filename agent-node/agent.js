const fs = require('fs');
const path = require('path');
const readline = require('readline');
const os = require('os');
const { v4: uuidv4 } = require('uuid');
const { spawn } = require('child_process');

const logger = require('./logger');
const queue = require('./queue');
const ApiClient = require('./api');
const { getEnrollmentData, getHeartbeatTelemetry } = require('./sysinfo');
const CommandExecutor = require('./commands');
const WindowTracker = require('./window_tracker');
const SessionMonitor = require('./session_monitor');
const AppScanner = require('./app_scanner');
const { formatDateTime } = require('./date_helper');

const CONFIG_FILE = path.join(__dirname, 'config.json');
const isMockMode = process.argv.includes('--mock');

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

function saveConfig(config) {
  try {
    fs.writeFileSync(CONFIG_FILE, JSON.stringify(config, null, 2), 'utf8');
  } catch (err) {
    logger.error('Failed to save config.json', err.message);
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
   - Remote Lock command execution

 \x1b[31m✖ WHAT IS NEVER COLLECTED (STRICT PRIVACY POLICY):\x1b[0m
   - NO keystrokes or password logging
   - NO screenshots or screen recording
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

async function main() {
  showTransparencyNotice();

  if (isMockMode) {
    logger.info('*** RUNNING IN MOCK MODE (--mock) ***');
  }

  let config = loadConfig();

  // If server_url or api_token missing, prompt user
  if (!config.server_url) {
    config.server_url = await askQuestion('Enter Device Monitoring Server URL (e.g. http://127.0.0.1:8000): ');
    if (!config.server_url) config.server_url = 'http://127.0.0.1:8000';
    saveConfig(config);
  }

  const apiClient = new ApiClient(config);

  if (!config.api_token) {
    console.log('\n--- Device Enrollment Required ---');
    const token = await askQuestion('Enter Enrollment Token (e.g. ENROLL-XXXX-XXXX-XXXX): ');

    if (!token) {
      logger.error('Enrollment token required. Exiting.');
      process.exit(1);
    }

    try {
      logger.info('Gathering system information for enrollment handshake...');
      const enrollmentPayload = isMockMode
        ? {
            enrollment_token: token,
            hardware_uuid: 'mock-guid-' + Math.random().toString(36).substring(2, 9),
            platform: 'windows',
            os_name: 'Microsoft Windows 11 Pro (Mock)',
            os_version: '10.0.22631',
            device_name: 'DEMO-LAPTOP-MOCK',
            serial_number: 'MOCK-SR-9988',
          }
        : await getEnrollmentData(token);

      logger.info('Sending enrollment request to server...');
      const enrollResult = await apiClient.enroll(enrollmentPayload);

      config.api_token = enrollResult.device_token;
      config.device_uid = enrollResult.device_uid;
      saveConfig(config);

      apiClient.setCredentials(config.api_token, config.device_uid);
      logger.info(`Device successfully enrolled! Assigned UID: [${config.device_uid}]`);
    } catch (err) {
      logger.error(`Enrollment failed: ${err.message}`, err.data || null);
      process.exit(1);
    }
  } else {
    logger.info(`Using existing device credentials. UID: [${config.device_uid || 'Unknown'}]`);
  }

  // Runtime State
  let currentUsername = os.userInfo()?.username || process.env.USERNAME || 'demo.user';
  let currentLockedState = false;
  let heartbeatIntervalSeconds = 10;
  let heartbeatTimer = null;

  // Initialize Modules
  const commandExecutor = new CommandExecutor(apiClient);
  const windowTracker = new WindowTracker(apiClient);
  const sessionMonitor = new SessionMonitor((sessionType, user) => {
    if (user) currentUsername = user;
    if (sessionType === 'lock') currentLockedState = true;
    if (sessionType === 'unlock') currentLockedState = false;
    if (sessionType === 'logout') currentUsername = null;
  });
  const appScanner = new AppScanner(apiClient);

  // Send Initial Login Activity if not in queue
  queue.push({
    client_event_id: uuidv4(),
    type: 'login',
    windows_username: currentUsername,
    started_at: formatDateTime(new Date()),
  });

  // Start Tracker & Scanners
  if (!isMockMode) {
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

  // Periodic Heartbeat Routine
  async function sendHeartbeat() {
    try {
      const telemetry = isMockMode
        ? {
            model: 'Acme Virtual Laptop 15',
            battery_level: 92,
            battery_status: 'Discharging',
            ram_total: '16.0 GB',
            ram_used: '7.8 GB',
            storage_total: '512.0 GB',
            storage_used: '210.5 GB',
            os_name: 'Microsoft Windows 11 Pro',
            os_version: '10.0.22631',
            locked_state: currentLockedState,
            current_username: currentUsername,
          }
        : await getHeartbeatTelemetry(currentLockedState, currentUsername);

      const res = await apiClient.heartbeat(telemetry);

      // Adjust heartbeat interval if specified by server
      if (res.heartbeat_interval && res.heartbeat_interval !== heartbeatIntervalSeconds) {
        logger.info(`Heartbeat interval updated by server to ${res.heartbeat_interval}s`);
        heartbeatIntervalSeconds = res.heartbeat_interval;
      }

      // Check and execute pending commands
      if (res.pending_commands && res.pending_commands.length > 0) {
        await commandExecutor.processCommands(res.pending_commands, () => {
          currentLockedState = true;
        });
      }
    } catch (err) {
      logger.warn(`Heartbeat warning (${err.message}). Will retry next cycle.`);
    } finally {
      heartbeatTimer = setTimeout(sendHeartbeat, heartbeatIntervalSeconds * 1000);
    }
  }

  // Start initial heartbeat
  sendHeartbeat();

  // Periodic queue flush for mock mode
  if (isMockMode) {
    setInterval(async () => {
      if (queue.size() > 0) {
        const batch = queue.peek(200);
        try {
          const res = await apiClient.activities(batch);
          logger.info(`[Mock] Activities uploaded: accepted=${res.accepted}, duplicates=${res.duplicates}`);
          queue.remove(batch.length);
        } catch (e) {
          logger.warn('[Mock] Activity upload failed:', e.message);
        }
      }
    }, 15000);
  }

  // Graceful Exit Handler
  async function handleExit(signal) {
    logger.info(`Received ${signal}. Shutting down agent gracefully...`);
    if (heartbeatTimer) clearTimeout(heartbeatTimer);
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

    // Flush any remaining items in queue
    if (queue.size() > 0) {
      try {
        const batch = queue.peek(200);
        logger.info(`Flushing final ${batch.length} activities to server...`);
        await apiClient.activities(batch);
        queue.remove(batch.length);
      } catch (err) {
        logger.warn('Failed to flush activities on exit', err.message);
      }
    }

    logger.info('Agent stopped.');
    process.exit(0);
  }

  process.on('SIGINT', () => handleExit('SIGINT'));
  process.on('SIGTERM', () => handleExit('SIGTERM'));
}

main().catch((err) => {
  logger.error('Fatal agent error', err);
  process.exit(1);
});
