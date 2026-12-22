package com.company.deviceagent

import android.content.BroadcastReceiver
import android.content.Context
import android.content.Intent
import android.content.IntentFilter
import org.json.JSONObject
import java.util.UUID

/**
 * Pure-Kotlin state machine tracking Android screen-on time and unlock events.
 * Android has no true idle time, so screen-on intervals are reported as screen-on time.
 */
class ScreenTimeTracker {
    var screenOnSinceMs: Long? = null
        private set
    var unlocked: Boolean = false
        private set

    data class ScreenSession(val startedAtMs: Long, val endedAtMs: Long, val durationSeconds: Long)

    fun onScreenOn(nowMs: Long) {
        if (screenOnSinceMs == null) {
            screenOnSinceMs = nowMs
        }
    }

    fun onUserPresent(nowMs: Long): Boolean {
        if (screenOnSinceMs == null) {
            screenOnSinceMs = nowMs
        }
        val changed = !unlocked
        unlocked = true
        return changed
    }

    fun onScreenOff(nowMs: Long): ScreenSession? {
        unlocked = false
        val start = screenOnSinceMs ?: return null
        screenOnSinceMs = null
        val durationSec = ((nowMs - start) / 1000L).coerceAtLeast(1L)
        return ScreenSession(start, nowMs, durationSec)
    }
}

object ScreenTimeCollector {
    val tracker = ScreenTimeTracker()
    private var receiver: BroadcastReceiver? = null

    fun register(c: Context) {
        if (receiver != null) return
        val filter = IntentFilter().apply {
            addAction(Intent.ACTION_SCREEN_ON)
            addAction(Intent.ACTION_SCREEN_OFF)
            addAction(Intent.ACTION_USER_PRESENT)
        }
        val r = object : BroadcastReceiver() {
            override fun onReceive(context: Context, intent: Intent) {
                val now = System.currentTimeMillis()
                when (intent.action) {
                    Intent.ACTION_SCREEN_ON -> tracker.onScreenOn(now)
                    Intent.ACTION_USER_PRESENT -> {
                        if (tracker.onUserPresent(now)) {
                            Events.enqueue("unlock")
                        }
                    }
                    Intent.ACTION_SCREEN_OFF -> {
                        val session = tracker.onScreenOff(now)
                        if (session != null) {
                            ActivityQueue.add(
                                JSONObject()
                                    .put("client_event_id", UUID.randomUUID().toString())
                                    .put("type", "app_focus")
                                    .put("windows_username", Store.deviceUser)
                                    .put("app_name", "Screen On")
                                    .put("process_name", "android.screen")
                                    .put("window_title", "Screen-on time (Android has no true idle time)")
                                    .put("started_at", Fmt.iso(session.startedAtMs))
                                    .put("ended_at", Fmt.iso(session.endedAtMs))
                                    .put("duration_seconds", session.durationSeconds)
                            )
                        }
                        Events.enqueue("lock")
                    }
                }
            }
        }
        receiver = r
        c.applicationContext.registerReceiver(r, filter)
    }

    fun unregister(c: Context) {
        receiver?.let { runCatching { c.applicationContext.unregisterReceiver(it) } }
        receiver = null
    }
}
