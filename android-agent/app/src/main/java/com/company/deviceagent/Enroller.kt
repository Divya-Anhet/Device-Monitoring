package com.company.deviceagent

import android.content.Context
import android.content.Intent
import android.os.Build
import android.provider.Settings
import androidx.core.content.ContextCompat
import org.json.JSONObject

object Enroller {
    fun normalizeServerUrl(url: String): String = url.trim().trimEnd('/')

    /** Blocking (call off the main thread). Uses BuildConfig.SERVER_URL by default; returns null on success. */
    fun enroll(ctx: Context, token: String, server: String = BuildConfig.SERVER_URL): String? {
        val normalizedServer = normalizeServerUrl(server).ifEmpty { normalizeServerUrl(BuildConfig.SERVER_URL) }
        return try {
            val id = Settings.Secure.getString(ctx.contentResolver, Settings.Secure.ANDROID_ID)
            val name = Settings.Global.getString(ctx.contentResolver, "device_name") ?: Build.MODEL
            val body = JSONObject()
                .put("enrollment_token", token.trim())
                .put("hardware_uuid", "android-$id")
                .put("platform", "android")
                .put("support_consent_version", Consent.VERSION)
                .put("accepted_consent", true)
                .put("consent_version", Consent.VERSION)
                .put("os_name", "Android")
                .put("os_version", Build.VERSION.RELEASE)
                .put("device_name", name)
            val res = Api.enroll(normalizedServer, body)
            if (!res.ok || res.json == null) return res.message
            Store.serverUrl = normalizedServer
            Store.deviceToken = res.json.getString("device_token")
            Store.deviceUid = res.json.optString("device_uid")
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
            DeviceOwnerSetup.apply(ctx)
            ContextCompat.startForegroundService(ctx, Intent(ctx, AgentService::class.java))
            null
        } catch (e: Exception) {
            e.message ?: "Network error"
        }
    }
}
