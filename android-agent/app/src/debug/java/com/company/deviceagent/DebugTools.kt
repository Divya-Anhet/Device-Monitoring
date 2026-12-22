package com.company.deviceagent

import android.app.Activity
import android.widget.LinearLayout
import android.widget.Toast

object DebugTools {
    @Suppress("DEPRECATION")
    fun attachDebugActions(activity: Activity, container: LinearLayout) {
        if (!DeviceOwnerSetup.isOwner(activity)) return
        container.addView(
            Ui.button(activity, "Remove Device Owner (Debug Only)") {
                runCatching {
                    DeviceOwnerSetup.dpm(activity).clearDeviceOwnerApp(activity.packageName)
                    Toast.makeText(activity, "Device Owner removed (debug)", Toast.LENGTH_LONG).show()
                }.onFailure {
                    Toast.makeText(activity, "Failed: ${it.message}", Toast.LENGTH_LONG).show()
                }
            }
        )
    }
}
