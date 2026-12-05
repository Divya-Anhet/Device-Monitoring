package com.company.deviceagent

import android.content.Context
import org.json.JSONObject

object CommandHandler {
    /** Same lifecycle as Windows: run -> POST result (success/failed) -> remember id. Restart posts result BEFORE rebooting. */
    fun run(c: Context, id: Long, type: String, payload: JSONObject?) {
        if (Store.wasExecuted(id)) return
        val (status, msg) = try {
            when (type) {
                "lock" -> { LockController.apply(c, true, null); "success" to "Admin lock screen displayed" }
                "unlock" -> { LockController.apply(c, false, null); "success" to "Admin lock screen released" }
                "restart" ->
                    if (DeviceOwnerSetup.isOwner(c)) "success" to "Rebooting in 3 seconds"
                    else "failed" to "Device Owner required for restart"
                else -> "failed" to "Unsupported command on Android: $type"
            }
        } catch (e: Exception) { "failed" to (e.message ?: "error") }

        Api.commandResult(id, status, msg)
        Store.markExecuted(id)

        if (type == "restart" && status == "success") {
            Thread.sleep(3000)
            runCatching { DeviceOwnerSetup.dpm(c).reboot(DeviceOwnerSetup.admin(c)) }
        }
    }
}
