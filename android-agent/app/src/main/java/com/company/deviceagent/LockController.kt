package com.company.deviceagent

import android.content.Context
import android.content.Intent
import android.os.Handler
import android.os.Looper
import android.util.Log

/**
 * Controls device admin lock across WindowManager overlay (SYSTEM_ALERT_WINDOW),
 * DevicePolicyManager.lockNow() (Device Admin), and LockTask (Device Owner) or LockActivity fallback.
 */
object LockController {
    private const val TAG = "DeviceAgent"
    private val mainHandler = Handler(Looper.getMainLooper())

    data class LockOutcome(val mode: String, val message: String)

    fun apply(c: Context, locked: Boolean, message: String?, fromCommand: Boolean = false): LockOutcome {
        val app = c.applicationContext
        val changed = Store.adminLocked != locked
        Store.adminLocked = locked
        if (!message.isNullOrBlank()) Store.lockMessage = message

        if (!locked) {
            OverlayLockManager.hide(app)
            DeviceOwnerSetup.applyLockPolicies(app, false)
            mainHandler.post { LockActivity.instance?.release() }
            if (changed) Events.enqueue("unlock")
            Log.i(TAG, "LockController: unlocked changed=$changed")
            return LockOutcome("unlocked", "Admin lock released")
        }

        val isOwner = DeviceOwnerSetup.isOwner(app)
        val hasAdmin = DeviceOwnerSetup.isAdminActive(app)
        val hasOverlay = OverlayLockManager.canDraw(app)

        var overlayOk = false
        if (hasOverlay) {
            overlayOk = OverlayLockManager.show(app, Store.lockMessage)
        }

        if (isOwner) {
            DeviceOwnerSetup.applyLockPolicies(app, true)
            startLockActivity(app)
            DeviceOwnerSetup.lockNow(app)
            if (changed) Events.enqueue("lock")
            Log.i(TAG, "LockController: locked mode=device_owner changed=$changed overlayOk=$overlayOk")
            return LockOutcome("device_owner", "Admin lock active (mode: device_owner)")
        }

        val mode: String
        val msg: String
        if (overlayOk) {
            if (hasAdmin) {
                if (changed || fromCommand) {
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
            if (hasAdmin && (changed || fromCommand)) {
                DeviceOwnerSetup.lockNow(app)
            }
            mode = "activity_only"
            msg = "Admin lock active (mode: activity_only - SYSTEM_ALERT_WINDOW not granted)"
        }

        if (changed) Events.enqueue("lock")
        Log.i(TAG, "LockController: locked mode=$mode changed=$changed hasAdmin=$hasAdmin hasOverlay=$hasOverlay")
        return LockOutcome(mode, msg)
    }

    /** Re-enforces overlay / lock UI on service start, boot, or screen wake while locked=true. */
    fun enforceIfLocked(c: Context) {
        if (!Store.adminLocked) return
        val app = c.applicationContext
        val isOwner = DeviceOwnerSetup.isOwner(app)
        val hasOverlay = OverlayLockManager.canDraw(app)
        var overlayOk = false
        if (hasOverlay) {
            overlayOk = OverlayLockManager.show(app, Store.lockMessage)
        }
        if (isOwner) {
            DeviceOwnerSetup.applyLockPolicies(app, true)
            if (LockActivity.instance == null) startLockActivity(app)
        } else if (!overlayOk && LockActivity.instance == null) {
            startLockActivity(app)
        }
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
