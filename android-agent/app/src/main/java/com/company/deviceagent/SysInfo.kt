package com.company.deviceagent

import android.app.ActivityManager
import android.content.Context
import android.content.Intent
import android.content.IntentFilter
import android.os.BatteryManager
import android.os.Build
import android.os.Environment
import android.os.StatFs
import org.json.JSONObject

/** Builds the exact heartbeat body the Windows agent sends (strings like "8.0 GB"). */
object SysInfo {
    fun build(c: Context): JSONObject {
        val bm = c.getSystemService(BatteryManager::class.java)
        val level = bm.getIntProperty(BatteryManager.BATTERY_PROPERTY_CAPACITY)
        val st = c.registerReceiver(null, IntentFilter(Intent.ACTION_BATTERY_CHANGED))
            ?.getIntExtra(BatteryManager.EXTRA_STATUS, -1)
        val status = when (st) {
            BatteryManager.BATTERY_STATUS_CHARGING -> "Charging"
            BatteryManager.BATTERY_STATUS_DISCHARGING -> "Discharging"
            BatteryManager.BATTERY_STATUS_FULL -> "Full"
            BatteryManager.BATTERY_STATUS_NOT_CHARGING -> "Not charging"
            else -> "Unknown"
        }
        val mi = ActivityManager.MemoryInfo()
        c.getSystemService(ActivityManager::class.java).getMemoryInfo(mi)
        val fs = StatFs(Environment.getDataDirectory().path)

        return JSONObject()
            .put("capabilities", JSONObject()
                .put("device_owner", DeviceOwnerSetup.isOwner(c))
                .put("remote_control", RustDeskHelper.isReady(c))
                .put("screen_capture_blocked", EnterpriseSecurity.screenCaptureBlocked(c))
                .put("screen_view", !EnterpriseSecurity.screenCaptureBlocked(c) && ScreenShareRequests.canNotify(c) && Api.isHttps(Store.serverUrl))
                .put("screen_view_requires_consent", true)
                .put("tamper_protection", if (DeviceOwnerSetup.isOwner(c)) "full" else "limited")
                .put("consent_valid", Store.consentValid)
                .put("extension_policy_enforced", false)
                .put("restart", DeviceOwnerSetup.isOwner(c))
                .put("usage_access_granted", UsageCollector.hasAccess(c))
                .put("shared_downloads_permission", DownloadWatcher.hasStoragePermission(c))
                .put("external_chrome_history_supported", false))
            .put("model", "${Build.MANUFACTURER} ${Build.MODEL}")
            .put("battery_level", if (level in 0..100) level else JSONObject.NULL)
            .put("battery_status", status)
            .put("ram_total", Fmt.gb(mi.totalMem))
            .put("ram_used", Fmt.gb(mi.totalMem - mi.availMem))
            .put("storage_total", Fmt.gb(fs.totalBytes))
            .put("storage_used", Fmt.gb(fs.totalBytes - fs.availableBytes))
            .put("os_name", "Android")
            .put("os_version", Build.VERSION.RELEASE)
            .put("locked_state", Store.adminLocked)
            .put("current_username", Store.deviceUser)
            .apply {
                if (Store.hasManagedEnrollment) {
                    put("android_management", ManagedProvisioning.snapshot(c))
                    put("inventory_refresh_supported", true)
                }
            }
    }
}
