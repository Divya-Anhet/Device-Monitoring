package com.company.deviceagent

import android.app.AppOpsManager
import android.app.usage.UsageEvents
import android.app.usage.UsageStatsManager
import android.content.Context
import android.os.Build
import android.os.Process
import android.util.Log
import java.util.UUID

/** app_focus sessions from UsageEvents (needs Usage Access). window_title is never collected on Android. */
object UsageCollector {
    private const val TAG = "DeviceAgent"

    @Suppress("DEPRECATION")
    fun hasAccess(c: Context): Boolean {
        val ops = c.getSystemService(AppOpsManager::class.java)
        val mode = if (Build.VERSION.SDK_INT >= 29)
            ops.unsafeCheckOpNoThrow(AppOpsManager.OPSTR_GET_USAGE_STATS, Process.myUid(), c.packageName)
        else ops.checkOpNoThrow(AppOpsManager.OPSTR_GET_USAGE_STATS, Process.myUid(), c.packageName)
        return mode == AppOpsManager.MODE_ALLOWED
    }

    @Suppress("DEPRECATION")
    fun collect(c: Context) {
        if (!hasAccess(c)) {
            Log.e(TAG, "UsageCollector: GET_USAGE_STATS permission NOT granted")
            return
        }
        val usm = c.getSystemService(UsageStatsManager::class.java)
        val now = System.currentTimeMillis()
        var from = Store.usageCursor
        if (from == 0L || now - from > 24 * 3600_000L) from = now - 5 * 60_000L

        val events = usm.queryEvents(from, now)
        val e = UsageEvents.Event()
        var pkg: String? = Store.openPkg.ifEmpty { null }
        var start = Store.openStart
        var scanned = 0
        var enqueued = 0

        while (events.hasNextEvent()) {
            events.getNextEvent(e)
            scanned++
            when (e.eventType) {
                UsageEvents.Event.MOVE_TO_FOREGROUND -> if (pkg != e.packageName) {
                    if (close(c, pkg, start, e.timeStamp)) enqueued++
                    pkg = e.packageName
                    start = e.timeStamp
                }
                UsageEvents.Event.MOVE_TO_BACKGROUND -> if (pkg == e.packageName) {
                    if (close(c, pkg, start, e.timeStamp)) enqueued++
                    pkg = null
                }
            }
        }

        // Flush a live slice if an app stays in the foreground across heartbeats so Current Activity updates promptly
        if (pkg != null && pkg != c.packageName && start > 0L && now - start >= 2_000L) {
            if (close(c, pkg, start, now)) enqueued++
            start = now
        }

        Store.openPkg = pkg ?: ""
        Store.openStart = start
        Store.usageCursor = now
        Log.i(TAG, "UsageCollector: scanned=$scanned enqueued=$enqueued openPkg=${pkg ?: "-"} queueSize=${ActivityQueue.size()}")
    }

    private fun close(c: Context, pkg: String?, start: Long, end: Long): Boolean {
        if (pkg == null || pkg == c.packageName || start <= 0L || end - start < 1000L) return false
        val label = try {
            c.packageManager.getApplicationLabel(c.packageManager.getApplicationInfo(pkg, 0)).toString()
        } catch (e: Exception) { pkg }
        Events.enqueue(
            "app_focus", start, end, ((end - start) / 1000).toInt(), label, pkg,
            UUID.nameUUIDFromBytes("$pkg|$start".toByteArray()).toString()
        )
        return true
    }
}
