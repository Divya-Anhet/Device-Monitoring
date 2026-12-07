package com.company.deviceagent

import android.content.Context
import android.content.Intent
import android.os.Handler
import android.os.Looper
import android.util.Log

/**
 * Controls device lock across WindowManager overlay (SYSTEM_ALERT_WINDOW),
 * DevicePolicyManager.lockNow() (Device Admin), and LockTask (Device Owner) or LockActivity fallback.
 *
 * Keeps server-authoritative adminLocked strictly separate from local offline graceLocked.
 */
object LockController {
    private const val TAG = "DeviceAgent"
    private val mainHandler = Handler(Looper.getMainLooper())

    @Volatile
    var onLockStateChanged: (() -> Unit)? = null

    data class LockOutcome(val mode: String, val message: String)

    /** Applies server-authoritative admin lock state without altering Store.graceLocked. */
    fun apply(c: Context, locked: Boolean, message: String?, fromCommand: Boolean = false): LockOutcome {
        val app = c.applicationContext
        val wasEffectiveLocked = Store.effectiveLocked
        val adminChanged = Store.adminLocked != locked
        Store.adminLocked = locked
        if (!message.isNullOrBlank()) Store.lockMessage = message

        if (!locked) {
            if (!Store.effectiveLocked) {
                releaseUiAndPolicies(app)
                OfflineUnlockManager.rotateChallenge()
                Store.offlineFailedAttempts = 0
                Store.offlineLockoutUntilMs = 0L
            } else {
                refreshUi()
            }
            if (adminChanged) Events.enqueue("unlock")
            onLockStateChanged?.invoke()
            Log.i(TAG, "LockController: admin unlocked changed=$adminChanged graceLocked=${Store.graceLocked}")
            return LockOutcome("unlocked", "Admin lock released")
        }

        if (!wasEffectiveLocked) {
            OfflineUnlockManager.getOrCreateChallenge()
        }

        val outcome = engageLockUi(app, shouldCallLockNow = adminChanged || fromCommand, sourceLabel = "admin")
        if (adminChanged) Events.enqueue("lock")
        onLockStateChanged?.invoke()
        return outcome
    }

    /** Engages the local offline-grace lock without ever setting Store.adminLocked. */
    fun applyGraceLock(c: Context) {
        val app = c.applicationContext
        val wasEffectiveLocked = Store.effectiveLocked
        val graceMsg = "Offline grace period (${Store.offlineGraceSeconds}s) exceeded. " +
            "Reconnect or enter an administrator unlock code."
        Store.graceLockMessage = graceMsg
        if (Store.graceLocked && wasEffectiveLocked) {
            refreshUi()
            return
        }
        Store.graceLocked = true
        if (!wasEffectiveLocked) {
            OfflineUnlockManager.getOrCreateChallenge()
        }
        engageLockUi(app, shouldCallLockNow = false, sourceLabel = "grace")
        onLockStateChanged?.invoke()
        Log.i(TAG, "LockController: offline grace lock activated (adminLocked=${Store.adminLocked})")
    }

    /** Clears ONLY Store.graceLocked after a successful heartbeat; preserves Store.adminLocked. */
    fun clearGraceLock(c: Context) {
        if (!Store.graceLocked) return
        val app = c.applicationContext
        Store.graceLocked = false
        Store.graceLockMessage = ""
        if (!Store.adminLocked) {
            releaseUiAndPolicies(app)
            OfflineUnlockManager.rotateChallenge()
            Store.offlineFailedAttempts = 0
            Store.offlineLockoutUntilMs = 0L
        } else {
            refreshUi()
        }
        onLockStateChanged?.invoke()
        Log.i(TAG, "LockController: offline grace lock cleared (adminLocked=${Store.adminLocked})")
    }

    /** Releases lock UI immediately after a verified local offline HMAC unlock. */
    fun releaseAfterOfflineUnlock(c: Context) {
        val app = c.applicationContext
        releaseUiAndPolicies(app)
        Events.enqueue("unlock")
        onLockStateChanged?.invoke()
        Log.i(TAG, "LockController: released after verified offline unlock")
    }

    /** Re-enforces overlay / lock UI on service start, boot, or screen wake while any lock is active. */
    fun enforceIfLocked(c: Context) {
        if (!Store.effectiveLocked) return
        val app = c.applicationContext
        val isOwner = DeviceOwnerSetup.isOwner(app)
        val hasOverlay = OverlayLockManager.canDraw(app)
        var overlayOk = false
        if (hasOverlay) {
            overlayOk = OverlayLockManager.show(app, null)
        }
        if (isOwner) {
            DeviceOwnerSetup.applyLockPolicies(app, true)
            if (LockActivity.instance == null) startLockActivity(app)
        } else if (!overlayOk && LockActivity.instance == null) {
            startLockActivity(app)
        }
    }

    private fun engageLockUi(app: Context, shouldCallLockNow: Boolean, sourceLabel: String): LockOutcome {
        val isOwner = DeviceOwnerSetup.isOwner(app)
        val hasAdmin = DeviceOwnerSetup.isAdminActive(app)
        val hasOverlay = OverlayLockManager.canDraw(app)

        var overlayOk = false
        if (hasOverlay) {
            overlayOk = OverlayLockManager.show(app, null)
        }

        if (isOwner) {
            DeviceOwnerSetup.applyLockPolicies(app, true)
            startLockActivity(app)
            DeviceOwnerSetup.lockNow(app)
            Log.i(TAG, "LockController($sourceLabel): locked mode=device_owner overlayOk=$overlayOk")
            return LockOutcome("device_owner", "Admin lock active (mode: device_owner)")
        }

        val mode: String
        val msg: String
        if (overlayOk) {
            if (hasAdmin) {
                if (shouldCallLockNow) {
                    DeviceOwnerSetup.lockNow(app)
                }
                mode = "overlay+lockNow"
                msg = "Admin lock active (mode: overlay+lockNow)"
            } else {
                mode = "overlay_only"
                msg = "Admin lock active (mode: overlay_only - Device Admin inactive)"
            }
        } else {
            startLockActivity(app)
            if (hasAdmin && shouldCallLockNow) {
                DeviceOwnerSetup.lockNow(app)
            }
            mode = "activity_only"
            msg = "Admin lock active (mode: activity_only - SYSTEM_ALERT_WINDOW not granted)"
        }

        Log.i(TAG, "LockController($sourceLabel): locked mode=$mode hasAdmin=$hasAdmin hasOverlay=$hasOverlay")
        return LockOutcome(mode, msg)
    }

    private fun releaseUiAndPolicies(app: Context) {
        OverlayLockManager.hide(app)
        DeviceOwnerSetup.applyLockPolicies(app, false)
        mainHandler.post { LockActivity.instance?.release() }
    }

    private fun refreshUi() {
        OverlayLockManager.refresh()
        LockActivity.instance?.refreshUi()
    }

    private fun startLockActivity(app: Context) {
        try {
            app.startActivity(
                Intent(app, LockActivity::class.java)
                    .addFlags(Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_CLEAR_TOP)
            )
        } catch (e: Exception) {
            Log.e(TAG, "LockController: startActivity(LockActivity) failed: ${e.message}", e)
        }
    }
}
