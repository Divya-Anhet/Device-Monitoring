package com.company.deviceagent

import android.content.Context
import android.content.Intent
import android.os.Build
import android.provider.Settings
import androidx.core.content.ContextCompat
import org.json.JSONObject

object Enroller {
    /** Blocking (call off the main thread). Returns null on success, else an error message. */
    fun enroll(ctx: Context, server: String, token: String): String? {
        return try {
            val id = Settings.Secure.getString(ctx.contentResolver, Settings.Secure.ANDROID_ID)
            val name = Settings.Global.getString(ctx.contentResolver, "device_name") ?: Build.MODEL
            val body = JSONObject()
                .put("enrollment_token", token.trim())
                .put("hardware_uuid", "android-$id")
                .put("platform", "android")
                .put("os_name", "Android")
                .put("os_version", Build.VERSION.RELEASE)
                .put("device_name", name)
            val res = Api.enroll(server.trim(), body)
            if (!res.ok || res.json == null) return res.message
            Store.serverUrl = server.trim().trimEnd('/')
            Store.deviceToken = res.json.getString("device_token")
            Store.deviceUid = res.json.optString("device_uid")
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
