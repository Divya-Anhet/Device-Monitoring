package com.company.deviceagent

/**
 * Pure policy calculations for offline grace-period locking and persistent retry throttling.
 */
object OfflineUnlockPolicy {
    const val MAX_FAILED_ATTEMPTS = 5
    const val LOCKOUT_DURATION_MS = 60_000L
    const val DEFAULT_OFFLINE_GRACE_SECONDS = 120
    const val REACHABILITY_FAILURE_THRESHOLD = 3

    data class AttemptState(
        val failedAttempts: Int,
        val lockoutUntilMs: Long
    )

    sealed class AttemptDecision {
        object Success : AttemptDecision()
        data class Invalid(val nextState: AttemptState, val attemptsRemaining: Int) : AttemptDecision()
        data class LockedOut(val nextState: AttemptState, val remainingSeconds: Int) : AttemptDecision()
    }

    fun isGraceExpired(
        lastSuccessfulHeartbeatAtMs: Long,
        nowMs: Long,
        offlineGraceSeconds: Int,
        graceLockEnabled: Boolean = false
    ): Boolean {
        if (!graceLockEnabled) return false
        if (lastSuccessfulHeartbeatAtMs <= 0L) return false
        val graceSeconds = if (offlineGraceSeconds > 0) offlineGraceSeconds else DEFAULT_OFFLINE_GRACE_SECONDS
        val elapsedMs = nowMs - lastSuccessfulHeartbeatAtMs
        return elapsedMs >= graceSeconds * 1000L
    }

    fun shouldShowOfflineUnlockCard(
        adminLocked: Boolean,
        graceLocked: Boolean,
        serverReachable: Boolean,
        graceLockEnabled: Boolean = false
    ): Boolean {
        if (graceLockEnabled && graceLocked) return true
        if (!adminLocked) return false
        return !serverReachable
    }

    fun nextReachabilityState(
        currentReachable: Boolean,
        consecutiveFailures: Int,
        probeSucceeded: Boolean,
        hasNetworkTransport: Boolean = true
    ): Pair<Boolean, Int> {
        if (probeSucceeded) return true to 0
        if (!hasNetworkTransport) return false to REACHABILITY_FAILURE_THRESHOLD
        val nextFailures = consecutiveFailures + 1
        val nextReachable = if (nextFailures >= REACHABILITY_FAILURE_THRESHOLD) false else currentReachable
        return nextReachable to nextFailures
    }

    fun lockoutRemainingSeconds(lockoutUntilMs: Long, nowMs: Long): Int {
        if (lockoutUntilMs <= nowMs) return 0
        val diff = lockoutUntilMs - nowMs
        return ((diff + 999L) / 1000L).toInt().coerceAtLeast(1)
    }

    fun normalizeState(state: AttemptState, nowMs: Long): AttemptState =
        if (state.lockoutUntilMs > 0L && nowMs >= state.lockoutUntilMs) {
            AttemptState(failedAttempts = 0, lockoutUntilMs = 0L)
        } else {
            state
        }

    fun evaluateAttempt(
        current: AttemptState,
        isCodeValid: Boolean,
        nowMs: Long
    ): AttemptDecision {
        val normalized = normalizeState(current, nowMs)
        if (normalized.lockoutUntilMs > nowMs) {
            return AttemptDecision.LockedOut(
                nextState = normalized,
                remainingSeconds = lockoutRemainingSeconds(normalized.lockoutUntilMs, nowMs)
            )
        }

        if (isCodeValid) {
            return AttemptDecision.Success
        }

        val nextAttempts = normalized.failedAttempts + 1
        return if (nextAttempts >= MAX_FAILED_ATTEMPTS) {
            val lockedState = AttemptState(
                failedAttempts = nextAttempts,
                lockoutUntilMs = nowMs + LOCKOUT_DURATION_MS
            )
            AttemptDecision.LockedOut(
                nextState = lockedState,
                remainingSeconds = (LOCKOUT_DURATION_MS / 1000L).toInt()
            )
        } else {
            AttemptDecision.Invalid(
                nextState = AttemptState(failedAttempts = nextAttempts, lockoutUntilMs = 0L),
                attemptsRemaining = MAX_FAILED_ATTEMPTS - nextAttempts
            )
        }
    }
}
