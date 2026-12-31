const logger = require('./logger');

const IPC_OUT_PREFIX = '@@IPC_OUT@@';
const MAX_CONTROL_BYTES = 64 * 1024;
const MAX_FRAME_BYTES = 2 * 1024 * 1024;

const ALLOWED_HELPER_TYPES = new Set([
  'helper_heartbeat',
  'helper_exited',
  'activity',
  'foreground',
  'session_event',
  'screen_consent_result',
  'screen_frame',
  'screen_stop',
  'remote_consent_result',
  'offline_unlock_attempt',
]);

const ALLOWED_ACTIVITY_TYPES = new Set(['app_focus', 'login', 'logout', 'lock', 'unlock', 'idle']);
const ALLOWED_CONSENT_DECISIONS = new Set(['allow', 'deny', 'timeout']);
const ALLOWED_CONSENT_MODES = new Set(['interactive', 'standing', 'admin_bypass']);

function isPositiveInt(v) {
  return Number.isInteger(v) && v > 0;
}

function validateHelperMessage(rawLine) {
  if (typeof rawLine !== 'string') {
    return { ok: false, error: 'Message must be a string' };
  }
  const byteLen = Buffer.byteLength(rawLine, 'utf8');
  if (byteLen === 0 || byteLen > MAX_FRAME_BYTES) {
    return { ok: false, error: `Message byte length out of bounds (${byteLen})` };
  }

  let msg;
  try {
    msg = JSON.parse(rawLine);
  } catch {
    return { ok: false, error: 'Invalid JSON' };
  }

  if (!msg || typeof msg !== 'object' || Array.isArray(msg)) {
    return { ok: false, error: 'Message must be a JSON object' };
  }
  if (!ALLOWED_HELPER_TYPES.has(msg.type)) {
    return { ok: false, error: `Unsupported message type: ${String(msg.type)}` };
  }
  if (msg.type !== 'screen_frame' && byteLen > MAX_CONTROL_BYTES) {
    return { ok: false, error: `Control message exceeds ${MAX_CONTROL_BYTES} bytes` };
  }
  if (!isPositiveInt(msg.session_id)) {
    return { ok: false, error: 'Invalid session_id' };
  }

  switch (msg.type) {
    case 'helper_heartbeat':
    case 'helper_exited':
      return { ok: true, message: msg };

    case 'activity': {
      const act = msg.activity;
      if (!act || typeof act !== 'object' || Array.isArray(act)) {
        return { ok: false, error: 'Missing activity object' };
      }
      if (typeof act.client_event_id !== 'string' || act.client_event_id.length < 8 || act.client_event_id.length > 100) {
        return { ok: false, error: 'Invalid activity.client_event_id' };
      }
      if (!ALLOWED_ACTIVITY_TYPES.has(act.type)) {
        return { ok: false, error: `Invalid activity.type: ${String(act.type)}` };
      }
      return { ok: true, message: msg };
    }

    case 'foreground': {
      const activity = msg.activity;
      if (activity !== null && (!activity || typeof activity !== 'object' || Array.isArray(activity)
        || typeof activity.app_name !== 'string' || !activity.app_name || activity.app_name.length > 255
        || typeof activity.window_title !== 'string' || activity.window_title.length > 500
        || typeof activity.started_at !== 'string' || !Number.isFinite(Date.parse(activity.started_at)))) {
        return { ok: false, error: 'Invalid foreground observation' };
      }
      return { ok: true, message: msg };
    }

    case 'session_event': {
      if (!ALLOWED_ACTIVITY_TYPES.has(msg.event_type)) {
        return { ok: false, error: `Invalid event_type: ${String(msg.event_type)}` };
      }
      if (msg.username !== undefined && msg.username !== null && typeof msg.username !== 'string') {
        return { ok: false, error: 'Invalid username' };
      }
      return { ok: true, message: msg };
    }

    case 'screen_consent_result': {
      if (!isPositiveInt(msg.screen_session_id)) {
        return { ok: false, error: 'Invalid screen_session_id' };
      }
      if (!ALLOWED_CONSENT_DECISIONS.has(msg.decision)) {
        return { ok: false, error: `Invalid decision: ${String(msg.decision)}` };
      }
      if (msg.consent_mode !== undefined && !ALLOWED_CONSENT_MODES.has(msg.consent_mode)) {
        return { ok: false, error: 'Invalid consent_mode' };
      }
      return { ok: true, message: msg };
    }

    case 'screen_frame': {
      if (!isPositiveInt(msg.screen_session_id)) {
        return { ok: false, error: 'Invalid screen_session_id' };
      }
      if (msg.frame_id !== undefined && !isPositiveInt(msg.frame_id)) {
        return { ok: false, error: 'Invalid frame_id' };
      }
      if (typeof msg.frame_base64 !== 'string' || msg.frame_base64.length === 0 || msg.frame_base64.length > 2000000) {
        return { ok: false, error: 'Invalid frame_base64' };
      }
      return { ok: true, message: msg };
    }

    case 'screen_stop': {
      if (!isPositiveInt(msg.screen_session_id)) {
        return { ok: false, error: 'Invalid screen_session_id' };
      }
      return { ok: true, message: msg };
    }

    case 'remote_consent_result': {
      if (!isPositiveInt(msg.remote_session_id)) {
        return { ok: false, error: 'Invalid remote_session_id' };
      }
      if (!ALLOWED_CONSENT_DECISIONS.has(msg.decision)) {
        return { ok: false, error: `Invalid decision: ${String(msg.decision)}` };
      }
      if (msg.channel !== undefined && msg.channel !== 'remote_session' && msg.channel !== 'remote_support') {
        return { ok: false, error: `Invalid channel: ${String(msg.channel)}` };
      }
      return { ok: true, message: msg };
    }

    case 'offline_unlock_attempt': {
      if (typeof msg.challenge !== 'string' || !/^\d{6}$/.test(msg.challenge)) {
        return { ok: false, error: 'Invalid challenge' };
      }
      if (typeof msg.code !== 'string' || msg.code.trim().length === 0 || msg.code.trim().length > 32) {
        return { ok: false, error: 'Invalid code' };
      }
      return { ok: true, message: msg };
    }

    default:
      return { ok: false, error: 'Unknown message type' };
  }
}

