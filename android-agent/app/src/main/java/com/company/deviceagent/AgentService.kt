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
import android.os.Handler
import android.os.IBinder
import android.os.Looper
import android.util.Log
import androidx.core.content.ContextCompat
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
    companion object {
        private const val TAG = "DeviceAgent"
        private const val LOCK_NOW_DELAY_MS = 1_000L
    }

    private val scope = CoroutineScope(SupervisorJob() + Dispatchers.IO)
    private val mainHandler = Handler(Looper.getMainLooper())
    private var running = false
    private var screenReceiverRegistered = false
    private var lockReceiverRegistered = false
    private var pendingLockNow: Runnable? = null

    override fun onBind(i: Intent?): IBinder? = null

    override fun onStartCommand(intent: Intent?, flags: Int, startId: Int): Int {
        startAsForeground()
        Log.i(TAG, "AgentService.onStartCommand enrolled=${Store.enrolled} adminLocked=${Store.adminLocked}")

        if (Store.adminLocked) {
            LockController.enforceIfLocked(this)
            syncLockReceiver(true)
        } else {
            syncLockReceiver(false)
        }

        if (Store.enrolled) {
            Keepalive.ensure(this)
        }

        if (!running) {
            running = true
            ContextCompat.registerReceiver(
                this,
                screenReceiver,
                IntentFilter().apply {
                    addAction(Intent.ACTION_SCREEN_OFF)
                    addAction(Intent.ACTION_SCREEN_ON)
                    addAction(Intent.ACTION_USER_PRESENT)
                    addAction(Intent.ACTION_SHUTDOWN)
                },
                ContextCompat.RECEIVER_EXPORTED
            )
            screenReceiverRegistered = true
            scope.launch { loop() }
        }
        return START_STICKY
    }

    override fun onTaskRemoved(rootIntent: Intent?) {
        Log.i(TAG, "AgentService.onTaskRemoved -> scheduling fast keepalive recovery")
        if (Store.enrolled) {
            Keepalive.scheduleAlarm(applicationContext, 1_500L)
            Keepalive.schedulePeriodicWork(applicationContext)
        }
        super.onTaskRemoved(rootIntent)
    }

    override fun onDestroy() {
        Log.i(TAG, "AgentService.onDestroy enrolled=${Store.enrolled} adminLocked=${Store.adminLocked}")
        if (screenReceiverRegistered) {
            runCatching { unregisterReceiver(screenReceiver) }
            screenReceiverRegistered = false
        }
        syncLockReceiver(false)
        scope.cancel()
        running = false
        if (Store.enrolled) {
            Keepalive.scheduleAlarm(applicationContext, 3_000L)
        }
        super.onDestroy()
    }

    private fun startAsForeground() {
        val nm = getSystemService(NotificationManager::class.java)
        nm.createNotificationChannel(
            NotificationChannel("agent", "Device management", NotificationManager.IMPORTANCE_LOW)
        )
        val builder = Notification.Builder(this, "agent")
            .setContentTitle("This device is managed")
            .setContentText("Managed by your organization. Monitoring is active.")
            .setSmallIcon(android.R.drawable.ic_lock_idle_lock)
            .setOngoing(true)
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.S) {
            builder.setForegroundServiceBehavior(Notification.FOREGROUND_SERVICE_IMMEDIATE)
        }
        val n = builder.build()
        if (Build.VERSION.SDK_INT >= 34) {
            startForeground(1, n, ServiceInfo.FOREGROUND_SERVICE_TYPE_SPECIAL_USE)
        } else {
            startForeground(1, n)
        }
    }

    private suspend fun loop() {
        var interval = 30
        if (Store.adminLocked) {
            LockController.enforceIfLocked(this)
            syncLockReceiver(true)
        }
        Events.login(this)
        while (currentCoroutineContext().isActive) {
            if (!Store.enrolled) {
                Log.i(TAG, "Not enrolled -> stopping AgentService")
                stopSelf()
                return
            }
            try {
                Keepalive.scheduleAlarm(this, 60_000L)
                val r = Api.heartbeat(SysInfo.build(this))
                if (r.ok && r.json != null) {
                    interval = handle(r.json)
                } else {
                    Log.e(TAG, "heartbeat non-OK status=${r.code} msg=${r.message}")
                }
                UsageCollector.collect(this)
                ActivityQueue.flush()
                if (System.currentTimeMillis() - Store.lastAppsSync > 6 * 3600_000L) {
                    val appRes = Api.applications(AppInventory.collect(this))
                    Log.i(TAG, "applications sync status=${appRes.code}")
                    if (appRes.ok) Store.lastAppsSync = System.currentTimeMillis()
                }
            } catch (e: Exception) {
                Log.e(TAG, "heartbeat cycle failed: ${e.message}", e)
            }
            delay(interval * 1000L)
        }
    }

    /** Honors server heartbeat_interval but never polls faster than 30s (battery / Doze). */
    private fun handle(j: JSONObject): Int {
        val adminLocked = j.optBoolean("admin_locked", false)
        val lockMessage = j.optString("lock_message")
        val cmds = j.optJSONArray("pending_commands")
        val cmdCount = cmds?.length() ?: 0
        val interval = maxOf(30, j.optInt("heartbeat_interval", 30))

        Log.i(TAG, "heartbeat parsed admin_locked=$adminLocked pending_commands=$cmdCount next_interval=${interval}s")

        if (cmds != null) {
            for (i in 0 until cmds.length()) {
                val c = cmds.getJSONObject(i)
                CommandHandler.run(this, c.getLong("id"), c.getString("type"), c.optJSONObject("payload"))
            }
        }

        // Server's admin_locked flag remains authoritative even if no pending command arrived
        LockController.apply(this, adminLocked, lockMessage, fromCommand = false)
        syncLockReceiver(Store.adminLocked)

        return interval
    }

    private fun syncLockReceiver(locked: Boolean) {
        if (locked && !lockReceiverRegistered) {
            ContextCompat.registerReceiver(
                this,
                lockScreenReceiver,
                IntentFilter().apply {
                    addAction(Intent.ACTION_SCREEN_ON)
                    addAction(Intent.ACTION_USER_PRESENT)
                },
                ContextCompat.RECEIVER_EXPORTED
            )
            lockReceiverRegistered = true
            Log.i(TAG, "lockScreenReceiver registered")
        } else if (!locked && lockReceiverRegistered) {
            cancelPendingLockNow()
            runCatching { unregisterReceiver(lockScreenReceiver) }
            lockReceiverRegistered = false
            Log.i(TAG, "lockScreenReceiver unregistered")
        }
    }

    private fun cancelPendingLockNow() {
        pendingLockNow?.let { mainHandler.removeCallbacks(it) }
        pendingLockNow = null
    }

    private val lockScreenReceiver = object : BroadcastReceiver() {
        override fun onReceive(c: Context, i: Intent) {
            if (!Store.adminLocked) {
                syncLockReceiver(false)
                return
            }
            Log.i(TAG, "lockScreenReceiver triggered action=${i.action}")
            LockController.enforceIfLocked(c)
            if (DeviceOwnerSetup.isAdminActive(c)) {
                cancelPendingLockNow()
                val task = Runnable {
                    if (Store.adminLocked) {
                        LockController.enforceIfLocked(c)
                        DeviceOwnerSetup.lockNow(c)
                    }
                }
                pendingLockNow = task
                mainHandler.postDelayed(task, LOCK_NOW_DELAY_MS)
            }
        }
    }

    private val screenReceiver = object : BroadcastReceiver() {
        override fun onReceive(c: Context, i: Intent) {
            if (Store.adminLocked) return
            when (i.action) {
                Intent.ACTION_SCREEN_OFF -> if (Store.idleStart == 0L) {
                    Store.idleStart = System.currentTimeMillis()
                    Events.enqueue("idle_start")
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
        }
    }
}
