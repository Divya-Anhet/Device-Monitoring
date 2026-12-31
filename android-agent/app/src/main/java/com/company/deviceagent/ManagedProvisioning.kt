package com.company.deviceagent

import android.app.admin.DevicePolicyManager
import android.content.Context
import android.os.Build
import okhttp3.HttpUrl.Companion.toHttpUrlOrNull
import org.json.JSONObject

object ManagedProvisioning {
    const val MIN_API = 31
    const val PROTOCOL = 1

    fun isManagedTicket(token: String) = token.startsWith("DPC-")

    fun isValidTicket(token: String) = Regex("^DPC-[A-Za-z0-9]{48}$").matches(token)

    fun isTrustedServer(candidate: String, configured: String): Boolean {
        val url = candidate.trim().trimEnd('/').toHttpUrlOrNull() ?: return false
        val expected = configured.trim().trimEnd('/').toHttpUrlOrNull() ?: return false
        return url.isHttps && url.username.isEmpty() && url.password.isEmpty()
            && url.query == null && url.fragment == null && url == expected
    }

    private const val FULLY_MANAGED_MODE = 1 // DevicePolicyManager.PROVISIONING_MODE_FULLY_MANAGED_DEVICE (API 29+)

    fun canSelectFullyManaged(allowedModes: List<Int>?) =
        allowedModes?.contains(FULLY_MANAGED_MODE) == true

    fun registration(context: Context, token: String, server: String): JSONObject {
        val ticketError = "Enter the 15-minute management ticket issued by IT."
        require(isValidTicket(token)) { ticketError }
        check(Build.VERSION.SDK_INT >= MIN_API) { "Managed enrollment requires Android 12 or later." }
        check(isTrustedServer(server, BuildConfig.SERVER_URL)) { "The management server must match this build's HTTPS server." }
        check(DeviceOwnerSetup.isOwner(context) && DeviceOwnerSetup.isAdminActive(context)) {
            "Fully Managed enrollment requires Device Agent to be provisioned as Device Owner by IT."
        }

        val result = Api.prepareManagedEnrollment(server, token)
        check(result.ok) { if (result.code == 401) "Management ticket expired or invalid. Ask IT for a new ticket." else "Management enrollment could not be prepared (HTTP ${result.code})." }
        val organization = result.json?.optString("organization_id").orEmpty()
        check(Regex("^[0-9a-fA-F-]{36}$").matches(organization)) { "The server did not return a management organization." }
        check(Store.managementOrganization.isEmpty() || Store.managementOrganization == organization) {
            "This installation belongs to a different management organization. Contact IT."
        }

        val manager = DeviceOwnerSetup.dpm(context)
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.S) {
            manager.setOrganizationId(organization)
            Store.managementOrganization = organization
            val identity = manager.enrollmentSpecificId
            check(identity.isNotBlank()) { "Android did not provide a managed enrollment identifier." }

            return JSONObject()
                .put("protocol", PROTOCOL)
                .put("sdk_int", Build.VERSION.SDK_INT)
                .put("device_owner", true)
                .put("device_admin_active", true)
                .put("enrollment_id", identity)
        }
        error("Managed enrollment requires Android 12 or later.")
    }

    fun snapshot(context: Context): JSONObject {
        val owner = DeviceOwnerSetup.isOwner(context)
        val admin = DeviceOwnerSetup.isAdminActive(context)
        val manager = DeviceOwnerSetup.dpm(context)
        val canQueryPolicy = owner && admin && Build.VERSION.SDK_INT >= MIN_API
        return JSONObject()
            .put("protocol", PROTOCOL)
            .put("sdk_int", Build.VERSION.SDK_INT)
            .put("agent_version", BuildConfig.VERSION_NAME)
            .put("device_owner", owner)
            .put("device_admin_active", admin)
            .put("usb_data_signaling", canQueryPolicy && runCatching { manager.canUsbDataSignalingBeDisabled() }.getOrDefault(false))
            .put("managed_app_policy_v2", true)
            .put("sensor_permission_grants", canQueryPolicy && runCatching { manager.canAdminGrantSensorsPermissions() }.getOrDefault(false))
    }
}
