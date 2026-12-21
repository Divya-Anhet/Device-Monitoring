package com.company.deviceagent

import android.content.Context
import android.provider.Settings
import android.util.Log
import org.json.JSONObject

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
}
