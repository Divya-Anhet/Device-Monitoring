package com.company.deviceagent

import android.content.Context
import android.graphics.PixelFormat
import android.os.Build
import android.os.Handler
import android.os.Looper
import android.provider.Settings
import android.util.Log
import android.view.Gravity
import android.view.View
import android.view.WindowManager
import java.util.concurrent.CountDownLatch
import java.util.concurrent.TimeUnit

/**
 * Full-screen WindowManager TYPE_APPLICATION_OVERLAY lock screen controlled by AgentService.
 * Renders LockScreenView with managed-device notice and offline HMAC challenge-response unlock.
 */
object OverlayLockManager {
    private const val TAG = "DeviceAgent"
    private val mainHandler = Handler(Looper.getMainLooper())

    @Volatile
    private var overlayView: View? = null

    fun canDraw(context: Context): Boolean = Settings.canDrawOverlays(context)

    fun isShowing(): Boolean = overlayView != null

    fun refresh() {
        mainHandler.post {
            val existing = overlayView ?: return@post
            LockScreenView.refresh(existing)
            applyImmersive(existing)
        }
    }

    fun show(context: Context, message: String? = null): Boolean {
        val app = context.applicationContext
        if (!canDraw(app)) {
            Log.e(TAG, "OverlayLockManager.show: SYSTEM_ALERT_WINDOW not granted")
            return false
        }

        if (!message.isNullOrBlank() && Store.adminLocked) {
            Store.lockMessage = message
        }

        return runOnMainSync {
            try {
                val wm = app.getSystemService(WindowManager::class.java)
                val existing = overlayView
                if (existing != null) {
                    LockScreenView.refresh(existing)
                    applyImmersive(existing)
                    Log.i(TAG, "OverlayLockManager: overlay refreshed")
                    return@runOnMainSync true
                }

                val view = LockScreenView.build(app)
                val params = buildLayoutParams()
                wm.addView(view, params)
                applyImmersive(view)
                overlayView = view
                Log.i(TAG, "OverlayLockManager: overlay added")
                true
            } catch (e: Exception) {
                Log.e(TAG, "OverlayLockManager: addView failed: ${e.message}", e)
                overlayView = null
                false
            }
        }
    }

    fun hideIfShowing() {
        val ctx = overlayView?.context?.applicationContext ?: return
        hide(ctx)
    }

    fun hide(context: Context) {
        val app = context.applicationContext
        runOnMainSync {
            val view = overlayView ?: return@runOnMainSync true
            try {
                val wm = app.getSystemService(WindowManager::class.java)
                wm.removeViewImmediate(view)
                Log.i(TAG, "OverlayLockManager: overlay removed")
            } catch (e: Exception) {
                Log.e(TAG, "OverlayLockManager: removeViewImmediate failed: ${e.message}", e)
            } finally {
                overlayView = null
            }
            true
        }
    }

    @Suppress("DEPRECATION")
    private fun buildLayoutParams(): WindowManager.LayoutParams {
        val flags = WindowManager.LayoutParams.FLAG_LAYOUT_IN_SCREEN or
            WindowManager.LayoutParams.FLAG_KEEP_SCREEN_ON or
            WindowManager.LayoutParams.FLAG_SHOW_WHEN_LOCKED or
            WindowManager.LayoutParams.FLAG_DISMISS_KEYGUARD

        return WindowManager.LayoutParams(
            WindowManager.LayoutParams.MATCH_PARENT,
            WindowManager.LayoutParams.MATCH_PARENT,
            WindowManager.LayoutParams.TYPE_APPLICATION_OVERLAY,
            flags,
            PixelFormat.OPAQUE
        ).apply {
            gravity = Gravity.TOP or Gravity.START
            softInputMode = WindowManager.LayoutParams.SOFT_INPUT_ADJUST_RESIZE or
                WindowManager.LayoutParams.SOFT_INPUT_STATE_HIDDEN
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.P) {
                layoutInDisplayCutoutMode =
                    WindowManager.LayoutParams.LAYOUT_IN_DISPLAY_CUTOUT_MODE_SHORT_EDGES
            }
        }
    }

    @Suppress("DEPRECATION")
    private fun applyImmersive(view: View) {
        view.systemUiVisibility = (
            View.SYSTEM_UI_FLAG_LAYOUT_STABLE
                or View.SYSTEM_UI_FLAG_LAYOUT_HIDE_NAVIGATION
                or View.SYSTEM_UI_FLAG_LAYOUT_FULLSCREEN
                or View.SYSTEM_UI_FLAG_HIDE_NAVIGATION
                or View.SYSTEM_UI_FLAG_FULLSCREEN
                or View.SYSTEM_UI_FLAG_IMMERSIVE_STICKY
            )
    }

    private fun runOnMainSync(block: () -> Boolean): Boolean {
        if (Looper.myLooper() == Looper.getMainLooper()) {
            return block()
        }
        var result = false
        val latch = CountDownLatch(1)
        mainHandler.post {
            try {
                result = block()
            } finally {
                latch.countDown()
            }
        }
        if (!latch.await(2, TimeUnit.SECONDS)) {
            Log.e(TAG, "OverlayLockManager: main thread operation timed out")
        }
        return result
    }
}
