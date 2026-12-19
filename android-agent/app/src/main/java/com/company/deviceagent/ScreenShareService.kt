package com.company.deviceagent

import android.app.Activity
import android.app.KeyguardManager
import android.app.Notification
import android.app.NotificationManager
import android.app.PendingIntent
import android.app.Service
import android.content.Context
import android.content.Intent
import android.content.pm.ServiceInfo
import android.graphics.Bitmap
import android.graphics.PixelFormat
import android.hardware.display.DisplayManager
import android.hardware.display.VirtualDisplay
import android.media.Image
import android.media.ImageReader
import android.media.projection.MediaProjection
import android.media.projection.MediaProjectionManager
import android.os.Build
import android.os.Handler
import android.os.IBinder
import android.os.Looper
import android.os.PowerManager
import android.os.SystemClock
import android.util.DisplayMetrics
import android.util.Log
import android.view.WindowManager
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.SupervisorJob
import kotlinx.coroutines.cancel
import kotlinx.coroutines.delay
import kotlinx.coroutines.isActive
import kotlinx.coroutines.launch
import kotlinx.coroutines.withContext
import java.io.ByteArrayOutputStream
import java.nio.ByteBuffer
import kotlin.math.roundToInt

class ScreenShareService : Service() {
    private val work = CoroutineScope(SupervisorJob() + Dispatchers.IO)
    private val mainHandler = Handler(Looper.getMainLooper())
    private var projection: MediaProjection? = null
    private var reader: ImageReader? = null
    private var display: VirtualDisplay? = null
    private var enrollmentToken = ""
    private var endReason = "agent_stopped"
    private val dip get() = resources.displayMetrics.densityDpi

    private val projectionCallback = object : MediaProjection.Callback() {
        override fun onStop() {
            endReason = "employee_stopped"
            stopSelf()
        }

        override fun onCapturedContentResize(width: Int, height: Int) {
            val currentDisplay = display ?: return
            val (w, h) = scaledSize(width, height)
            if (reader?.width == w && reader?.height == h) return
            runCatching {
                val next = ImageReader.newInstance(w, h, PixelFormat.RGBA_8888, 2)
                try {
                    currentDisplay.resize(w, h, dip)
                    currentDisplay.surface = next.surface
                } catch (e: Exception) {
                    next.close()
                    throw e
                }
                reader?.close()
                reader = next
            }.onFailure { stopSelf() }
        }
    }

    override fun onBind(intent: Intent?): IBinder? = null

    override fun onStartCommand(intent: Intent?, flags: Int, startId: Int): Int {
        if (intent?.action == ACTION_STOP) {
            endReason = "employee_stopped"
            stopSelf()
            return START_NOT_STICKY
        }
        if (sessionId != 0L) return START_NOT_STICKY
        val id = intent?.getLongExtra(ScreenShareRequests.EXTRA_ID, 0) ?: 0
        @Suppress("DEPRECATION")
        val consent = intent?.getParcelableExtra<Intent>(EXTRA_CONSENT)
        if (id <= 0 || consent == null) {
            stopSelf()
            return START_NOT_STICKY
        }
        enrollmentToken = Store.deviceToken
        sessionId = id
        val interval = intent.getIntExtra(EXTRA_INTERVAL, 2000).toLong()
        val duration = intent.getIntExtra(EXTRA_DURATION, 900) * 1000L
        try {
            val nm = ScreenShareRequests.notificationManager(this)
            if (!nm.areNotificationsEnabled() ||
                nm.getNotificationChannel(ScreenShareRequests.CHANNEL)?.importance == NotificationManager.IMPORTANCE_NONE ||
                !canShare()
            ) {
                endReason = "indicator_unavailable"
                stopSelf()
                return START_NOT_STICKY
            }
            val stop = PendingIntent.getService(
                this, 0, Intent(this, ScreenShareService::class.java).setAction(ACTION_STOP),
                PendingIntent.FLAG_IMMUTABLE
            )
            val notification = Notification.Builder(this, ScreenShareRequests.CHANNEL)
                .setSmallIcon(android.R.drawable.ic_menu_view)
                .setContentTitle("Screen sharing is on")
                .setContentText("An administrator can view your screen.")
                .setOngoing(true)
                .addAction(Notification.Action.Builder(null, "Stop sharing", stop).build())
                .build()
            if (Build.VERSION.SDK_INT >= 29) {
                startForeground(NOTIFICATION_ID, notification, ServiceInfo.FOREGROUND_SERVICE_TYPE_MEDIA_PROJECTION)
            } else {
                startForeground(NOTIFICATION_ID, notification)
            }

            val manager = getSystemService(MediaProjectionManager::class.java)
            val activeProjection = checkNotNull(manager.getMediaProjection(Activity.RESULT_OK, consent))
            projection = activeProjection
            activeProjection.registerCallback(projectionCallback, mainHandler)
            val metrics = DisplayMetrics()
            @Suppress("DEPRECATION")
            getSystemService(WindowManager::class.java).defaultDisplay.getRealMetrics(metrics)
            val (w, h) = scaledSize(metrics.widthPixels, metrics.heightPixels)
            val capture = ImageReader.newInstance(w, h, PixelFormat.RGBA_8888, 2)
            reader = capture
            display = checkNotNull(activeProjection.createVirtualDisplay(
                "Device Agent screen sharing", w, h, dip,
                DisplayManager.VIRTUAL_DISPLAY_FLAG_AUTO_MIRROR, capture.surface, null, null
            ))
            work.launch { uploadFrames(id, interval, duration) }
        } catch (e: Exception) {
            Log.w("DeviceAgent", "Unable to start screen sharing", e)
            endReason = "capture_failed"
            stopSelf()
        }
        return START_NOT_STICKY
    }

