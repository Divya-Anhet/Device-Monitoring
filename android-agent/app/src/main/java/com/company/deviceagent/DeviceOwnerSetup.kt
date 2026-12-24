package com.company.deviceagent

import android.Manifest
import android.app.admin.DevicePolicyManager
import android.content.ComponentName
import android.content.Context
import android.os.Build
import android.os.UserManager
import android.util.Log

object DeviceOwnerSetup {
    private const val TAG = "DeviceAgent"

    fun dpm(c: Context): DevicePolicyManager = c.getSystemService(DevicePolicyManager::class.java)
    fun admin(c: Context) = ComponentName(c, AdminReceiver::class.java)
    fun isOwner(c: Context): Boolean = dpm(c).isDeviceOwnerApp(c.packageName)
    fun isAdminActive(c: Context): Boolean = dpm(c).isAdminActive(admin(c))

    fun lockNow(c: Context): Boolean {
        if (!isAdminActive(c)) return false
        return try {
            dpm(c).lockNow()
            Log.i(TAG, "DevicePolicyManager.lockNow() executed")
            true
        } catch (e: Exception) {
            Log.e(TAG, "DevicePolicyManager.lockNow() failed: ${e.message}", e)
            false
        }
    }

    fun applyLockPolicies(c: Context, locked: Boolean) {
        if (!isOwner(c)) return
        val d = dpm(c)
        val a = admin(c)
        if (locked) {
            runCatching { d.setLockTaskPackages(a, arrayOf(c.packageName)) }
        }
        if (Build.VERSION.SDK_INT >= 28) {
            runCatching { d.setStatusBarDisabled(a, locked) }
                .onFailure { Log.e(TAG, "setStatusBarDisabled($locked) failed: ${it.message}") }
            runCatching { d.setKeyguardDisabled(a, locked) }
                .onFailure { Log.e(TAG, "setKeyguardDisabled($locked) failed: ${it.message}") }
        }
    }

    /**
     * Level-3 policies. Every call is best-effort: validate per OEM / Android version in the PoC.
     *
     * Production upgrade note: Integrate full Android Enterprise DPC management (zero-touch / Managed
     * Google Play EMM, FRP policies, and hardware-backed keyguard tokens) so real remote unlock and
     * lock enforcement work at the OS level across all OEM ROMs.
     * TODO: Validate real remote OS keyguard unlock flow under full Android Enterprise Device Owner.
     */
    fun apply(c: Context) {
        // Provisioning foundation uses the existing admin receiver without applying legacy hardening.
        if (!Store.enrolled || Store.hasManagedEnrollment || !isOwner(c)) return
        val d = dpm(c); val a = admin(c); val pkg = c.packageName
        runCatching { d.setLockTaskPackages(a, arrayOf(pkg)) }
        if (Build.VERSION.SDK_INT >= 28) runCatching {
            d.setLockTaskFeatures(a, DevicePolicyManager.LOCK_TASK_FEATURE_NONE)
        }
        runCatching { d.setUninstallBlocked(a, pkg, true) }          // employee cannot remove agent
        runCatching { d.setUninstallBlocked(a, RustDeskHelper.RUSTDESK_PACKAGE, true) }

        val restrictions = mutableListOf(
            UserManager.DISALLOW_APPS_CONTROL,
            UserManager.DISALLOW_UNINSTALL_APPS
        )
        if (!BuildConfig.DEBUG) {
            restrictions += UserManager.DISALLOW_FACTORY_RESET
            restrictions += UserManager.DISALLOW_SAFE_BOOT
            restrictions += UserManager.DISALLOW_DEBUGGING_FEATURES
        }
        restrictions.forEach { r ->
            runCatching { d.addUserRestriction(a, r) }
                .onFailure { Log.w(TAG, "addUserRestriction($r) failed: ${it.message}") }
        }

        val perms = mutableListOf("android.permission.PACKAGE_USAGE_STATS")
        if (Build.VERSION.SDK_INT >= 33) perms += Manifest.permission.POST_NOTIFICATIONS
        perms.forEach {
            runCatching {
                d.setPermissionGrantState(a, pkg, it, DevicePolicyManager.PERMISSION_GRANT_STATE_GRANTED)
            }
        }
    }

    fun grantLocationPermissions(c: Context) {
        if (!isOwner(c)) return
        val d = dpm(c); val a = admin(c); val pkg = c.packageName
        listOf(
            Manifest.permission.ACCESS_FINE_LOCATION,
            Manifest.permission.ACCESS_COARSE_LOCATION
        ).forEach { perm ->
            runCatching {
                d.setPermissionGrantState(a, pkg, perm, DevicePolicyManager.PERMISSION_GRANT_STATE_GRANTED)
            }
        }
    }
}
