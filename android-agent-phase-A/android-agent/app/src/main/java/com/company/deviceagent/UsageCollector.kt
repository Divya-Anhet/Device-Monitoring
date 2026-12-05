package com.company.deviceagent

import android.app.AppOpsManager
import android.app.usage.UsageEvents
import android.app.usage.UsageStatsManager
import android.content.Context
import android.os.Build
import android.os.Process
import java.util.UUID

/** app_focus sessions from UsageEvents (needs Usage Access). window_title is never collected on Android. */
object UsageCollector {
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
        if (!hasAccess(c)) return
        val usm = c.getSystemService(UsageStatsManager::class.java)
        val now = System.currentTimeMillis()
        var from = Store.usageCursor
        if (from == 0L || now - from > 24 * 3600_000L) from = now - 5 * 60_000L

        val events = usm.queryEvents(from, now)
        val e = UsageEvents.Event()
        var pkg: String? = Store.openPkg.ifEmpty { null }
        var start = Store.openStart
        while (events.hasNextEvent()) {
            events.getNextEvent(e)
            when (e.eventType) {
                UsageEvents.Event.MOVE_TO_FOREGROUND -> if (pkg != e.packageName) {
                    close(c, pkg, start, e.timeStamp)
                    pkg = e.packageName; start = e.timeStamp
                }
                UsageEvents.Event.MOVE_TO_BACKGROUND -> if (pkg == e.packageName) {
                    close(c, pkg, start, e.timeStamp); pkg = null
                }
            }
        }
        Store.openPkg = pkg ?: ""; Store.openStart = start; Store.usageCursor = now
    }

    private fun close(c: Context, pkg: String?, start: Long, end: Long) {
        if (pkg == null || pkg == c.packageName || end - start < 1000) return
        val label = try {
            c.packageManager.getApplicationLabel(c.packageManager.getApplicationInfo(pkg, 0)).toString()
        } catch (e: Exception) { pkg }
        Events.enqueue(
            "app_focus", start, end, ((end - start) / 1000).toInt(), label, pkg,
            UUID.nameUUIDFromBytes("$pkg|$start".toByteArray()).toString()
        )
    }
}
