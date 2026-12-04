const { execSync } = require('child_process');
const os = require('os');
const si = require('systeminformation');
const logger = require('./logger');

/**
 * Get machine hardware GUID from Windows Registry.
 */
function getWindowsMachineGuid() {
  try {
    const stdout = execSync('reg query "HKLM\\SOFTWARE\\Microsoft\\Cryptography" /v MachineGuid', {
      encoding: 'utf8',
      stdio: ['ignore', 'pipe', 'ignore'],
    });
    const match = stdout.match(/MachineGuid\s+REG_SZ\s+([a-fA-F0-9-]+)/);
    if (match && match[1]) {
      return match[1].trim();
    }
  } catch (err) {
    logger.warn('Failed to read MachineGuid from registry', err.message);
  }

  // Fallback to network MAC or hostname-based UUID
  return 'win-' + os.hostname().toLowerCase();
}

/**
 * Gather hardware and operating system telemetry for enrollment.
 */
async function getEnrollmentData(enrollmentToken) {
  const [osInfo, sysInfo] = await Promise.all([
    si.osInfo().catch(() => ({})),
    si.system().catch(() => ({})),
  ]);

  return {
    enrollment_token: enrollmentToken.trim(),
    hardware_uuid: getWindowsMachineGuid(),
    platform: 'windows',
    os_name: osInfo.distro || 'Microsoft Windows',
    os_version: osInfo.release || os.release() || '10.0',
    device_name: os.hostname(),
    serial_number: (sysInfo.serial && sysInfo.serial !== 'To be filled by O.E.M.') ? sysInfo.serial : null,
  };
}

/**
 * Gather live telemetry for periodic heartbeat.
 */
async function getHeartbeatTelemetry(lockedState = false, currentUsername = null, overlayRunning = false) {
  const [osInfo, sysInfo, mem, bat, fsSizes] = await Promise.all([
    si.osInfo().catch(() => ({})),
    si.system().catch(() => ({})),
    si.mem().catch(() => ({})),
    si.battery().catch(() => ({ hasBattery: false })),
    si.fsSize().catch(() => []),
  ]);

  // Model
  const model = sysInfo.model && sysInfo.model !== 'System Product Name' ? sysInfo.model : 'PC';

  // Battery
  let batteryLevel = null;
  let batteryStatus = 'No Battery';
  if (bat && bat.hasBattery) {
    batteryLevel = typeof bat.percent === 'number' ? Math.round(bat.percent) : null;
    if (bat.isCharging) {
      batteryStatus = 'Charging';
    } else if (bat.acConnected) {
      batteryStatus = 'AC Power';
    } else {
      batteryStatus = 'Discharging';
    }
  }

  // RAM formatting (e.g. "16 GB" and "8.2 GB")
  let ramTotal = null;
  let ramUsed = null;
  if (mem && mem.total) {
    ramTotal = (mem.total / (1024 * 1024 * 1024)).toFixed(1) + ' GB';
    ramUsed = (mem.active / (1024 * 1024 * 1024)).toFixed(1) + ' GB';
  }

  // Storage C: drive formatting
  let storageTotal = null;
  let storageUsed = null;
  const cDrive = Array.isArray(fsSizes) ? fsSizes.find(d => (d.mount || '').toLowerCase().startsWith('c')) : null;
  if (cDrive && cDrive.size) {
    storageTotal = (cDrive.size / (1024 * 1024 * 1024)).toFixed(1) + ' GB';
    storageUsed = (cDrive.used / (1024 * 1024 * 1024)).toFixed(1) + ' GB';
  }

  return {
    model,
    battery_level: batteryLevel,
    battery_status: batteryStatus,
    ram_total: ramTotal,
    ram_used: ramUsed,
    storage_total: storageTotal,
    storage_used: storageUsed,
    os_name: osInfo.distro || 'Microsoft Windows',
    os_version: osInfo.release || os.release() || '10.0',
    locked_state: Boolean(lockedState || overlayRunning),
    current_username: currentUsername || os.userInfo()?.username || process.env.USERNAME || null,
  };
}

module.exports = {
  getWindowsMachineGuid,
  getEnrollmentData,
  getHeartbeatTelemetry,
};