    private fun canShare(): Boolean =
        Store.enrolled && enrollmentToken == Store.deviceToken && !Store.effectiveLocked &&
            Store.supportConsentVersion == Consent.VERSION && Api.hasNetworkTransport(this) &&
            ScreenShareRequests.canNotify(this) &&
            getSystemService(PowerManager::class.java).isInteractive &&
            !getSystemService(KeyguardManager::class.java).isKeyguardLocked

    private suspend fun uploadFrames(id: Long, interval: Long, duration: Long) {
        try {
            if (!canShare()) return
            if (!Api.acknowledgeScreenShare(id).ok || !Api.respondToScreenShare(id, true).ok) return
            val deadline = SystemClock.elapsedRealtime() + duration
            while (work.isActive && canShare() && SystemClock.elapsedRealtime() < deadline) {
                // Copy pixels before leaving the main dispatcher so resize or stop can safely close the reader.
                val pixels = withContext(Dispatchers.Main) {
                    reader?.acquireLatestImage()?.use { image -> copyFrame(image) }
                }
                if (pixels != null) {
                    val bytes = ByteArrayOutputStream()
                    try {
                        pixels.compress(Bitmap.CompressFormat.JPEG, 65, bytes)
                    } finally {
                        pixels.recycle()
                    }
                    if (work.isActive && canShare() && bytes.size() > 0) {
                        val result = Api.sendScreenFrame(id, bytes.toByteArray())
                        if (!result.ok || result.json?.optBoolean("continue") != true) break
                    }
                }
                delay(interval)
            }
        } catch (e: Exception) {
            Log.w("DeviceAgent", "Screen sharing ended: ${e.javaClass.simpleName}")
        } finally {
            if (work.isActive) withContext(Dispatchers.Main) { stopSelf() }
        }
    }

    private fun copyFrame(image: Image): Bitmap {
        val plane = image.planes[0]
        val rowBytes = image.width * plane.pixelStride
        val input = plane.buffer
        val pixels = if (plane.rowStride == rowBytes) {
            input
        } else {
            ByteBuffer.allocateDirect(rowBytes * image.height).apply {
                val row = input.duplicate()
                for (y in 0 until image.height) {
                    val offset = y * plane.rowStride
                    row.limit(offset + rowBytes)
                    row.position(offset)
                    put(row)
                }
                rewind()
            }
        }
        return Bitmap.createBitmap(image.width, image.height, Bitmap.Config.ARGB_8888).apply {
            copyPixelsFromBuffer(pixels)
        }
    }

    private fun scaledSize(width: Int, height: Int): Pair<Int, Int> {
        val scale = minOf(1.0, 1280.0 / maxOf(width, height))
        return (width * scale).roundToInt().coerceAtLeast(1) to (height * scale).roundToInt().coerceAtLeast(1)
    }

    override fun onDestroy() {
        val id = sessionId
        sessionId = 0
        work.cancel()
        display?.release()
        reader?.close()
        projection?.unregisterCallback(projectionCallback)
        projection?.stop()
        if (id > 0 && enrollmentToken == Store.deviceToken) {
            CoroutineScope(Dispatchers.IO).launch {
                if (enrollmentToken == Store.deviceToken) runCatching { Api.endScreenShare(id, endReason) }
            }
        }
        super.onDestroy()
    }

    companion object {
        private const val NOTIFICATION_ID = 3
        private const val ACTION_STOP = "com.company.deviceagent.STOP_SCREEN_SHARE"
        private const val EXTRA_CONSENT = "capture_consent"
        private const val EXTRA_INTERVAL = "frame_interval"
        private const val EXTRA_DURATION = "max_duration"

        var sessionId = 0L
            private set

        fun startIntent(context: Context, request: ScreenShareRequests.Request, consent: Intent) =
            Intent(context, ScreenShareService::class.java)
                .putExtra(ScreenShareRequests.EXTRA_ID, request.id)
                .putExtra(EXTRA_CONSENT, consent)
                .putExtra(EXTRA_INTERVAL, request.frameIntervalMs)
                .putExtra(EXTRA_DURATION, request.duration)
    }
}
