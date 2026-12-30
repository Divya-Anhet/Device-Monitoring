package com.company.deviceagent

import android.content.Context
import android.content.pm.ApplicationInfo
import android.os.Build
import org.json.JSONArray
import org.json.JSONObject
import java.io.File
import java.time.Instant
import java.time.ZoneOffset

object AppInventory {
    /** name=label, version=versionName, publisher=package id (more useful than vendor on Android). */
    @Suppress("DEPRECATION")
    fun collect(c: Context): JSONArray {
        val pm = c.packageManager
        val arr = JSONArray()
        val includeKiosk = android.os.Build.VERSION.SDK_INT >= 31 &&
            DeviceOwnerSetup.isOwner(c) && DeviceOwnerSetup.isAdminActive(c)
        for (pi in pm.getInstalledPackages(0)) {
            val ai = pi.applicationInfo ?: continue
            val isSystem = ai.flags and ApplicationInfo.FLAG_SYSTEM != 0 &&
                ai.flags and ApplicationInfo.FLAG_UPDATED_SYSTEM_APP == 0
            val launchable = pm.getLaunchIntentForPackage(pi.packageName) != null
            if (isSystem && !launchable) continue
            val name = field(pm.getApplicationLabel(ai).toString(), 255) ?: pi.packageName
            val installedAt = pi.firstInstallTime.takeIf { it > 0 }?.let {
                Instant.ofEpochMilli(it).atOffset(ZoneOffset.UTC).toLocalDate()
            }?.takeIf { it.year in 1000..9999 }
            val apkSize = ai.sourceDir?.let { File(it).length() }?.takeIf { it > 0 }
            val versionCode = if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.P) {
                pi.longVersionCode
            } else {
                @Suppress("DEPRECATION")
                pi.versionCode.toLong()
            }
            arr.put(
                JSONObject()
                    .put("name", name)
                    .put("package_id", field(pi.packageName, 191) ?: JSONObject.NULL)
                    .put("version_code", versionCode)
                    .put("version", field(pi.versionName, 100) ?: JSONObject.NULL)
                    .put("publisher", field(pi.packageName, 255) ?: JSONObject.NULL)
                    .put("installed_at", installedAt?.toString() ?: JSONObject.NULL)
                    .put("size", apkSize?.let(::sizeLabel) ?: JSONObject.NULL)
                    .apply {
                        if (includeKiosk) {
                            val identity = runCatching { KioskInventory.describe(c, pi, launchable) }.getOrNull()
                            if (identity != null) put("kiosk_identity", identity)
                        }
                    }
            )
        }
        return arr
    }

    private fun field(value: String?, maxLength: Int): String? =
        value?.trim()?.take(maxLength)?.trimEnd { Character.isHighSurrogate(it) || it.isWhitespace() }
            ?.takeIf { it.isNotEmpty() }

    private fun sizeLabel(b: Long) = if (b >= 1024L * 1024 * 1024) Fmt.gb(b) else "%.0f MB".format(b / 1024.0 / 1024.0)
}
