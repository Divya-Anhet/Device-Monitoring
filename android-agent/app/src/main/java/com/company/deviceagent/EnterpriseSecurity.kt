package com.company.deviceagent

import android.content.Context
import android.os.Build
import android.os.UserManager
import android.util.Log
import org.json.JSONObject

internal object EnterpriseSecurity {
    private val restrictions = mapOf(
        "restrict_bluetooth_config" to UserManager.DISALLOW_CONFIG_BLUETOOTH,
        "restrict_wifi_config" to UserManager.DISALLOW_CONFIG_WIFI,
        "restrict_app_install" to UserManager.DISALLOW_INSTALL_APPS,
        "restrict_app_uninstall" to UserManager.DISALLOW_UNINSTALL_APPS
    )

    fun screenCaptureBlocked(c: Context): Boolean =
        runCatching { DeviceOwnerSetup.dpm(c).getScreenCaptureDisabled(null) }.getOrDefault(false)

    fun apply(c: Context, desired: JSONObject, observed: JSONObject): Boolean {
        if (!desired.has("disable_screen_capture")) return false
        val manager = DeviceOwnerSetup.dpm(c)
        val admin = DeviceOwnerSetup.admin(c)
        val users = c.getSystemService(UserManager::class.java)
        var failed = false
        fun measure(key: String, operation: () -> Any) {
            val result = runCatching(operation)
            result.exceptionOrNull()?.let { error ->
                failed = true
                Log.w("DeviceAgent", "Android policy $key could not be verified: " + error.javaClass.simpleName)
            }
            observed.put(key, result.getOrNull() ?: JSONObject.NULL)
        }
        measure("disable_screen_capture") {
            manager.setScreenCaptureDisabled(admin, desired.getBoolean("disable_screen_capture"))
            manager.getScreenCaptureDisabled(null)
        }
        measure("disable_usb_data") {
            val disable = desired.getBoolean("disable_usb_data")
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.S && manager.canUsbDataSignalingBeDisabled()) {
                manager.setUsbDataSignalingEnabled(!disable)
                !manager.isUsbDataSignalingEnabled
            } else {
                check(!disable)
                false
            }
        }
        for ((field, restriction) in restrictions) {
            measure(field) {
                if (desired.getBoolean(field)) manager.addUserRestriction(admin, restriction)
                else manager.clearUserRestriction(admin, restriction)
                users.hasUserRestriction(restriction)
            }
        }
        measure("password_complexity") {
            val level = desired.getInt("password_complexity")
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.S) {
                if (manager.requiredPasswordComplexity != level) manager.requiredPasswordComplexity = level
                val configured = manager.requiredPasswordComplexity
                if (level != 0) {
                    val actual = runCatching { manager.passwordComplexity }.getOrNull()
                    if (actual == null || actual < level) failed = true
                }
                configured
            } else {
                check(level == 0)
                0
            }
        }
        if (desired.has("max_screen_lock_seconds")) {
            measure("max_screen_lock_seconds") {
                val duration = desired.getLong("max_screen_lock_seconds") * 1000
                manager.setMaximumTimeToLock(admin, duration)
                manager.getMaximumTimeToLock(null) / 1000
            }
        }
        measure("application_rules_applied") { applyPackages(c, desired.getJSONArray("app_rules")) }
        return failed
    }

    private fun applyPackages(c: Context, rules: org.json.JSONArray): Boolean {
        val prefs = c.getSharedPreferences("dpc_policy_apps", Context.MODE_PRIVATE)
        val previous = JSONObject(prefs.getString("suspended", "{}") ?: "{}")
        val next = JSONObject()
        var applied = true
        for (i in 0 until rules.length()) {
            val rule = rules.getJSONObject(i)
            val pkg = rule.getString("package_id")
            val signer = rule.getString("signer_sha256")
            if (rule.getBoolean("suspend")) {
                val ok = EnterprisePackages.setSuspension(c, pkg, signer, true)
                if (ok) next.put(pkg, signer)
                applied = applied && ok
            } else {
                applied = EnterprisePackages.setSuspension(c, pkg, signer, false) && applied
            }
        }
        for (pkg in previous.keys()) {
            if (!next.has(pkg)) {
                val signer = previous.getString(pkg)
                if (!EnterprisePackages.setSuspension(c, pkg, signer, false)) {
                    applied = false
                    next.put(pkg, signer)
                }
            }
        }
        return prefs.edit().putString("suspended", next.toString()).commit() && applied
    }
}

