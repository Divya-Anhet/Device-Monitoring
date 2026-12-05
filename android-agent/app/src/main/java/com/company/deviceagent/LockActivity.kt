package com.company.deviceagent

import android.app.Activity
import android.graphics.Color
import android.graphics.Typeface
import android.os.Build
import android.os.Bundle
import android.util.Log
import android.view.Gravity
import android.view.View
import android.view.WindowManager
import android.widget.LinearLayout
import android.widget.TextView

/**
 * Fallback lock screen Activity when SYSTEM_ALERT_WINDOW is unavailable ("activity_only"),
 * and LockTask host when the app is Device Owner ("device_owner").
 */
class LockActivity : Activity() {
    companion object {
        private const val TAG = "DeviceAgent"
        @Volatile
        var instance: LockActivity? = null
    }

    @Suppress("DEPRECATION")
    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        if (!Store.adminLocked) {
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

        val density = resources.displayMetrics.density
        val pad = (32 * density).toInt()
        val gap = (16 * density).toInt()

        val root = LinearLayout(this).apply {
            orientation = LinearLayout.VERTICAL
            gravity = Gravity.CENTER
            setBackgroundColor(Color.parseColor("#0F172A"))
            setPadding(pad, pad, pad, pad)
        }
        root.addView(TextView(this).apply {
            text = "ORGANIZATION MANAGED DEVICE"
            setTextColor(Color.parseColor("#94A3B8"))
            textSize = 13f
            typeface = Typeface.DEFAULT_BOLD
            gravity = Gravity.CENTER
        })
        root.addView(TextView(this).apply {
            text = "Device locked by administrator"
            setTextColor(Color.WHITE)
            textSize = 24f
            typeface = Typeface.DEFAULT_BOLD
            gravity = Gravity.CENTER
            setPadding(0, gap, 0, gap)
        })
        root.addView(TextView(this).apply {
            text = Store.lockMessage.ifBlank { "This device has been locked by your administrator" }
            setTextColor(Color.parseColor("#E2E8F0"))
            textSize = 17f
            gravity = Gravity.CENTER
        })
        setContentView(root)
        hideSystemBars()
        Log.i(TAG, "LockActivity displayed (isOwner=${DeviceOwnerSetup.isOwner(this)})")
    }

    override fun onResume() {
        super.onResume()
        if (!Store.adminLocked) {
            release()
            return
        }
        hideSystemBars()
        if (DeviceOwnerSetup.isOwner(this) && DeviceOwnerSetup.dpm(this).isLockTaskPermitted(packageName)) {
            runCatching { startLockTask() }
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
