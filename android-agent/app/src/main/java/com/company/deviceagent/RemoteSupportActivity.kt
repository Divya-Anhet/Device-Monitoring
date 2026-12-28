package com.company.deviceagent

import android.app.Activity
import android.app.Notification
import android.app.NotificationChannel
import android.app.NotificationManager
import android.app.PendingIntent
import android.content.Context
import android.content.Intent
import android.os.Bundle
import android.os.SystemClock
import android.widget.Toast
import org.json.JSONObject

class RemoteSupportActivity : Activity() {
    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        val id = intent.getLongExtra(EXTRA_ID, 0)
        val invite = pending?.takeIf { it.id == id && it.deadline > SystemClock.elapsedRealtime() }
        if (invite == null || Store.effectiveLocked || !canReceive(this)) {
            finish()
            return
        }
        setContentView(Ui.root(this).apply {
            addView(Ui.text(this@RemoteSupportActivity, "Remote support request", 24f))
            addView(Ui.text(this@RemoteSupportActivity,
                "${invite.requester} wants to help control this device through RustDesk. " +
                    "You will also need to accept the incoming connection in RustDesk. You can stop it there."
            ))
            val buttons = listOf(true, false).map { approved ->
                Ui.button(this@RemoteSupportActivity, if (approved) "Approve request" else "Deny") {}
            }
            for ((index, button) in buttons.withIndex()) {
                button.setOnClickListener {
                    if (pending?.id != id || invite.deadline <= SystemClock.elapsedRealtime() ||
                        Store.effectiveLocked || !canReceive(this@RemoteSupportActivity)) {
                        finish()
                        return@setOnClickListener
                    }
                    buttons.forEach { it.isEnabled = false }
                    Thread {
                        val response = runCatching { Api.respondToRemoteSupport(id, index == 0) }.getOrNull()
                        runOnUiThread {
                            if (isFinishing || isDestroyed) return@runOnUiThread
                            if (response?.ok != true) {
                                if (response?.code in listOf(401, 403, 404, 409, 422)) {
                                    clearInvitation(this@RemoteSupportActivity, id)
                                    Toast.makeText(this@RemoteSupportActivity, "This support request is no longer available.", Toast.LENGTH_LONG).show()
                                    finish()
                                } else {
                                    Toast.makeText(this@RemoteSupportActivity, "Could not send your response. Try again.", Toast.LENGTH_LONG).show()
                                    buttons.forEach { it.isEnabled = true }
                                }
                                return@runOnUiThread
                            }
                            clearInvitation(this@RemoteSupportActivity, id)
                            if (index == 0 && response.json?.optString("status") == "approved" && !Store.effectiveLocked) {
                                val launched = runCatching {
                                    val rustDesk = packageManager.getLaunchIntentForPackage(RUSTDESK_PACKAGE)
                                    if (rustDesk != null) startActivity(rustDesk)
                                    rustDesk != null
                                }.getOrDefault(false)
                                if (!launched) Toast.makeText(this@RemoteSupportActivity, "Open RustDesk to accept the incoming connection.", Toast.LENGTH_LONG).show()
                            }
                            finish()
                        }
                    }.start()
                }
                addView(button)
            }
        })
    }

    companion object {
        private const val RUSTDESK_PACKAGE = "com.carriez.flutter_hbb"
        private const val CHANNEL = "remote_support"
        private const val NOTIFICATION_ID = 8
        private const val EXTRA_ID = "remote_support_id"
        private data class Invitation(val id: Long, val requester: String, val deadline: Long)
        private var pending: Invitation? = null
        private var lastClosedId: Long? = null

        private fun clearInvitation(context: Context, id: Long) {
            lastClosedId = id
            if (pending?.id == id) {
                pending = null
                notificationManager(context).cancel(NOTIFICATION_ID)
            }
        }

        fun canReceive(context: Context): Boolean {
            if (!Store.enrolled || !Api.isHttps(Store.serverUrl) ||
                context.packageManager.getLaunchIntentForPackage(RUSTDESK_PACKAGE) == null) return false
            val manager = notificationManager(context)
            return manager.areNotificationsEnabled() &&
                manager.getNotificationChannel(CHANNEL)?.importance != NotificationManager.IMPORTANCE_NONE
        }

        fun update(context: Context, request: JSONObject?) {
            val manager = notificationManager(context)
            val id = request?.optLong("id") ?: 0
            val seconds = request?.optInt("seconds_remaining") ?: 0
            if (id <= 0 || seconds <= 0 || Store.effectiveLocked || !canReceive(context)) {
                pending = null
                manager.cancel(NOTIFICATION_ID)
                return
            }
            if (pending?.id == id || lastClosedId == id) return
            pending = Invitation(id, request?.optString("requested_by_name", "Administrator") ?: "Administrator",
                SystemClock.elapsedRealtime() + seconds * 1000L)
            val open = PendingIntent.getActivity(
                context, 0, Intent(context, RemoteSupportActivity::class.java)
                    .setData(android.net.Uri.parse("deviceagent://remote-support/$id")).putExtra(EXTRA_ID, id),
                PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE
            )
            manager.notify(NOTIFICATION_ID, Notification.Builder(context, CHANNEL)
                .setSmallIcon(android.R.drawable.ic_menu_help)
                .setContentTitle("Remote support requested")
                .setContentText("Tap to approve or deny this RustDesk request.")
                .setContentIntent(open)
                .addAction(Notification.Action.Builder(null, "Review request", open).build())
                .setVisibility(Notification.VISIBILITY_PRIVATE)
                .setTimeoutAfter(seconds * 1000L)
                .build())
        }

        private fun notificationManager(context: Context): NotificationManager =
            context.getSystemService(NotificationManager::class.java).apply {
                createNotificationChannel(NotificationChannel(CHANNEL, "Remote support", NotificationManager.IMPORTANCE_HIGH))
            }
    }
}
