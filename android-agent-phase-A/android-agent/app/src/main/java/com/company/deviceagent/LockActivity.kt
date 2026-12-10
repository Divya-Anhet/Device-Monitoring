package com.company.deviceagent

import android.app.Activity
import android.graphics.Color
import android.os.Build
import android.os.Bundle
import android.view.Gravity
import android.view.WindowManager
import android.widget.TextView

class LockActivity : Activity() {
    companion object { @Volatile var instance: LockActivity? = null }

    @Suppress("DEPRECATION")
    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        if (!Store.adminLocked) { finish(); return }
        instance = this
        if (Build.VERSION.SDK_INT >= 27) { setShowWhenLocked(true); setTurnScreenOn(true) }
        else window.addFlags(WindowManager.LayoutParams.FLAG_SHOW_WHEN_LOCKED or WindowManager.LayoutParams.FLAG_TURN_SCREEN_ON)
        window.addFlags(WindowManager.LayoutParams.FLAG_KEEP_SCREEN_ON)
        setContentView(TextView(this).apply {
            text = Store.lockMessage.ifEmpty { "This device has been locked by your administrator" }
            setTextColor(Color.WHITE); setBackgroundColor(Color.BLACK); textSize = 22f
            gravity = Gravity.CENTER; setPadding(48, 48, 48, 48)
        })
    }

    override fun onResume() {
        super.onResume()
        if (DeviceOwnerSetup.isOwner(this) && DeviceOwnerSetup.dpm(this).isLockTaskPermitted(packageName)) {
            runCatching { startLockTask() }
        }
    }

    @Suppress("OVERRIDE_DEPRECATION")
    override fun onBackPressed() { /* blocked while locked */ }

    fun release() { runCatching { stopLockTask() }; finish() }

    override fun onDestroy() { if (instance === this) instance = null; super.onDestroy() }
}
