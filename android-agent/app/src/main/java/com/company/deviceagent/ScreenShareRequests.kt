package com.company.deviceagent

import android.app.Notification
import android.app.NotificationChannel
import android.app.NotificationManager
import android.app.PendingIntent
import android.content.Context
import android.content.Intent
import android.os.SystemClock
import org.json.JSONObject

/** State and notifications for screen-sharing requests, accessed on the main thread. */
object ScreenShareRequests {
    private const val NOTIFICATION_ID = 2
    const val CHANNEL = "screen_sharing"
    const val EXTRA_ID = "screen_session_id"

    data class Request(val id: Long, val requester: String, val deadline: Long, val frameIntervalMs: Int, val duration: Int)

    private var pending: Request? = null
    private var handledId = 0L

    fun update(context: Context, session: JSONObject?): Boolean {
        val id = session?.optLong("id") ?: 0
        val status = session?.optString("status")
        if (ScreenShareService.sessionId != 0L &&
            (ScreenShareService.sessionId != id || Store.effectiveLocked || !Store.enrolled ||
                Store.supportConsentVersion != Consent.VERSION)
        ) {
            context.stopService(Intent(context, ScreenShareService::class.java))
        }

        val nm = notificationManager(context)
        val remaining = session?.optInt("approval_seconds_remaining") ?: 0
        if (id <= 0 || (status != "requested" && status != "awaiting_consent") || remaining <= 0 ||
            Store.effectiveLocked || !Store.enrolled || Store.supportConsentVersion != Consent.VERSION ||
            !Api.isHttps(Store.serverUrl) || !canNotify(context)
        ) {
            pending = null
            nm.cancel(NOTIFICATION_ID)
            return false
        }
        if (id == handledId || pending?.id == id) return pending?.id == id

        val request = Request(
            id, session.optString("requested_by_name", "Administrator"),
            SystemClock.elapsedRealtime() + remaining * 1000L,
            session.optInt("frame_interval_ms", 2000).coerceAtLeast(500),
            session.optInt("max_duration", 900).coerceAtLeast(1)
        )
        pending = request
        val open = PendingIntent.getActivity(
            context, 0, Intent(context, ScreenShareActivity::class.java).putExtra(EXTRA_ID, id),
            PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE
        )
        nm.notify(
            NOTIFICATION_ID,
            Notification.Builder(context, CHANNEL)
                .setSmallIcon(android.R.drawable.ic_menu_view)
                .setContentTitle("Screen sharing requested")
                .setContentText("Open to review the request from ${request.requester}.")
                .setContentIntent(open)
                .setVisibility(Notification.VISIBILITY_PRIVATE)
                .setTimeoutAfter(remaining * 1000L)
                .build()
        )
        return true
    }

    fun find(id: Long): Request? = pending?.takeIf {
        it.id == id && SystemClock.elapsedRealtime() < it.deadline && Store.enrolled &&
            Store.supportConsentVersion == Consent.VERSION && !Store.effectiveLocked
    }

    fun complete(context: Context, id: Long): Request? {
        val request = find(id) ?: return null
        pending = null
        handledId = id
        notificationManager(context).cancel(NOTIFICATION_ID)
        return request
    }

    fun canNotify(context: Context): Boolean = notificationManager(context).let {
        it.areNotificationsEnabled() && it.getNotificationChannel(CHANNEL)?.importance != NotificationManager.IMPORTANCE_NONE
    }

    fun notificationManager(context: Context): NotificationManager =
        context.getSystemService(NotificationManager::class.java).apply {
            createNotificationChannel(NotificationChannel(CHANNEL, "Screen sharing", NotificationManager.IMPORTANCE_DEFAULT))
        }
}
