package com.company.deviceagent

import android.app.AlarmManager
import android.app.PendingIntent
import android.content.BroadcastReceiver
import android.content.Context
import android.content.Intent
import android.os.Build
import android.os.SystemClock
import android.util.Log
import androidx.core.content.ContextCompat
import androidx.work.CoroutineWorker
import androidx.work.ExistingPeriodicWorkPolicy
import androidx.work.PeriodicWorkRequestBuilder
import androidx.work.WorkManager
import androidx.work.WorkerParameters
import java.util.concurrent.TimeUnit

/**
 * Backup keepalive watchdog using AlarmManager (fast recovery on kill/Doze) + WorkManager (15m periodic).
 */
object Keepalive {
    private const val TAG = "DeviceAgent"
    private const val ALARM_REQ = 4201
    private const val WORK_NAME = "device_agent_keepalive"

    fun ensure(context: Context, alarmDelayMs: Long = 60_000L) {
        if (!Store.enrolled) return
        val app = context.applicationContext
        scheduleAlarm(app, alarmDelayMs)
        schedulePeriodicWork(app)
    }

    fun scheduleAlarm(context: Context, delayMs: Long) {
        if (!Store.enrolled) return
        val app = context.applicationContext
        val am = app.getSystemService(AlarmManager::class.java)
        val pi = PendingIntent.getBroadcast(
            app,
            ALARM_REQ,
            Intent(app, KeepaliveReceiver::class.java),
            PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE
        )
        val triggerAt = SystemClock.elapsedRealtime() + delayMs
        try {
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.S && !am.canScheduleExactAlarms()) {
                am.setAndAllowWhileIdle(AlarmManager.ELAPSED_REALTIME_WAKEUP, triggerAt, pi)
            } else {
                am.setExactAndAllowWhileIdle(AlarmManager.ELAPSED_REALTIME_WAKEUP, triggerAt, pi)
            }
        } catch (e: SecurityException) {
            Log.e(TAG, "Keepalive exact alarm blocked, using inexact: ${e.message}")
            am.setAndAllowWhileIdle(AlarmManager.ELAPSED_REALTIME_WAKEUP, triggerAt, pi)
        } catch (e: Exception) {
            Log.e(TAG, "Keepalive alarm schedule failed: ${e.message}", e)
        }
    }

    fun schedulePeriodicWork(context: Context) {
        if (!Store.enrolled) return
        try {
            val req = PeriodicWorkRequestBuilder<KeepaliveWorker>(15, TimeUnit.MINUTES).build()
            WorkManager.getInstance(context.applicationContext).enqueueUniquePeriodicWork(
                WORK_NAME,
                ExistingPeriodicWorkPolicy.KEEP,
                req
            )
        } catch (e: Exception) {
            Log.e(TAG, "Keepalive WorkManager enqueue failed: ${e.message}", e)
        }
    }

    fun startServiceSafe(context: Context, reason: String) {
        if (!Store.enrolled) return
        val app = context.applicationContext
        try {
            Log.i(TAG, "starting AgentService ($reason)")
            ContextCompat.startForegroundService(app, Intent(app, AgentService::class.java))
        } catch (e: Exception) {
            Log.e(TAG, "startForegroundService failed ($reason): ${e.message}", e)
        }
    }
}

class KeepaliveReceiver : BroadcastReceiver() {
    override fun onReceive(context: Context, intent: Intent?) {
        Log.i("DeviceAgent", "KeepaliveReceiver fired enrolled=${Store.enrolled} locked=${Store.effectiveLocked}")
        if (Store.enrolled) {
            if (OfflineUnlockPolicy.isGraceExpired(
                    Store.lastSuccessfulHeartbeatAt,
                    System.currentTimeMillis(),
                    Store.offlineGraceSeconds,
                    Store.offlineGraceLockEnabled
                )
            ) {
                LockController.applyGraceLock(context)
            }
            Keepalive.startServiceSafe(context, "alarm")
            Keepalive.scheduleAlarm(context, 60_000L)
        }
    }
}

class KeepaliveWorker(appContext: Context, params: WorkerParameters) : CoroutineWorker(appContext, params) {
    override suspend fun doWork(): Result {
        Log.i("DeviceAgent", "KeepaliveWorker running enrolled=${Store.enrolled} locked=${Store.effectiveLocked}")
        if (Store.enrolled) {
            if (OfflineUnlockPolicy.isGraceExpired(
                    Store.lastSuccessfulHeartbeatAt,
                    System.currentTimeMillis(),
                    Store.offlineGraceSeconds,
                    Store.offlineGraceLockEnabled
                )
            ) {
                LockController.applyGraceLock(applicationContext)
            }
            Keepalive.startServiceSafe(applicationContext, "workmanager")
            Keepalive.scheduleAlarm(applicationContext, 60_000L)
        }
        return Result.success()
    }
}
