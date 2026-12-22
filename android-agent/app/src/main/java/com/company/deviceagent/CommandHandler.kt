package com.company.deviceagent

import android.content.Context
import android.content.Intent
import android.os.Build
import android.provider.Settings
import android.util.Log
import org.json.JSONObject
import java.time.Instant

object CommandHandler {
    private const val TAG = "DeviceAgent"

    /** Reports Android restart success after the device checks in on a new boot. */
    fun run(c: Context, id: Long, type: String, payload: JSONObject?) {
        if (Store.wasExecuted(id)) {
            Log.i(TAG, "cmd id=$id type=$type already executed, skipping")
            return
        }
        Log.i(TAG, "cmd executing id=$id type=$type")
        if (type == "restart") {
            restart(c, id)
            return
        }
        if (type == "wipe") {
            wipe(c, id, payload)
            return
        }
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
                "install_app" -> AppDeployer.install(c, payload)
                "uninstall_app" -> AppDeployer.uninstall(c, payload)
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

    }

    private fun bootCount(c: Context) =
        Settings.Global.getInt(c.contentResolver, Settings.Global.BOOT_COUNT, -1)

    private fun restart(c: Context, id: Long) {
        if (!DeviceOwnerSetup.isOwner(c)) {
            Api.commandResult(id, "failed", "Device Owner required for restart")
            return
        }
        val boot = bootCount(c)
        if (boot < 0 || !Store.rememberRestart("$id:$boot")) {
            Api.commandResult(id, "failed", "Could not save the restart state")
            return
        }

        try {
            DeviceOwnerSetup.dpm(c).reboot(DeviceOwnerSetup.admin(c))
        } catch (e: Exception) {
            Store.pendingRestart = ""
            Log.e(TAG, "Android rejected the restart request", e)
            Api.commandResult(id, "failed", "Android rejected the restart request")
        }
    }

    fun reportRestart(c: Context) {
        val pending = Store.pendingRestart.split(':', limit = 2)
        val id = pending.getOrNull(0)?.toLongOrNull() ?: return
        val originalBoot = pending.getOrNull(1)?.toIntOrNull() ?: return
        val currentBoot = bootCount(c)
        if (currentBoot < 0 || currentBoot == originalBoot) return

        val result = Api.commandResult(id, "success", "Android restarted and checked in")
        if (result.ok || result.code in listOf(401, 403, 404, 422)) {
            Store.pendingRestart = ""
        }
    }

    @Suppress("DEPRECATION")
    private fun wipe(c: Context, id: Long, payload: JSONObject?) {
        val expiresAt = payload?.optString("expires_at", "")?.trim() ?: ""
        if (expiresAt.isNotEmpty()) {
            val expired = runCatching { Instant.now().isAfter(Instant.parse(expiresAt)) }.getOrDefault(false)
            if (expired) {
                Api.commandResult(id, "failed", "expired: Wipe command exceeded TTL")
                Store.markExecuted(id)
                return
            }
        }
        if (!DeviceOwnerSetup.isOwner(c)) {
            Api.commandResult(id, "failed", "Device Owner required for wipe")
            Store.markExecuted(id)
            return
        }

        // Send Success status to server BEFORE executing wipe
        Api.commandResult(id, "success", "Executing device wipe")
        Store.markExecuted(id)

        try {
            val dpm = DeviceOwnerSetup.dpm(c)
            if (Build.VERSION.SDK_INT >= 34) {
                dpm.wipeDevice(0)
            } else {
                dpm.wipeData(0)
            }
        } catch (e: Exception) {
            Log.e(TAG, "Android wipe failed: ${e.message}", e)
        }
    }
}
