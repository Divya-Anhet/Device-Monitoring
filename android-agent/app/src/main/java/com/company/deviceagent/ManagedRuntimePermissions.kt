package com.company.deviceagent

import android.app.admin.DevicePolicyManager
import android.content.Context
import android.content.pm.PackageManager
import android.os.Build
import org.json.JSONArray
import org.json.JSONObject

internal interface RuntimePermissionAccess {
    fun setPermissionGrantState(pkg: String, permission: String, state: Int): Boolean
    fun getPermissionGrantState(pkg: String, permission: String): Int
    fun isPermissionGranted(pkg: String, permission: String): Boolean
    fun sleepMs(ms: Long) = Thread.sleep(ms)
}

internal fun applyAndVerifyPermissionGrant(
    pkg: String,
    permission: String,
    desired: Int,
    state: String,
    access: RuntimePermissionAccess,
    maxReadbackAttempts: Int = 5,
    retryDelayMs: Long = 120L
): String? {
    if (!access.setPermissionGrantState(pkg, permission, desired)) return "rejected"
    val attempts = maxReadbackAttempts.coerceAtLeast(1)
    var policyMatches = false
    var effectiveMatches = false
    for (attempt in 0 until attempts) {
        policyMatches = access.getPermissionGrantState(pkg, permission) == desired
        effectiveMatches = state == "default" ||
            access.isPermissionGranted(pkg, permission) == (state == "grant")
        if (policyMatches && effectiveMatches) return null
        if (attempt + 1 < attempts && retryDelayMs > 0L) {
            access.sleepMs(retryDelayMs)
        }
    }
    return when {
        state == "default" -> "policy_state_mismatch"
        effectiveMatches && !policyMatches -> "policy_control_unverified"
        policyMatches && !effectiveMatches -> "effective_state_mismatch"
        else -> "state_mismatch"
    }
}

internal object ManagedRuntimePermissions {
    private const val JOURNAL = "managed_runtime_permissions"
    private val sensors = setOf("CAMERA", "RECORD_AUDIO", "ACCESS_COARSE_LOCATION", "ACCESS_FINE_LOCATION")

    fun apply(context: Context, desired: JSONArray, revokedPackages: Set<String> = emptySet()): List<String> {
        val prefs = context.getSharedPreferences(JOURNAL, Context.MODE_PRIVATE)
        val previous = JSONObject(prefs.getString("grants", "{}") ?: "{}")
        val next = JSONObject()
        val failures = mutableListOf<String>()
        val active = mutableSetOf<String>()
        val staged = JSONObject(previous.toString())
        for (i in 0 until desired.length()) {
            val rule = desired.getJSONObject(i)
            if (rule.getString("state") != "default") {
                staged.put(rule.getString("package")+":"+rule.getString("permission"), rule)
            }
        }
        if (!prefs.edit().putString("grants", staged.toString()).commit()) return listOf("permission_state_persist_failed")
        val ordered = (0 until desired.length()).map(desired::getJSONObject).sortedBy { rule ->
            when (rule.getString("permission")) {
                "ACCESS_FINE_LOCATION" -> if (rule.getString("state") == "deny") 0 else 2
                else -> 1
            }
        }
        for (rule in ordered) {
            val pkg = rule.getString("package")
            val permission = rule.getString("permission")
            val state = rule.getString("state")
            val key = "$pkg:$permission"
            active.add(key)
            val error = applyOne(context, pkg, permission, rule.optString("signer"), rule.getInt("min_sdk"), state)
            if (error == null && state != "default") next.put(key, rule)
            if (error != null) {
                failures.add("$permission:$error")
                staged.optJSONObject(key)?.let { next.put(key, it) }
            }
        }
        for (key in previous.keys()) {
            if (key in active) continue
            val item = previous.getJSONObject(key)
            val pkg = item.getString("package")
            if (EnterprisePackages.installed(context, pkg) == null) continue
            val permission = item.getString("permission")
            val revoke = if (pkg in revokedPackages && item.optString("state") == "grant") {
                applyOne(context, pkg, permission, item.optString("signer"), item.getInt("min_sdk"), "deny")
            } else null
            val error = revoke ?: applyOne(context, pkg, permission, item.optString("signer"), item.getInt("min_sdk"), "default")
            if (error != null) {
                next.put(key, item)
                failures.add("$permission:rollback_$error")
            }
        }
        if (!prefs.edit().putString("grants", next.toString()).commit()) failures.add("permission_state_persist_failed")
        return failures
    }

    @Suppress("DEPRECATION")
    private fun applyOne(c: Context, pkg: String, name: String, signer: String, min: Int, state: String): String? {
        if (Build.VERSION.SDK_INT < min || !name.matches(Regex("^[A-Z_]+$"))) return "unsupported_api"
        val target = EnterprisePackages.verifiedManagedTarget(c, pkg, signer) ?: return "missing_or_unapproved"
        val permission = "android.permission.$name"
        val devicePolicies = DeviceOwnerSetup.dpm(c)
        val component = DeviceOwnerSetup.admin(c)
        if (target.applicationInfo?.targetSdkVersion?.let { it < 23 || (name == "POST_NOTIFICATIONS" && it < 33) } != false) {
            return "unsupported_target"
        }
        val info = runCatching { c.packageManager.getPermissionInfo(permission, 0) }.getOrNull()
        val protection = if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.P) info?.protection else info?.protectionLevel
        if (protection != android.content.pm.PermissionInfo.PROTECTION_DANGEROUS) return "not_runtime_permission"
        val requested = runCatching { c.packageManager.getPackageInfo(pkg, PackageManager.GET_PERMISSIONS).requestedPermissions }.getOrNull()
        if (requested?.contains(permission) != true) return "not_declared"
        if (state == "grant" && name in sensors && Build.VERSION.SDK_INT >= Build.VERSION_CODES.S && !devicePolicies.canAdminGrantSensorsPermissions()) {
            return "sensor_grant_unavailable"
        }
        if (state == "grant" && name == "CAMERA" && devicePolicies.getCameraDisabled(null)) return "device_camera_disabled"
        val desired = when (state) {
            "grant" -> DevicePolicyManager.PERMISSION_GRANT_STATE_GRANTED
            "deny" -> DevicePolicyManager.PERMISSION_GRANT_STATE_DENIED
            "default" -> DevicePolicyManager.PERMISSION_GRANT_STATE_DEFAULT
            else -> return "invalid_state"
        }
        return try {
            applyAndVerifyPermissionGrant(
                pkg = pkg,
                permission = permission,
                desired = desired,
                state = state,
                access = object : RuntimePermissionAccess {
                    override fun setPermissionGrantState(pkg: String, permission: String, state: Int): Boolean =
                        devicePolicies.setPermissionGrantState(component, pkg, permission, state)

                    override fun getPermissionGrantState(pkg: String, permission: String): Int =
                        devicePolicies.getPermissionGrantState(component, pkg, permission)

                    override fun isPermissionGranted(pkg: String, permission: String): Boolean =
                        c.packageManager.checkPermission(permission, pkg) == PackageManager.PERMISSION_GRANTED
                }
            )
        } catch (_: SecurityException) {
            "platform_security"
        } catch (_: IllegalArgumentException) {
            "platform_unsupported"
        }
    }
}

