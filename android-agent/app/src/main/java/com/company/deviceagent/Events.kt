package com.company.deviceagent

import android.os.SystemClock
import org.json.JSONObject
import java.util.UUID

/** Android -> existing activity types: login/logout/lock/unlock/app_focus/idle_start/idle_end. */
object Events {
    fun enqueue(
        type: String, start: Long = System.currentTimeMillis(), end: Long? = null, durSec: Int? = null,
        appName: String? = null, process: String? = null, id: String? = null
    ) {
        val o = JSONObject()
            .put("client_event_id", id ?: UUID.randomUUID().toString())
            .put("type", type)
            .put("windows_username", Store.deviceUser)   // legacy column name; holds device user on Android
            .put("started_at", Fmt.iso(start))
        end?.let { o.put("ended_at", Fmt.iso(it)) }
        durSec?.let { o.put("duration_seconds", it) }
        appName?.let { o.put("app_name", it) }
        process?.let { o.put("process_name", it) }
        ActivityQueue.add(o)
    }

    /** login = device boot. Deterministic id per boot so service restarts never duplicate it. */
    fun login(c: android.content.Context) {
        val boot = android.provider.Settings.Global.getInt(c.contentResolver, "boot_count", 0)
        val bootAt = System.currentTimeMillis() - SystemClock.elapsedRealtime()
        enqueue("login", bootAt, id = UUID.nameUUIDFromBytes("login|${Store.deviceUid}|$boot".toByteArray()).toString())
    }
}
