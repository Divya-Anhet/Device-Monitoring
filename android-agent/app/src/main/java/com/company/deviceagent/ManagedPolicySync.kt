package com.company.deviceagent

import android.content.Context
import android.os.Build
import android.os.UserManager
import org.json.JSONObject

internal data class PolicyRestrictions(val disableCamera: Boolean, val blockUnknownSources: Boolean)

internal data class PolicyObservation(
    val disableCamera: Boolean?,
    val blockUnknownSources: Boolean?,
    val operationFailed: Boolean
)

internal interface PolicyRestrictionAccess {
    fun setCameraDisabled(value: Boolean)
    fun setUnknownSourcesBlocked(value: Boolean)
    fun isCameraDisabled(): Boolean
    fun isUnknownSourcesBlocked(): Boolean
}

internal fun applyPolicyRestrictions(desired: PolicyRestrictions, access: PolicyRestrictionAccess): PolicyObservation {
    val camera = runCatching {
        access.setCameraDisabled(desired.disableCamera)
        access.isCameraDisabled()
    }
    val sources = runCatching {
        access.setUnknownSourcesBlocked(desired.blockUnknownSources)
        access.isUnknownSourcesBlocked()
    }
    return PolicyObservation(camera.getOrNull(), sources.getOrNull(), camera.isFailure || sources.isFailure)
}

internal object ManagedPolicySync {
    fun checkIn(context: Context) {
        if (!Store.hasManagedEnrollment || Build.VERSION.SDK_INT < Build.VERSION_CODES.S ||
            !DeviceOwnerSetup.isOwner(context) || !DeviceOwnerSetup.isAdminActive(context)
        ) return

        ManagedKiosk.check(context)
        val token = Store.deviceToken
        ManagedKiosk.pendingExit(context)?.let { (version, reason) ->
            if (Api.reportKioskExit(version, reason).ok) ManagedKiosk.exitReported(context, version)
        }
        val download = Api.syncAndroidPolicy()
        if (!download.ok || token != Store.deviceToken ||
            !DeviceOwnerSetup.isOwner(context) || !DeviceOwnerSetup.isAdminActive(context)
        ) return
        val kioskAuthorization = download.json?.optJSONObject("kiosk_authorization")
        val command = download.json?.optJSONObject("command")
        if (command == null) {
            ManagedKiosk.renewal(context, kioskAuthorization)
            return
        }
        val settings = command.getJSONObject("settings")
        val desired = PolicyRestrictions(
            disableCamera = settings.getBoolean("disable_camera"),
            blockUnknownSources = settings.getBoolean("block_unknown_sources")
        )
        val dpm = DeviceOwnerSetup.dpm(context)
        val component = DeviceOwnerSetup.admin(context)
        val users = context.getSystemService(UserManager::class.java)
        val observed = applyPolicyRestrictions(desired, object : PolicyRestrictionAccess {
            override fun setCameraDisabled(value: Boolean) {
                dpm.setCameraDisabled(component, value)
            }

            override fun setUnknownSourcesBlocked(value: Boolean) {
                val key = UserManager.DISALLOW_INSTALL_UNKNOWN_SOURCES
                if (dpm.getUserRestrictions(component).getBoolean(key) == value) return
                if (value) dpm.addUserRestriction(component, key) else dpm.clearUserRestriction(component, key)
            }

            override fun isCameraDisabled() = dpm.getCameraDisabled(null)

            override fun isUnknownSourcesBlocked() =
                users.hasUserRestriction(UserManager.DISALLOW_INSTALL_UNKNOWN_SOURCES) ||
                    (Build.VERSION.SDK_INT >= Build.VERSION_CODES.Q &&
                        users.hasUserRestriction(UserManager.DISALLOW_INSTALL_UNKNOWN_SOURCES_GLOBALLY))
        })
        val values = JSONObject()
            .put("disable_camera", observed.disableCamera ?: JSONObject.NULL)
            .put("block_unknown_sources", observed.blockUnknownSources ?: JSONObject.NULL)
        val extendedFailed = EnterpriseSecurity.apply(context, settings, values)
        val errors = mutableListOf<String>()
        values.optJSONArray("app_policy_errors")?.let { failures ->
            for (i in 0 until failures.length()) errors.add(failures.getString(i).take(140))
            values.remove("app_policy_errors")
        }
        settings.optJSONArray("runtime_permissions")?.let { permissions ->
            val revoked = settings.optJSONArray("trust_failures")
            val packages = if (revoked == null) emptySet() else (0 until revoked.length()).map(revoked::getString).toSet()
            val failures = ManagedRuntimePermissions.apply(context, permissions, packages)
            values.put("runtime_permissions_applied", failures.isEmpty())
            errors.addAll(failures)
        }
        settings.optJSONObject("kiosk")?.let { kiosk ->
            val (mode, failure) = ManagedKiosk.apply(context, kiosk, command.optLong("version_id"), kioskAuthorization)
            values.put("kiosk_mode", mode)
            if (failure != null) errors.add("kiosk:$failure")
        }
        val result = JSONObject().put("operation_failed", observed.operationFailed || extendedFailed || errors.isNotEmpty())
            .put("observed", values)
        if (errors.isNotEmpty()) result.put("experience_errors", org.json.JSONArray(errors.take(50)))
        if (token == Store.deviceToken) Api.reportAndroidPolicy(command.getLong("id"), result)
    }
}