class SlidingWindowRateLimiter {
  constructor(options = {}) {
    this.windowMs = options.windowMs || 10000;
    this.limits = {
      offline_unlock_attempt: options.unlockLimit || 10,
      screen_frame: options.frameLimit || 30,
      default: options.defaultLimit || 120,
    };
    this.buckets = new Map();
  }

  allow(sessionId, type, nowMs = Date.now()) {
    const bucketKey = `${sessionId}:${type === 'offline_unlock_attempt' || type === 'screen_frame' ? type : 'default'}`;
    const limit = this.limits[type] || this.limits.default;
    const cutoff = nowMs - this.windowMs;

    let timestamps = this.buckets.get(bucketKey) || [];
    timestamps = timestamps.filter((ts) => ts > cutoff);
    if (timestamps.length >= limit) {
      this.buckets.set(bucketKey, timestamps);
      return false;
    }
    timestamps.push(nowMs);
    this.buckets.set(bucketKey, timestamps);
    return true;
  }
}

class ServiceSessionCoordinator {
  constructor(options = {}) {
    this.heartbeatTimeoutMs = options.heartbeatTimeoutMs || 10000;
    this.nowFn = options.nowFn || (() => Date.now());
    this.emitFn = options.emitFn || ((obj) => process.stdout.write(`${IPC_OUT_PREFIX}${JSON.stringify(obj)}\n`));
    this.rateLimiter = new SlidingWindowRateLimiter(options.rateLimiterOptions);
    this.sessions = new Map(); // sessionId -> { lastHeartbeatAt, disconnectedSent }
    this.activeSessionId = null;
    this.isLocked = false;
    this.handlers = options.handlers || {};
  }

  sendToService(payload) {
    this.emitFn(payload);
  }

  setLocked(locked, lockPayload = {}) {
    this.isLocked = Boolean(locked);
    this.sendToService({ type: 'set_lock_state', locked: this.isLocked });

    for (const sessionId of this.sessions.keys()) {
      this.sendToService({
        type: this.isLocked ? 'lock' : 'unlock',
        session_id: sessionId,
        ...lockPayload,
      });
    }
  }

