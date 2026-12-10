const path = require('path');
const { formatDateTime } = require('./date_helper');

/**
 * Exact limits copied from app/Http/Requests/Api/StoreDeviceActivitiesRequest.php
 */
const FIELD_LIMITS = {
  client_event_id: 255,
  windows_username: 255,
  app_name: 255,
  process_name: 255,
  window_title: 500,
};

const VALID_TYPES = [
  'login',
  'logout',
  'lock',
  'unlock',
  'app_focus',
  'idle_start',
  'idle_end',
];

/**
 * Windows system/lock/shell processes excluded from app_focus tracking.
 */
const OVERLAY_WINDOW_TITLE = 'DeviceMonitoringLockOverlay';
const SCREEN_CONSENT_WINDOW_TITLE = 'DeviceMonitoringScreenConsent';
const SCREEN_INDICATOR_WINDOW_TITLE = 'DeviceMonitoringScreenIndicator';

const IGNORED_AGENT_WINDOW_TITLES = [
  OVERLAY_WINDOW_TITLE,
  SCREEN_CONSENT_WINDOW_TITLE,
  SCREEN_INDICATOR_WINDOW_TITLE,
];

const IGNORED_SYSTEM_PROCESSES = [
  'LockApp.exe',
  'LogonUI.exe',
  'SearchHost.exe',
  'ShellExperienceHost.exe',
  'StartMenuExperienceHost.exe',
  'TextInputHost.exe',
];

const IGNORED_SYSTEM_PROCESSES_SET = new Set(
  IGNORED_SYSTEM_PROCESSES.map((name) => name.toLowerCase())
);

/**
 * Normalize a process name to a bare executable name with a single ".exe" suffix.
 */
function normalizeProcessName(raw) {
  if (!raw || typeof raw !== 'string') return null;
  const base = path.win32.basename(raw.trim());
  if (!base) return null;
  const stripped = base.replace(/(\.exe)+$/i, '');
  return stripped ? `${stripped}.exe` : null;
}

/**
 * Extract bare executable name (e.g. chrome.exe, notepad.exe) from active-win owner.
 */
function extractProcessName(owner) {
  if (!owner || typeof owner !== 'object') return null;
  if (owner.path) {
    const fromPath = normalizeProcessName(owner.path);
    if (fromPath) return fromPath;
  }
  if (owner.processName) {
    return normalizeProcessName(owner.processName);
  }
  if (owner.name) {
    return normalizeProcessName(owner.name);
  }
  return null;
}

/**
 * Check if a process name belongs to the ignored Windows system process list.
 */
function isIgnoredSystemProcess(processName) {
  const normalized = normalizeProcessName(processName);
  if (!normalized) return false;
  return IGNORED_SYSTEM_PROCESSES_SET.has(normalized.toLowerCase());
}

/**
 * Check if an active window belongs to an internal agent overlay/consent/indicator form.
 */
function isIgnoredOverlayWindow(processName, windowTitle) {
  if (!windowTitle || typeof windowTitle !== 'string') return false;
  const titleLower = windowTitle.trim().toLowerCase();
  const matchesAgentTitle = IGNORED_AGENT_WINDOW_TITLES.some((t) => titleLower.includes(t.toLowerCase()));
  if (!matchesAgentTitle) {
    return false;
  }

  if (!processName) return true;
  const normalized = normalizeProcessName(processName);
  return normalized === 'powershell.exe' || normalized === 'pwsh.exe';
}

/**
 * Regex matching accepted Laravel date_format formats in StoreDeviceActivitiesRequest:
 * Y-m-d\TH:i:sP, Y-m-d\TH:i:s.uP, Y-m-d\TH:i:s\Z, Y-m-d H:i:s
 */
const DATE_FORMAT_REGEX = /^\d{4}-\d{2}-\d{2}(T\d{2}:\d{2}:\d{2}(\.\d+)?([+-]\d{2}:\d{2}|Z)| \d{2}:\d{2}:\d{2})$/;

/**
 * Truncate a string to maxLength Unicode code points, appending "..." if truncated.
 */
function truncateString(value, maxLength) {
  if (value === null || value === undefined) return value;
  const str = String(value);
  const chars = Array.from(str);
  if (chars.length <= maxLength) return str;
  if (maxLength <= 3) return chars.slice(0, maxLength).join('');
  return chars.slice(0, maxLength - 3).join('') + '...';
}

