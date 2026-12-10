package com.company.deviceagent

import android.content.BroadcastReceiver
import android.content.Context
import android.content.Intent
import androidx.core.content.ContextCompat

class BootReceiver : BroadcastReceiver() {
    override fun onReceive(c: Context, i: Intent) {
        if (Store.enrolled) ContextCompat.startForegroundService(c, Intent(c, AgentService::class.java))
    }
}
