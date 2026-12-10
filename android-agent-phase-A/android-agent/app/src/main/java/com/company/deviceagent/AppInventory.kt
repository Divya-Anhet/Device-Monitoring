package com.company.deviceagent

import android.content.Context
import android.content.pm.ApplicationInfo
import org.json.JSONArray
import org.json.JSONObject
import java.io.File

object AppInventory {
    /** name=label, version=versionName, publisher=package id (more useful than vendor on Android). */
    @Suppress("DEPRECATION")
    fun collect(c: Context): JSONArray {
        val pm = c.packageManager
        val arr = JSONArray()
        for (pi in pm.getInstalledPackages(0)) {
            val ai = pi.applicationInfo ?: continue
            val isSystem = ai.flags and ApplicationInfo.FLAG_SYSTEM != 0 &&
                ai.flags and ApplicationInfo.FLAG_UPDATED_SYSTEM_APP == 0
            if (isSystem && pm.getLaunchIntentForPackage(pi.packageName) == null) continue
            arr.put(
                JSONObject()
                    .put("name", pm.getApplicationLabel(ai).toString())
                    .put("version", pi.versionName ?: "")
                    .put("publisher", pi.packageName)
                    .put("installed_at", Fmt.date(pi.firstInstallTime))
                    .put("size", sizeLabel(File(ai.sourceDir).length()))
            )
        }
        return arr
    }

    private fun sizeLabel(b: Long) = if (b >= 1024L * 1024 * 1024) Fmt.gb(b) else "%.0f MB".format(b / 1024.0 / 1024.0)
}
