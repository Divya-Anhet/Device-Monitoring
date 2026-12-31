package com.company.deviceagent

import android.content.Context
import android.os.Build
import android.os.UserManager
import android.util.Log
import org.json.JSONObject

internal fun applyUsbDataRestriction(
    disable: Boolean,
    supported: Boolean,
    setEnabled: (Boolean) -> Unit,
    isEnabled: () -> Boolean
): Pair<Boolean?, String?> {
    if (!supported) {
        return if (disable) null to "disable_usb_data:hardware_unsupported" else false to null
    }
    setEnabled(!disable)
    val observedDisabled = !isEnabled()
    return if (observedDisabled == disable) observedDisabled to null
    else observedDisabled to "disable_usb_data:state_mismatch"
}

internal object EnterpriseSecurity {
    private val restrictions = mapOf(
        "restrict_bluetooth_config" to UserManager.DISALLOW_CONFIG_BLUETOOTH,
        "restrict_wifi_config" to UserManager.DISALLOW_CONFIG_WIFI,
        "restrict_app_install" to UserManager.DISALLOW_INSTALL_APPS,
        "restrict_app_uninstall" to UserManager.DISALLOW_UNINSTALL_APPS
    )

    fun screenCaptureBlocked(c: Context): Boolean =
        runCatching { DeviceOwnerSetup.dpm(c).getScreenCaptureDisabled(null) }.getOrDefault(false)

    private fun policyIdentity() = Store.serverUrl + "|" + Store.deviceUid

    @Synchronized
    fun reconcileOffline(c: Context) {
        if (!Store.enrolled || !Store.hasManagedEnrollment || !DeviceOwnerSetup.isOwner(c) ||
            !DeviceOwnerSetup.isAdminActive(c)) return
        val snapshot = Store.appRestrictionSnapshot
        if (snapshot.isBlank()) return
        val policy = JSONObject(snapshot)
        if (policy.optString("identity") != policyIdentity()) return
        applyPackages(c, policy.getJSONArray("rules"), policy.getJSONObject("inventory"), mutableListOf())
    }

    @Synchronized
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
        val policyErrors = mutableListOf<String>()
        measure("disable_screen_capture") {
            manager.setScreenCaptureDisabled(admin, desired.getBoolean("disable_screen_capture"))
            manager.getScreenCaptureDisabled(null)
        }
        run {
            val disable = desired.getBoolean("disable_usb_data")
            val supported = Build.VERSION.SDK_INT >= Build.VERSION_CODES.S &&
                runCatching { manager.canUsbDataSignalingBeDisabled() }.getOrDefault(false)
            val outcome = runCatching {
                applyUsbDataRestriction(
                    disable = disable,
                    supported = supported,
                    setEnabled = { enabled ->
                        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.S) {
                            manager.setUsbDataSignalingEnabled(enabled)
                        }
                    },
                    isEnabled = {
                        Build.VERSION.SDK_INT >= Build.VERSION_CODES.S && manager.isUsbDataSignalingEnabled
                    }
                )
            }
            if (outcome.isFailure) {
                failed = true
                policyErrors.add("disable_usb_data:operation_failed")
                observed.put("disable_usb_data", JSONObject.NULL)
                Log.w("DeviceAgent", "Android policy disable_usb_data could not be verified: " + outcome.exceptionOrNull()?.javaClass?.simpleName)
            } else {
                val (value, error) = outcome.getOrThrow()
                observed.put("disable_usb_data", value ?: JSONObject.NULL)
                if (error != null) {
                    failed = true
                    policyErrors.add(error)
                }
            }
            Unit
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
        val appFailures = mutableListOf<String>()
        measure("application_rules_applied") {
            val rules = desired.getJSONArray("app_rules")
            val inventory = desired.optJSONObject("app_inventory_policy")
            val snapshot = if (inventory == null) "" else JSONObject().put("identity", policyIdentity())
                .put("rules", rules).put("inventory", inventory).toString()
            check(Store.saveAppRestrictionSnapshot(snapshot))
            applyPackages(c, rules, inventory, appFailures)
        }
        policyErrors.addAll(appFailures)
        observed.put("app_policy_errors", org.json.JSONArray(policyErrors.take(45)))
        return failed
    }

    @Suppress("DEPRECATION")
    private fun applyPackages(c: Context, rules: org.json.JSONArray, inventory: JSONObject?, failures: MutableList<String>): Boolean {
        val prefs = c.getSharedPreferences("dpc_policy_apps", Context.MODE_PRIVATE)
        val previous = JSONObject(prefs.getString("suspended", "{}") ?: "{}")
        val next = JSONObject()
        var applied = true
        val effective = (0 until rules.length()).map(rules::getJSONObject).associateBy {
            it.getString("package_id")
        }.toMutableMap()
        if (inventory != null) {
            val selected = inventory.getJSONArray("installed")
            val allow = mutableMapOf<String, String>()
            val approved = inventory.getJSONArray("approved")
            for (i in 0 until approved.length()) {
                val rule = approved.getJSONObject(i)
                allow[rule.getString("package")] = rule.getString("signer")
            }
            for (i in 0 until selected.length()) {
                val rule = selected.getJSONObject(i)
                val pkg = rule.getString("package")
                val reason = rule.getString("availability")
                if (reason != "ready") {
                    failures.add("$pkg:$reason")
                    continue
                }
                val signer = rule.getString("signer")
                if (inventory.getBoolean("suspend_installed")) {
                    effective[pkg] = JSONObject().put("package_id", pkg).put("signer_sha256", signer).put("suspend", true)
                } else allow[pkg] = signer
            }
            if (inventory.getBoolean("strict")) {
                effective.clear()
                for (info in c.packageManager.getInstalledPackages(EnterprisePackages.packageFlags())) {
                    val pkg = info.packageName
                    if (!EnterprisePackages.restrictableApp(c, pkg, info)) continue
                    val signer = EnterprisePackages.signerFingerprint(info)
                    if (signer == null) {
                        failures.add("$pkg:unsupported_signer")
                    } else if (allow[pkg] != signer) {
                        effective[pkg] = JSONObject().put("package_id", pkg).put("signer_sha256", signer).put("suspend", true)
                    }
                }
            }
        }
        for (rule in effective.values) {
            val pkg = rule.getString("package_id")
            val signer = rule.getString("signer_sha256")
            if (rule.getBoolean("suspend")) {
                val installed = EnterprisePackages.installed(c, pkg)
                val suspendedBefore = installed != null && EnterprisePackages.isSuspendedCompat(c, pkg) == true
                val ok = installed != null && EnterprisePackages.setSuspension(c, pkg, signer, true)
                if (ok && (!suspendedBefore || previous.has(pkg))) next.put(pkg, signer)
                if (!ok) failures.add("$pkg:" + when {
                    installed == null -> "application_missing"
                    !EnterprisePackages.signerMatches(installed, signer) -> "application_identity_changed"
                    else -> "restriction_unsupported"
                })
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
        return prefs.edit().putString("suspended", next.toString()).commit() && applied && failures.isEmpty()
    }
}

