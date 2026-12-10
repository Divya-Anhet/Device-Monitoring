package com.company.deviceagent

import android.app.Activity
import android.content.Intent
import android.os.Build
import android.os.Bundle
import android.util.Log
import android.view.View
import android.view.WindowManager

/**
 * Fallback lock screen Activity when SYSTEM_ALERT_WINDOW is unavailable ("activity_only"),
 * and LockTask host when the app is Device Owner ("device_owner").
 * Renders LockScreenView with the 6-digit challenge and 8-digit offline unlock input.
 */
class LockActivity : Activity() {
    companion object {
        private const val TAG = "DeviceAgent"
        @Volatile
        var instance: LockActivity? = null
    }

    private var lockView: View? = null

    @Suppress("DEPRECATION")
    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        if (!Store.effectiveLocked) {
            finish()
            return
        }
        instance = this
        if (Build.VERSION.SDK_INT >= 27) {
            setShowWhenLocked(true)
            setTurnScreenOn(true)
        } else {
            window.addFlags(
                WindowManager.LayoutParams.FLAG_SHOW_WHEN_LOCKED or
                    WindowManager.LayoutParams.FLAG_TURN_SCREEN_ON
            )
        }
        window.addFlags(WindowManager.LayoutParams.FLAG_KEEP_SCREEN_ON)
        window.setSoftInputMode(
            WindowManager.LayoutParams.SOFT_INPUT_ADJUST_RESIZE or
                WindowManager.LayoutParams.SOFT_INPUT_STATE_HIDDEN
        )

        val view = LockScreenView.build(this)
        lockView = view
        setContentView(view)
        hideSystemBars()
        Log.i(TAG, "LockActivity displayed (isOwner=${DeviceOwnerSetup.isOwner(this)})")
    }

    override fun onNewIntent(intent: Intent?) {
        super.onNewIntent(intent)
        if (!Store.effectiveLocked) {
            release()
            return
        }
        refreshUi()
    }

    override fun onResume() {
        super.onResume()
        if (!Store.effectiveLocked) {
            release()
            return
        }
        refreshUi()
        hideSystemBars()
        if (DeviceOwnerSetup.isOwner(this) && DeviceOwnerSetup.dpm(this).isLockTaskPermitted(packageName)) {
            runCatching { startLockTask() }
        }
    }

    fun refreshUi() {
        runOnUiThread {
            lockView?.let { LockScreenView.refresh(it) }
        }
    }

    @Suppress("DEPRECATION")
    private fun hideSystemBars() {
        window.decorView.systemUiVisibility = (
            View.SYSTEM_UI_FLAG_LAYOUT_STABLE
                or View.SYSTEM_UI_FLAG_LAYOUT_HIDE_NAVIGATION
                or View.SYSTEM_UI_FLAG_LAYOUT_FULLSCREEN
                or View.SYSTEM_UI_FLAG_HIDE_NAVIGATION
                or View.SYSTEM_UI_FLAG_FULLSCREEN
                or View.SYSTEM_UI_FLAG_IMMERSIVE_STICKY
            )
    }

    @Suppress("OVERRIDE_DEPRECATION")
    override fun onBackPressed() { /* blocked while locked */ }

    fun release() {
        runCatching { stopLockTask() }
        finish()
        Log.i(TAG, "LockActivity released")
    }

    override fun onDestroy() {
        if (instance === this) instance = null
        super.onDestroy()
    }
}
