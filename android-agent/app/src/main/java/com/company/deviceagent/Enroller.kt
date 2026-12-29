package com.company.deviceagent

import android.content.Context
import android.os.Build
import android.provider.Settings
import org.json.JSONObject

object Enroller {
    fun normalizeServerUrl(url: String): String = url.trim().trimEnd('/')

    @Synchronized
    fun clearUnauthorizedEnrollment(token: String): Boolean {
        if (token.isBlank() || token != Store.deviceToken) return false
        Store.clearEnrollment(preserveBrowserReports = true)
        return true
    }

    /** Blocking (call off the main thread). Uses BuildConfig.SERVER_URL by default; returns null on success. */
    @Synchronized
    fun enroll(ctx: Context, token: String, server: String = BuildConfig.SERVER_URL): String? {
        val normalizedServer = normalizeServerUrl(server).ifEmpty { normalizeServerUrl(BuildConfig.SERVER_URL) }
        return try {
            val enrollmentToken = token.trim()
            val managed = ManagedProvisioning.isManagedTicket(enrollmentToken)
            if (managed && Store.enrolled) return "This agent is already enrolled. Contact IT if its enrollment needs recovery."
            val id = Settings.Secure.getString(ctx.contentResolver, Settings.Secure.ANDROID_ID)
            if (managed && id.isNullOrBlank()) return "Android did not provide a device identifier."
            val name = Settings.Global.getString(ctx.contentResolver, "device_name") ?: Build.MODEL
            val body = JSONObject()
                .put("enrollment_token", enrollmentToken)
                .put("hardware_uuid", "android-$id")
                .put("platform", "android")
                .put("support_consent_version", Consent.VERSION)
                .put("accepted_consent", true)
                .put("consent_version", Consent.VERSION)
                .put("os_name", "Android")
                .put("os_version", Build.VERSION.RELEASE)
                .put("device_name", name)
            if (managed) {
                body.put("android_management", ManagedProvisioning.registration(ctx, enrollmentToken, normalizedServer))
            }
            val res = if (managed) Api.enrollManaged(normalizedServer, body) else Api.enroll(normalizedServer, body)
            if (!res.ok || res.json == null) return res.message
            if (managed && res.json.optJSONObject("android_management")?.optString("state") != "awaiting_check_in") {
                return "The server did not confirm managed enrollment. Contact IT."
            }
            val deviceToken = res.json.getString("device_token")
            val deviceUid = res.json.getString("device_uid")
            BrowserEventQueue.suspendReporting()
            Store.supportConsentVersion = res.json.optInt("support_consent_version")
            Store.consentVersion = Consent.VERSION
            Store.consentValid = true
            // Never log device_secret; empty on pre-Phase-1 servers/devices (offline unlock stays disabled safely)
            Store.deviceSecret = res.json.optString("device_secret", "")
            val grace = res.json.optInt("offline_grace_seconds", OfflineUnlockPolicy.DEFAULT_OFFLINE_GRACE_SECONDS)
            Store.offlineGraceSeconds = if (grace > 0) grace else OfflineUnlockPolicy.DEFAULT_OFFLINE_GRACE_SECONDS
            Store.offlineGraceLockEnabled = res.json.optBoolean("offline_grace_lock_enabled", false)
            Store.lastSuccessfulHeartbeatAt = System.currentTimeMillis()
            Store.adminLocked = false
            Store.graceLocked = false
            Store.graceLockMessage = ""
            Store.offlineChallenge = ""
            Store.offlineFailedAttempts = 0
            Store.offlineLockoutUntilMs = 0L
            Store.deviceUser = name
            Store.pendingServer = ""; Store.pendingToken = ""
            if (managed) {
                if (!Store.saveManagedEnrollment(normalizedServer, deviceToken, deviceUid)) {
                    return "Could not save enrollment locally. Ask IT for a fresh management ticket."
                }
            } else {
                Store.serverUrl = normalizedServer
                Store.deviceUid = deviceUid
                Store.deviceToken = deviceToken
            }
            DeviceOwnerSetup.apply(ctx)
            Keepalive.startServiceSafe(ctx, "enrollment")
            Keepalive.ensure(ctx)
            null
        } catch (e: Exception) {
            e.message ?: "Network error"
        }
    }
}
