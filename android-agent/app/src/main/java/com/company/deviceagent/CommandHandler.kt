package com.company.deviceagent

import android.content.Context
import android.content.Intent
import android.util.Log
import org.json.JSONObject

object CommandHandler {
    private const val TAG = "DeviceAgent"

    /** Same lifecycle as Windows: run -> POST result (success/failed) -> remember id. Restart posts result BEFORE rebooting. */
    fun run(c: Context, id: Long, type: String, payload: JSONObject?) {
        if (Store.wasExecuted(id)) {
            Log.i(TAG, "cmd id=$id type=$type already executed, skipping")
            return
        }
        Log.i(TAG, "cmd executing id=$id type=$type")
        val (status, msg) = try {
            when (type) {
                "lock" -> {
                    val outcome = LockController.apply(c, true, null, fromCommand = true)
                    "success" to outcome.message
                }
                "unlock" -> {
                    val outcome = LockController.apply(c, false, null, fromCommand = true)
                    "success" to outcome.message
                }
                "restart" ->
                    if (DeviceOwnerSetup.isOwner(c)) "success" to "Rebooting in 3 seconds"
                    else "failed" to "Device Owner required for restart"
                "start_remote_session" -> {
                    val sessionId = payload?.optLong("remote_session_id", 0L) ?: 0L
                    val adminName = payload?.optString("admin_name", "Administrator") ?: "Administrator"
                    val requiresApproval = payload?.optBoolean("requires_approval", true) ?: true
                    if (sessionId <= 0L) {
                        "failed" to "Missing remote_session_id"
                    } else if (!requiresApproval) {
                        RustDeskHelper.showActiveSessionNotification(c, adminName)
                        val (localId, localPwd) = RustDeskHelper.tryReadLocalCredentials(c)
                        if (!localId.isNullOrBlank()) {
                            RustDeskHelper.launch(c)
                            runCatching { Api.sendRemoteSessionCredentials(sessionId, localId, localPwd) }
                            runCatching { Api.respondRemoteSession(sessionId, "approved") }
                            "success" to "Remote control session started via pre-approved consent"
                        } else {
                            val intent = Intent(c, RemoteApprovalActivity::class.java)
                                .addFlags(Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_CLEAR_TOP)
                                .putExtra(RemoteApprovalActivity.EXTRA_SESSION_ID, sessionId)
                                .putExtra(RemoteApprovalActivity.EXTRA_ADMIN_NAME, adminName)
                                .putExtra(RemoteApprovalActivity.EXTRA_SKIP_DIALOG, true)
                            c.startActivity(intent)
                            "success" to "Remote control session started (awaiting RustDesk ID)"
                        }
                    } else {
                        runCatching { Api.respondRemoteSession(sessionId, "awaiting_approval") }
                        val intent = Intent(c, RemoteApprovalActivity::class.java)
                            .addFlags(Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_CLEAR_TOP)
                            .putExtra(RemoteApprovalActivity.EXTRA_SESSION_ID, sessionId)
                            .putExtra(RemoteApprovalActivity.EXTRA_ADMIN_NAME, adminName)
                            .putExtra(RemoteApprovalActivity.EXTRA_SKIP_DIALOG, false)
                        c.startActivity(intent)
                        "success" to "Remote control approval screen presented"
                    }
                }
                "update_server_url" -> {
                    val newUrl = payload?.optString("server_url", "")?.trim()?.trimEnd('/') ?: ""
                    if (newUrl.isEmpty() || !Api.isHttps(newUrl)) {
                        "failed" to "Refused non-HTTPS server_url"
                    } else {
                        Store.serverUrl = newUrl
                        "success" to "Server URL updated to $newUrl"
                    }
                }
                else -> "failed" to "Unsupported command on Android: $type"
            }
        } catch (e: Exception) {
            Log.e(TAG, "cmd id=$id type=$type error: ${e.message}", e)
            "failed" to (e.message ?: "error")
        }

        val res = try {
            Api.commandResult(id, status, msg)
        } catch (e: Exception) {
            Log.e(TAG, "cmd id=$id result POST failed: ${e.message}", e)
            null
        }
        Log.i(TAG, "cmd id=$id result status=$status msg=\"$msg\" http=${res?.code ?: -1}")
        Store.markExecuted(id)

        if (type == "restart" && status == "success") {
            Thread.sleep(3000)
            runCatching { DeviceOwnerSetup.dpm(c).reboot(DeviceOwnerSetup.admin(c)) }
                .onFailure { Log.e(TAG, "reboot failed: ${it.message}", it) }
        }
    }
}