  disconnectSession(sessionId, reason) {
    const state = this.sessions.get(sessionId);
    if (state && state.disconnectedSent) return false;
    if (state) state.disconnectedSent = true;
    logger.warn(`Disconnecting locked Windows session ${sessionId} (${reason})`);
    this.sendToService({ type: 'disconnect_session', session_id: sessionId, reason });
    return true;
  }

  isSessionLive(sessionId) {
    const state = this.sessions.get(sessionId);
    return Boolean(state && this.nowFn() - state.lastHeartbeatAt <= this.heartbeatTimeoutMs);
  }

  checkHeartbeats() {
    const now = this.nowFn();
    const disconnected = [];
    for (const [sessionId, state] of this.sessions.entries()) {
      if (now - state.lastHeartbeatAt > this.heartbeatTimeoutMs) {
        if (!state.lossReported) {
          state.lossReported = true;
          this.handlers.onHelperLost?.(sessionId);
        }
        if (this.isLocked && this.disconnectSession(sessionId, 'helper_heartbeat_timeout')) {
          disconnected.push(sessionId);
        }
      }
    }
    return disconnected;
  }

  handleRawLine(rawLine) {
    const separator = rawLine.indexOf('\t');
    const prefix = separator > 0 ? rawLine.slice(0, separator) : '';
    const sourceSession = /^\d+$/.test(prefix) ? Number(prefix) : null;
    const validated = validateHelperMessage(sourceSession === null ? rawLine : rawLine.slice(separator + 1));
    if (!validated.ok) {
      logger.warn(`Rejected invalid IPC message: ${validated.error}`);
      return { accepted: false, error: validated.error };
    }

    const msg = validated.message;
    if (sourceSession !== null && (msg.session_id !== sourceSession || msg.type === 'helper_exited')) {
      logger.warn('Rejected mismatched helper session', { session_id: sourceSession, type: msg.type });
      return { accepted: false, error: 'helper_session_mismatch' };
    }
    const now = this.nowFn();

    if (!this.rateLimiter.allow(msg.session_id, msg.type, now)) {
      logger.warn(`Rate-limited IPC message type=${msg.type} from session=${msg.session_id}`);
      return { accepted: false, error: 'rate_limited' };
    }

    if (msg.type === 'helper_exited') {
      if (this.isLocked) {
        this.disconnectSession(msg.session_id, 'helper_exited_while_locked');
      }
      this.sessions.delete(msg.session_id);
      this.handlers.onHelperLost?.(msg.session_id);
      if (this.activeSessionId === msg.session_id) {
        this.activeSessionId = null;
      }
      return { accepted: true, type: msg.type };
    }

    const existing = this.sessions.get(msg.session_id);
    const isNewSession = !existing;
    this.sessions.set(msg.session_id, {
      lastHeartbeatAt: now,
      disconnectedSent: false,
    });
    if (msg.type !== 'foreground') this.activeSessionId = msg.session_id;

    // If a new session connects while locked, immediately push lock directive
    if (isNewSession && this.isLocked && typeof this.handlers.onSessionConnectedWhileLocked === 'function') {
      this.handlers.onSessionConnectedWhileLocked(msg.session_id);
    }

    const handlerMap = {
      helper_heartbeat: this.handlers.onHeartbeat,
      activity: this.handlers.onActivity,
      foreground: this.handlers.onForeground,
      session_event: this.handlers.onSessionEvent,
      screen_consent_result: this.handlers.onScreenConsentResult,
      screen_frame: this.handlers.onScreenFrame,
      screen_stop: this.handlers.onScreenStop,
      remote_consent_result: this.handlers.onRemoteConsentResult,
      offline_unlock_attempt: this.handlers.onOfflineUnlockAttempt,
    };

    const handler = handlerMap[msg.type];
    if (typeof handler === 'function') {
      Promise.resolve(handler(msg)).catch(() => {
        logger.warn('IPC handler failed', { type: msg.type, session_id: msg.session_id });
      });
    }

    return { accepted: true, type: msg.type };
  }
}

module.exports = {
  IPC_OUT_PREFIX,
  MAX_CONTROL_BYTES,
  MAX_FRAME_BYTES,
  validateHelperMessage,
  SlidingWindowRateLimiter,
  ServiceSessionCoordinator,
};
