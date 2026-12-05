package com.company.deviceagent

import android.content.Context
import android.graphics.Color
import android.graphics.PixelFormat
import android.graphics.Typeface
import android.os.Build
import android.os.Handler
import android.os.Looper
import android.provider.Settings
import android.util.Log
import android.view.Gravity
import android.view.KeyEvent
import android.view.View
import android.view.WindowManager
import android.widget.LinearLayout
import android.widget.TextView
import java.util.concurrent.CountDownLatch
import java.util.concurrent.TimeUnit

/**
 * Full-screen WindowManager TYPE_APPLICATION_OVERLAY lock screen controlled by AgentService.
 * Consumes all touch and key events and covers status/navigation bars without any close button.
 */
object OverlayLockManager {
    private const val TAG = "DeviceAgent"
    private val mainHandler = Handler(Looper.getMainLooper())

    @Volatile
    private var overlayView: View? = null

    fun canDraw(context: Context): Boolean = Settings.canDrawOverlays(context)

    fun isShowing(): Boolean = overlayView != null

    fun show(context: Context, message: String? = null): Boolean {
        val app = context.applicationContext
        if (!canDraw(app)) {
            Log.e(TAG, "OverlayLockManager.show: SYSTEM_ALERT_WINDOW not granted")
            return false
        }

        val displayMsg = message?.takeIf { it.isNotBlank() }
            ?: Store.lockMessage.ifBlank { "This device has been locked by your administrator" }

        return runOnMainSync {
            try {
                val wm = app.getSystemService(WindowManager::class.java)
                val existing = overlayView
                if (existing != null) {
                    existing.findViewWithTag<TextView>("lock_msg")?.text = displayMsg
                    applyImmersive(existing)
                    existing.requestFocus()
                    Log.i(TAG, "OverlayLockManager: overlay refreshed")
                    return@runOnMainSync true
                }

                val view = buildView(app, displayMsg)
                val params = buildLayoutParams()
                wm.addView(view, params)
                applyImmersive(view)
                view.requestFocus()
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
            WindowManager.LayoutParams.FLAG_LAYOUT_NO_LIMITS or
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
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.P) {
                layoutInDisplayCutoutMode =
                    WindowManager.LayoutParams.LAYOUT_IN_DISPLAY_CUTOUT_MODE_SHORT_EDGES
            }
        }
    }

    private fun buildView(context: Context, lockMessage: String): View {
        val density = context.resources.displayMetrics.density
        val pad = (32 * density).toInt()
        val gap = (16 * density).toInt()

        val root = LinearLayout(context).apply {
            orientation = LinearLayout.VERTICAL
            gravity = Gravity.CENTER
            setBackgroundColor(Color.parseColor("#0F172A"))
            setPadding(pad, pad, pad, pad)
            isClickable = true
            isFocusable = true
            isFocusableInTouchMode = true
            setOnTouchListener { _, _ -> true }
            setOnKeyListener { _, keyCode, event ->
                Log.i(TAG, "OverlayLockManager: blocked keyCode=$keyCode action=${event.action}")
                true
            }
        }

        val orgLabel = TextView(context).apply {
            text = "ORGANIZATION MANAGED DEVICE"
            setTextColor(Color.parseColor("#94A3B8"))
            textSize = 13f
            typeface = Typeface.DEFAULT_BOLD
            gravity = Gravity.CENTER
            letterSpacing = 0.12f
        }

        val titleView = TextView(context).apply {
            text = "Device locked by administrator"
            setTextColor(Color.WHITE)
            textSize = 26f
            typeface = Typeface.DEFAULT_BOLD
            gravity = Gravity.CENTER
            setPadding(0, gap, 0, gap)
        }

        val messageView = TextView(context).apply {
            tag = "lock_msg"
            text = lockMessage
            setTextColor(Color.parseColor("#E2E8F0"))
            textSize = 17f
            gravity = Gravity.CENTER
            setPadding(0, 0, 0, gap * 2)
        }

        val uidView = TextView(context).apply {
            val uid = Store.deviceUid.ifBlank { "Managed Tablet" }
            text = "Device ID: $uid\nContact your IT administrator to unlock this device."
            setTextColor(Color.parseColor("#64748B"))
            textSize = 13f
            gravity = Gravity.CENTER
        }

        root.addView(orgLabel)
        root.addView(titleView)
        root.addView(messageView)
        root.addView(uidView)
        return root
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
