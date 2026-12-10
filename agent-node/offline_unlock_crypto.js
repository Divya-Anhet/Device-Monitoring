const crypto = require('crypto');

const MAX_FAILED_ATTEMPTS = 5;
const LOCKOUT_DURATION_MS = 60 * 1000;
const DEFAULT_OFFLINE_GRACE_SECONDS = 120;

/**
 * Computes and verifies offline challenge-response unlock codes in Node.
 *
 * Matches app/Services/OfflineUnlockService.php and Android OfflineUnlockCrypto.kt:
 * - UTF-8 bytes of device_secret used directly as HMAC-SHA256 key
 * - UTF-8 bytes of challenge hashed with HMAC-SHA256
 * - RFC-4226 dynamic truncation with offset = hmac[31] & 0x0f
 * - 31-bit big-endian integer mod 10^8, zero-padded to 8 digits
 * - Constant-time comparison via crypto.timingSafeEqual
 *
 * Production upgrade note: Replace symmetric HMAC-SHA256 with Ed25519 asymmetric signing
 * so only the central server holds the private key while endpoints verify via pinned public key.
 */
function generateChallenge() {
  return String(crypto.randomInt(0, 1000000)).padStart(6, '0');
}

function generateCode(challenge, deviceSecret) {
  const hmac = crypto
    .createHmac('sha256', Buffer.from(String(deviceSecret), 'utf8'))
    .update(Buffer.from(String(challenge), 'utf8'))
    .digest();

  const offset = hmac[31] & 0x0f;
  const binary =
    ((hmac[offset] & 0x7f) << 24) |
    ((hmac[offset + 1] & 0xff) << 16) |
    ((hmac[offset + 2] & 0xff) << 8) |
    (hmac[offset + 3] & 0xff);

  return String(binary % 100000000).padStart(8, '0');
}

function verifyCode(challenge, deviceSecret, candidate) {
  if (!deviceSecret || typeof deviceSecret !== 'string') return false;
  if (!challenge || typeof challenge !== 'string') return false;
  const normalized = typeof candidate === 'string' ? candidate.trim() : '';
  if (!/^\d{8}$/.test(normalized)) return false;

  const expected = generateCode(challenge, deviceSecret);
  return crypto.timingSafeEqual(
    Buffer.from(expected, 'ascii'),
    Buffer.from(normalized, 'ascii')
  );
}

function isGraceExpired(
  lastSuccessfulHeartbeatAtMs,
  nowMs,
  offlineGraceSeconds,
  graceLockEnabled = false
) {
  if (!graceLockEnabled) return false;
  if (!lastSuccessfulHeartbeatAtMs || lastSuccessfulHeartbeatAtMs <= 0) return false;
  const graceSeconds =
    Number.isFinite(offlineGraceSeconds) && offlineGraceSeconds > 0
      ? offlineGraceSeconds
      : DEFAULT_OFFLINE_GRACE_SECONDS;
  return nowMs - lastSuccessfulHeartbeatAtMs >= graceSeconds * 1000;
}

function shouldShowOfflineUnlockCard({
  adminLocked,
  graceLocked,
  serverReachable,
  graceLockEnabled = false,
}) {
  if (graceLockEnabled && graceLocked) return true;
  if (!adminLocked) return false;
  return !serverReachable;
}

function lockoutRemainingSeconds(lockoutUntilMs, nowMs) {
  if (!lockoutUntilMs || lockoutUntilMs <= nowMs) return 0;
  return Math.max(1, Math.ceil((lockoutUntilMs - nowMs) / 1000));
}

function normalizeAttemptState(state, nowMs) {
  const failedAttempts = Number.isInteger(state?.failedAttempts) ? state.failedAttempts : 0;
  const lockoutUntilMs = typeof state?.lockoutUntilMs === 'number' ? state.lockoutUntilMs : 0;
  if (lockoutUntilMs > 0 && nowMs >= lockoutUntilMs) {
    return { failedAttempts: 0, lockoutUntilMs: 0 };
  }
  return { failedAttempts, lockoutUntilMs };
}

function evaluateAttempt(state, isCodeValid, nowMs) {
  const normalized = normalizeAttemptState(state, nowMs);
  if (normalized.lockoutUntilMs > nowMs) {
    return {
      status: 'locked_out',
      nextState: normalized,
      remainingSeconds: lockoutRemainingSeconds(normalized.lockoutUntilMs, nowMs),
    };
  }

  if (isCodeValid) {
    return {
      status: 'success',
      nextState: { failedAttempts: 0, lockoutUntilMs: 0 },
    };
  }

  const nextAttempts = normalized.failedAttempts + 1;
  if (nextAttempts >= MAX_FAILED_ATTEMPTS) {
    return {
      status: 'locked_out',
      nextState: {
        failedAttempts: nextAttempts,
        lockoutUntilMs: nowMs + LOCKOUT_DURATION_MS,
      },
      remainingSeconds: Math.floor(LOCKOUT_DURATION_MS / 1000),
    };
  }

  return {
    status: 'invalid',
    nextState: {
      failedAttempts: nextAttempts,
      lockoutUntilMs: 0,
    },
    attemptsRemaining: MAX_FAILED_ATTEMPTS - nextAttempts,
  };
}

module.exports = {
  MAX_FAILED_ATTEMPTS,
  LOCKOUT_DURATION_MS,
  DEFAULT_OFFLINE_GRACE_SECONDS,
  generateChallenge,
  generateCode,
  verifyCode,
  isGraceExpired,
  shouldShowOfflineUnlockCard,
  lockoutRemainingSeconds,
  normalizeAttemptState,
  evaluateAttempt,
};
