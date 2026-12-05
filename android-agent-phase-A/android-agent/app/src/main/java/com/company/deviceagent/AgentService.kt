package com.company.deviceagent

import android.app.KeyguardManager
import android.app.Notification
import android.app.NotificationChannel
import android.app.NotificationManager
import android.app.Service
import android.content.BroadcastReceiver
import android.content.Context
import android.content.Intent
import android.content.IntentFilter
import android.content.pm.ServiceInfo
import android.os.Build
import android.os.IBinder
import android.util.Log
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.SupervisorJob
import kotlinx.coroutines.cancel
import kotlinx.coroutines.currentCoroutineContext
import kotlinx.coroutines.delay
import kotlinx.coroutines.isActive
import kotlinx.coroutines.launch
import org.json.JSONObject

class AgentService : Service() {
    private val scope = CoroutineScope(SupervisorJob() + Dispatchers.IO)
    private var running = false

    override fun onBind(i: Intent?): IBinder? = null

    override fun onStartCommand(intent: Intent?, flags: Int, startId: Int): Int {
        startAsForeground()
        if (!running) {
            running = true
            registerReceiver(screenReceiver, IntentFilter().apply {
                addAction(Intent.ACTION_SCREEN_OFF); addAction(Intent.ACTION_SCREEN_ON)
                addAction(Intent.ACTION_USER_PRESENT); addAction(Intent.ACTION_SHUTDOWN)
            })
            scope.launch { loop() }
        }
        return START_STICKY
    }

    override fun onDestroy() {
        runCatching { unregisterReceiver(screenReceiver) }
        scope.cancel(); running = false
        super.onDestroy()
    }

    private fun startAsForeground() {
        val nm = getSystemService(NotificationManager::class.java)
        nm.createNotificationChannel(NotificationChannel("agent", "Device management", NotificationManager.IMPORTANCE_LOW))
        val n: Notification = Notification.Builder(this, "agent")
            .setContentTitle("This device is managed")
            .setContentText("Managed by your organization. Monitoring is active.")
            .setSmallIcon(android.R.drawable.ic_lock_idle_lock)
            .setOngoing(true).build()
        if (Build.VERSION.SDK_INT >= 34) startForeground(1, n, ServiceInfo.FOREGROUND_SERVICE_TYPE_SPECIAL_USE)
        else startForeground(1, n)
    }

    private suspend fun loop() {
        var interval = 30
        if (Store.adminLocked) LockController.apply(this, true, null)   // survive reboot / offline
        Events.login(this)
        while (currentCoroutineContext().isActive) {
            if (!Store.enrolled) { stopSelf(); return }                // revoked (401) -> stop
            try {
                val r = Api.heartbeat(SysInfo.build(this))
                if (r.ok && r.json != null) interval = handle(r.json)
                UsageCollector.collect(this)
                ActivityQueue.flush()
                if (System.currentTimeMillis() - Store.lastAppsSync > 6 * 3600_000L) {
                    if (Api.applications(AppInventory.collect(this)).ok) Store.lastAppsSync = System.currentTimeMillis()
                }
            } catch (e: Exception) {
                Log.w("AgentService", "cycle failed: ${e.message}")
            }
            delay(interval * 1000L)
        }
    }

    /** Honors server heartbeat_interval but never polls faster than 30s (battery / Doze). */
    private fun handle(j: JSONObject): Int {
        LockController.apply(this, j.optBoolean("admin_locked", false), j.optString("lock_message"))
        val cmds = j.optJSONArray("pending_commands")
        if (cmds != null) for (i in 0 until cmds.length()) {
            val c = cmds.getJSONObject(i)
            CommandHandler.run(this, c.getLong("id"), c.getString("type"), c.optJSONObject("payload"))
        }
        // screen_session: Phase A5 (MediaProjection) - not handled yet
        return maxOf(30, j.optInt("heartbeat_interval", 30))
    }

    private val screenReceiver = object : BroadcastReceiver() {
        override fun onReceive(c: Context, i: Intent) {
            when (i.action) {
                Intent.ACTION_SCREEN_OFF -> if (Store.idleStart == 0L) {
                    Store.idleStart = System.currentTimeMillis()
                    Events.enqueue("idle_start"); Events.enqueue("lock")
                }
                Intent.ACTION_USER_PRESENT -> unlocked()
                Intent.ACTION_SCREEN_ON ->
                    if (!getSystemService(KeyguardManager::class.java).isKeyguardLocked) unlocked()
                Intent.ACTION_SHUTDOWN -> Events.enqueue("logout")
            }
        }
        private fun unlocked() {
            val s = Store.idleStart
            if (s == 0L) return
            Store.idleStart = 0L
            val now = System.currentTimeMillis()
            Events.enqueue("idle_end", s, now, ((now - s) / 1000).toInt())
            Events.enqueue("unlock")
        }
    }
}