/**
 * Normalize an activity record (timestamps + string field truncation).
 * Preserves client_event_id unchanged.
 */
function normalizeActivity(item) {
  if (!item || typeof item !== 'object') return item;

  const normalized = { ...item };

  if (normalized.started_at) {
    const formatted = formatDateTime(normalized.started_at);
    if (formatted) normalized.started_at = formatted;
  }
  if (normalized.ended_at) {
    const formatted = formatDateTime(normalized.ended_at);
    if (formatted) normalized.ended_at = formatted;
  }

  if (normalized.windows_username !== undefined && normalized.windows_username !== null) {
    normalized.windows_username = truncateString(normalized.windows_username, FIELD_LIMITS.windows_username);
  }
  if (normalized.app_name !== undefined && normalized.app_name !== null) {
    normalized.app_name = truncateString(normalized.app_name, FIELD_LIMITS.app_name);
  }
  if (normalized.process_name !== undefined && normalized.process_name !== null) {
    normalized.process_name = truncateString(normalized.process_name, FIELD_LIMITS.process_name);
  }
  if (normalized.window_title !== undefined && normalized.window_title !== null) {
    normalized.window_title = truncateString(normalized.window_title, FIELD_LIMITS.window_title);
  }

  return normalized;
}

/**
 * Validate a single activity against StoreDeviceActivitiesRequest rules.
 * Returns { valid: boolean, reasons: string[] }.
 */
function validateActivity(item) {
  const reasons = [];

  if (!item || typeof item !== 'object') {
    return { valid: false, reasons: ['Activity item must be an object.'] };
  }

  if (typeof item.client_event_id !== 'string' || item.client_event_id.trim() === '') {
    reasons.push('client_event_id is required and must be a non-empty string.');
  } else if (Array.from(item.client_event_id).length > FIELD_LIMITS.client_event_id) {
    reasons.push(`client_event_id must not exceed ${FIELD_LIMITS.client_event_id} characters.`);
  }

  if (typeof item.type !== 'string' || !VALID_TYPES.includes(item.type)) {
    reasons.push(`type must be one of: ${VALID_TYPES.join(', ')}.`);
  }

  for (const field of ['windows_username', 'app_name', 'process_name', 'window_title']) {
    const val = item[field];
    if (val !== null && val !== undefined) {
      if (typeof val !== 'string') {
        reasons.push(`${field} must be a string.`);
      } else if (Array.from(val).length > FIELD_LIMITS[field]) {
        reasons.push(`${field} must not exceed ${FIELD_LIMITS[field]} characters.`);
      }
    }
  }

  let startMs = NaN;
  if (typeof item.started_at !== 'string' || !DATE_FORMAT_REGEX.test(item.started_at)) {
    reasons.push('started_at must match valid ISO8601 format.');
  } else {
    startMs = Date.parse(item.started_at);
    if (isNaN(startMs)) {
      reasons.push('started_at is not a valid date.');
    }
  }

  if (item.ended_at !== null && item.ended_at !== undefined) {
    if (typeof item.ended_at !== 'string' || !DATE_FORMAT_REGEX.test(item.ended_at)) {
      reasons.push('ended_at must match valid ISO8601 format.');
    } else {
      const endMs = Date.parse(item.ended_at);
      if (isNaN(endMs)) {
        reasons.push('ended_at is not a valid date.');
      } else if (!isNaN(startMs) && endMs < startMs) {
        reasons.push('ended_at must be greater than or equal to started_at.');
      }
    }
  }

  if (item.duration_seconds !== null && item.duration_seconds !== undefined) {
    if (!Number.isInteger(item.duration_seconds) || item.duration_seconds < 0) {
      reasons.push('duration_seconds must be a non-negative integer.');
    }
  }

  return {
    valid: reasons.length === 0,
    reasons,
  };
}

module.exports = {
  FIELD_LIMITS,
  VALID_TYPES,
  OVERLAY_WINDOW_TITLE,
  SCREEN_CONSENT_WINDOW_TITLE,
  SCREEN_INDICATOR_WINDOW_TITLE,
  IGNORED_SYSTEM_PROCESSES,
  truncateString,
  normalizeProcessName,
  extractProcessName,
  isIgnoredSystemProcess,
  isIgnoredOverlayWindow,
  normalizeActivity,
  validateActivity,
};
