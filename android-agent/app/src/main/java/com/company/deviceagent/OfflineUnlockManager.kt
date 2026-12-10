package com.company.deviceagent

import android.content.Context
import android.util.Log

/**
 * Coordinates challenge persistence, local HMAC verification, persistent 5-attempt lockout,
 * online-override prevention, and offline unlock event queuing.
 *
 * Security rule: NEVER log deviceSecret, challenge strings, or 8-digit unlock codes.
 */
object OfflineUnlockManager {
    private const val TAG = "DeviceAgent"

    sealed class UnlockOutcome {
        object Unlocked : UnlockOutcome()
        object ReenrollRequired : UnlockOutcome()
        data class ValidationError(val message: String) : UnlockOutcome()
        data class OnlineAdminLock(val message: String) : UnlockOutcome()
        data class InvalidCode(val attemptsRemaining: Int) : UnlockOutcome()
        data class LockedOut(val remainingSeconds: Int) : UnlockOutcome()
    }

    fun hasSecret(): Boolean = Store.deviceSecret.isNotBlank()

    fun isOfflineOrGraceLocked(context: Context): Boolean {
        val graceEnabled = Store.offlineGraceLockEnabled
        if (graceEnabled && Store.graceLocked) return true
        val app = context.applicationContext
        if (!Api.hasNetworkTransport(app)) {
            if (Store.serverReachable) {
                Store.serverReachable = false
            }
            return OfflineUnlockPolicy.shouldShowOfflineUnlockCard(
                adminLocked = Store.adminLocked,
                graceLocked = Store.graceLocked,
                serverReachable = false,
                graceLockEnabled = graceEnabled
            )
        }
        return OfflineUnlockPolicy.shouldShowOfflineUnlockCard(
            adminLocked = Store.adminLocked,
            graceLocked = Store.graceLocked,
            serverReachable = Store.serverReachable,
            graceLockEnabled = graceEnabled
        )
    }

    fun isChallengeValidFormat(value: String): Boolean =
        value.length == 6 && value.all { it.isDigit() }

    /**
     * Returns the persisted 6-digit challenge for the active lock session, or generates
     * and persists a new SecureRandom 6-digit challenge if none is stored yet.
     */
    fun getOrCreateChallenge(): String {
        val existing = Store.offlineChallenge
        if (isChallengeValidFormat(existing)) return existing
        val created = OfflineUnlockCrypto.generateChallenge()
        Store.offlineChallenge = created
        return created
    }

    /** Generates and persists a fresh 6-digit challenge after unlock or on new lock transition. */
    fun rotateChallenge(): String {
        val next = OfflineUnlockCrypto.generateChallenge()
        Store.offlineChallenge = next
        return next
    }

    fun currentLockoutRemainingSeconds(nowMs: Long = System.currentTimeMillis()): Int {
        val until = Store.offlineLockoutUntilMs
        if (until <= 0L) return 0
        if (nowMs >= until) {
            Store.offlineFailedAttempts = 0
            Store.offlineLockoutUntilMs = 0L
            return 0
        }
        return OfflineUnlockPolicy.lockoutRemainingSeconds(until, nowMs)
    }

    /**
     * Verifies a user-entered 8-digit offline unlock code (blocking; run on a background thread).
     */
    fun verifyAndUnlock(context: Context, enteredCode: String): UnlockOutcome {
        val app = context.applicationContext
        if (!hasSecret()) {
            return UnlockOutcome.ReenrollRequired
        }

        val now = System.currentTimeMillis()
        val lockoutRem = currentLockoutRemainingSeconds(now)
        if (lockoutRem > 0) {
            return UnlockOutcome.LockedOut(lockoutRem)
        }

        val normalized = enteredCode.trim()
        if (normalized.length != 8 || !normalized.all { it.isDigit() }) {
            return UnlockOutcome.ValidationError("Enter the 8-digit unlock code.")
        }

        // Offline unlock is allowed only while truly offline or grace-locked;
        // if an admin lock is active and the server is reachable, let the server decide.
        if (Store.adminLocked && Api.canReachServer(app)) {
            Store.serverReachable = true
            LockController.refreshUi()
            Log.i(TAG, "OfflineUnlockManager: rejected offline code because server is reachable")
            return UnlockOutcome.OnlineAdminLock(
                "Device is online — ask your administrator to unlock from the dashboard."
            )
        }

        val challenge = getOrCreateChallenge()
        val matched = OfflineUnlockCrypto.verifyCode(challenge, Store.deviceSecret, normalized)

        val currentState = OfflineUnlockPolicy.AttemptState(
            failedAttempts = Store.offlineFailedAttempts,
            lockoutUntilMs = Store.offlineLockoutUntilMs
        )

        return when (val decision = OfflineUnlockPolicy.evaluateAttempt(currentState, matched, now)) {
            is OfflineUnlockPolicy.AttemptDecision.Success -> {
                Store.offlineFailedAttempts = 0
                Store.offlineLockoutUntilMs = 0L
                Store.adminLocked = false
                Store.graceLocked = false
                Store.graceLockMessage = ""
                // Reset grace clock so a still-offline device does not re-lock immediately at the next heartbeat
                Store.lastSuccessfulHeartbeatAt = now
                rotateChallenge()
                OfflineUnlockQueue.enqueue(now, "hmac_challenge")
                LockController.releaseAfterOfflineUnlock(app)
                Log.i(TAG, "OfflineUnlockManager: verified offline unlock; queued unlock event")
                UnlockOutcome.Unlocked
            }
            is OfflineUnlockPolicy.AttemptDecision.Invalid -> {
                Store.offlineFailedAttempts = decision.nextState.failedAttempts
                Store.offlineLockoutUntilMs = decision.nextState.lockoutUntilMs
                Log.i(TAG, "OfflineUnlockManager: invalid unlock code attempt")
                UnlockOutcome.InvalidCode(decision.attemptsRemaining)
            }
            is OfflineUnlockPolicy.AttemptDecision.LockedOut -> {
                Store.offlineFailedAttempts = decision.nextState.failedAttempts
                Store.offlineLockoutUntilMs = decision.nextState.lockoutUntilMs
                Log.i(TAG, "OfflineUnlockManager: max wrong attempts reached -> lockout active")
                UnlockOutcome.LockedOut(decision.remainingSeconds)
            }
        }
    }
}
