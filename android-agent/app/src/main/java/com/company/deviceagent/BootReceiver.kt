package com.company.deviceagent

import android.content.BroadcastReceiver
import android.content.Context
import android.content.Intent
import android.util.Log

class BootReceiver : BroadcastReceiver() {
    companion object {
        private val ALLOWED_ACTIONS = setOf(
            Intent.ACTION_BOOT_COMPLETED,
            Intent.ACTION_MY_PACKAGE_REPLACED,
            "android.intent.action.QUICKBOOT_POWERON"
        )
    }

    override fun onReceive(c: Context, i: Intent) {
        val action = i.action
        if (action !in ALLOWED_ACTIONS) return
        Log.i(
            "DeviceAgent",
            "BootReceiver action=$action enrolled=${Store.enrolled} locked=${Store.effectiveLocked}"
        )
        if (Store.enrolled) {
            DeviceOwnerSetup.apply(c)
            if (Store.effectiveLocked) {
                LockController.enforceIfLocked(c)
            }
            Keepalive.startServiceSafe(c, "boot:$action")
            Keepalive.ensure(c)
        }
    }
}
