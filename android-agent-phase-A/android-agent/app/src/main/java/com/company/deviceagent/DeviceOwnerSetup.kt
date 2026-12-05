package com.company.deviceagent

import android.Manifest
import android.app.admin.DevicePolicyManager
import android.content.ComponentName
import android.content.Context
import android.os.Build

object DeviceOwnerSetup {
    fun dpm(c: Context): DevicePolicyManager = c.getSystemService(DevicePolicyManager::class.java)
    fun admin(c: Context) = ComponentName(c, AdminReceiver::class.java)
    fun isOwner(c: Context) = dpm(c).isDeviceOwnerApp(c.packageName)

    /** Level-3 policies. Every call is best-effort: validate per OEM / Android version in the PoC. */
    fun apply(c: Context) {
        if (!isOwner(c)) return
        val d = dpm(c); val a = admin(c); val pkg = c.packageName
        runCatching { d.setLockTaskPackages(a, arrayOf(pkg)) }
        if (Build.VERSION.SDK_INT >= 28) runCatching {
            d.setLockTaskFeatures(a, DevicePolicyManager.LOCK_TASK_FEATURE_NONE)
        }
        runCatching { d.setUninstallBlocked(a, pkg, true) }          // employee cannot remove agent
        val perms = mutableListOf("android.permission.PACKAGE_USAGE_STATS")
        if (Build.VERSION.SDK_INT >= 33) perms += Manifest.permission.POST_NOTIFICATIONS
        perms.forEach {
            runCatching {
                d.setPermissionGrantState(a, pkg, it, DevicePolicyManager.PERMISSION_GRANT_STATE_GRANTED)
            }
        }
    }
}
