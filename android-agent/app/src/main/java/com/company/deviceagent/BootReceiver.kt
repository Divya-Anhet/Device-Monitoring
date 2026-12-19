package com.company.deviceagent

import android.content.BroadcastReceiver
import android.content.Context
import android.content.Intent
import android.util.Log

class BootReceiver : BroadcastReceiver() {
    override fun onReceive(c: Context, i: Intent) {
        Log.i(
            "DeviceAgent",
            "BootReceiver action=${i.action} enrolled=${Store.enrolled} locked=${Store.effectiveLocked}"
        )
        if (Store.enrolled) {
            DeviceOwnerSetup.apply(c)
            if (Store.effectiveLocked) {
                LockController.enforceIfLocked(c)
            }
            Keepalive.startServiceSafe(c, "boot:${i.action}")
            Keepalive.ensure(c)
        }
    }
}
