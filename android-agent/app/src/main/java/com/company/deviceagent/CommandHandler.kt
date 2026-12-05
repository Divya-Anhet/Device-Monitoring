package com.company.deviceagent

import android.content.Context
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
