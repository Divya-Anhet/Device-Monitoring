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
import android.net.ConnectivityManager
import android.net.Network
import android.os.Build
import android.os.Handler
import android.os.IBinder
import android.os.Looper
import android.os.SystemClock
import android.util.Log
import androidx.core.content.ContextCompat
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.Job
import kotlinx.coroutines.SupervisorJob
import kotlinx.coroutines.cancel
import kotlinx.coroutines.channels.Channel
import kotlinx.coroutines.currentCoroutineContext
import kotlinx.coroutines.isActive
import kotlinx.coroutines.launch
import kotlinx.coroutines.withContext
import kotlinx.coroutines.withTimeoutOrNull
import org.json.JSONObject
import java.util.concurrent.atomic.AtomicBoolean

class AgentService : Service() {
    companion object {
        private const val TAG = "DeviceAgent"
        private const val LOCK_NOW_DELAY_MS = 1_000L
    }

    private val scope = CoroutineScope(SupervisorJob() + Dispatchers.IO)
    private val mainHandler = Handler(Looper.getMainLooper())
    private val wakeupChannel = Channel<Unit>(Channel.CONFLATED)
    private var running = false
    private var screenReceiverRegistered = false
    private var packageReceiverRegistered = false
    private val packageInventoryChanged = AtomicBoolean(false)
    private var lockReceiverRegistered = false
    private var networkCallbackRegistered = false
    private var pendingLockNow: Runnable? = null
    private var consecutiveReachabilityFailures = 0
    private var nextDownloadPollAt = 0L

    override fun onBind(i: Intent?): IBinder? = null

    override fun onStartCommand(intent: Intent?, flags: Int, startId: Int): Int {
        startAsForeground()
        if (!Store.offlineGraceLockEnabled && Store.graceLocked) {
            Store.graceLocked = false
            Store.graceLockMessage = ""
        }
        if (Store.enrolled && Store.lastSuccessfulHeartbeatAt == 0L) {
            Store.lastSuccessfulHeartbeatAt = System.currentTimeMillis()
        }
        Log.i(
            TAG,
            "AgentService.onStartCommand enrolled=${Store.enrolled} adminLocked=${Store.adminLocked} graceLocked=${Store.graceLocked}"
        )

        LockController.onLockStateChanged = {
            mainHandler.post { syncLockReceiver(Store.effectiveLocked) }
        }

        if (Store.effectiveLocked) {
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
            ContextCompat.registerReceiver(this, packageReceiver, IntentFilter().apply {
                addAction(Intent.ACTION_PACKAGE_ADDED)
                addAction(Intent.ACTION_PACKAGE_REMOVED)
                addAction(Intent.ACTION_PACKAGE_CHANGED)
                addAction(Intent.ACTION_PACKAGE_REPLACED)
                addDataScheme("package")
            }, ContextCompat.RECEIVER_NOT_EXPORTED)
            packageReceiverRegistered = true
            registerNetworkListener()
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
        Log.i(
            TAG,
            "AgentService.onDestroy enrolled=${Store.enrolled} adminLocked=${Store.adminLocked} graceLocked=${Store.graceLocked}"
        )
        ScreenShareRequests.update(this, null)
        RemoteSupportActivity.update(this, null)
        LockController.onLockStateChanged = null
        if (screenReceiverRegistered) {
            runCatching { unregisterReceiver(screenReceiver) }
            screenReceiverRegistered = false
        }
        if (packageReceiverRegistered) {
            runCatching { unregisterReceiver(packageReceiver) }
            packageReceiverRegistered = false
        }
        if (networkCallbackRegistered) {
            runCatching {
                getSystemService(ConnectivityManager::class.java)?.unregisterNetworkCallback(networkCallback)
            }
            networkCallbackRegistered = false
        }
        syncLockReceiver(false)
        scope.cancel()
        running = false
        if (Store.enrolled) {
            Keepalive.scheduleAlarm(applicationContext, 3_000L)
        }
        super.onDestroy()
    }

    private val packageReceiver = object : BroadcastReceiver() {
        override fun onReceive(context: Context, intent: Intent) {
            if (!Store.hasManagedEnrollment) return
            if (intent.action == Intent.ACTION_PACKAGE_REMOVED &&
                intent.getBooleanExtra(Intent.EXTRA_REPLACING, false)) return
            requestPackageInventory()
        }
    }

    private fun requestPackageInventory() {
        packageInventoryChanged.set(true)
        wakeupChannel.trySend(Unit)
    }

    private fun registerNetworkListener() {
        if (networkCallbackRegistered) return
        runCatching {
            val cm = getSystemService(ConnectivityManager::class.java) ?: return
            cm.registerDefaultNetworkCallback(networkCallback)
            networkCallbackRegistered = true
        }.onFailure {
            Log.e(TAG, "NetworkCallback registration failed: ${it.message}")
        }
    }

    private val networkCallback = object : ConnectivityManager.NetworkCallback() {
        override fun onAvailable(network: Network) {
            if (Store.enrolled && (packageInventoryChanged.get() || !OfflineUnlockQueue.isEmpty() || Store.graceLocked || (Store.adminLocked && !Store.serverReachable))) {
                Log.i(TAG, "Network restored while locked / queued -> waking sync loop")
                wakeupChannel.trySend(Unit)
            }
        }

        override fun onLost(network: Network) {
            if (Store.enrolled && !Api.hasNetworkTransport(this@AgentService)) {
                Store.serverReachable = false
                if (Store.effectiveLocked) {
                    Log.i(TAG, "Network lost while locked -> refreshing lock screen offline UI")
                    LockController.refreshUi()
                }
            }
        }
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
        var policySyncJob: Job? = null
        DeviceOwnerSetup.apply(this)
        ScreenTimeCollector.register(this)
        val inventorySchedule = InventorySchedule()
        var inventoryJob: Job? = null
        if (Store.effectiveLocked) {
            LockController.enforceIfLocked(this)
            syncLockReceiver(true)
        }
        Events.login(this)
        while (currentCoroutineContext().isActive) {
            if (!Store.enrolled || (!BuildConfig.DEBUG && !Api.isHttps(Store.serverUrl))) {
                Log.i(TAG, "No usable enrollment -> stopping AgentService")
                stopSelf()
                return
            }
            try {
                Keepalive.scheduleAlarm(this, 60_000L)
                runCatching { EnterpriseSecurity.reconcileOffline(this) }
                    .onFailure { Log.w(TAG, "Managed app restriction reconciliation will retry") }

                // Upload offline unlock events BEFORE heartbeat so server conflict rules (should_relock)
                // decide final lock posture before stale admin_locked can overwrite local state.
                val queueClean = OfflineUnlockQueue.flush(this)

                // Production upgrade note: pair polling heartbeat with WebSockets / FCM push channel
                // for sub-second remote lock/unlock delivery.
                val r = Api.heartbeat(SysInfo.build(this))
                if (r.ok && r.json != null) {
                    val json = r.json
                    json.optJSONObject("android_management")?.optString("state")?.let { state ->
                        if (Store.hasManagedEnrollment && state in listOf("enrolled", "owner_lost")) {
                            Store.managementState = state
                        }
                    }
                    runCatching { CommandHandler.reportRestart(this) }
                        .onFailure { Log.w(TAG, "Restart result will retry", it) }
                    Store.lastSuccessfulHeartbeatAt = System.currentTimeMillis()
                    recordReachability(succeeded = true)
                    // Heartbeat success clears ONLY the local offline-grace lock, never adminLocked.
                    LockController.clearGraceLock(this)

                    val flushedBeforeHandle = if (queueClean) true else OfflineUnlockQueue.flush(this)
                    if (flushedBeforeHandle) {
                        interval = handle(json)
                    } else {
                        Log.i(TAG, "OfflineUnlockQueue still has pending events; deferring heartbeat admin_locked sync")
                        interval = maxOf(30, json.optInt("heartbeat_interval", 30))
                        updateOfflineGraceFromHeartbeat(json)
                    }
                    val refreshId = json.optJSONObject("android_management")
                        ?.optString("inventory_refresh_id")?.takeIf { it.isNotBlank() }
                    if (inventoryJob?.isActive != true && inventorySchedule.isDue(
                            SystemClock.elapsedRealtime(), packageInventoryChanged.get(), refreshId
                        )
                    ) {
                        val packageChanged = packageInventoryChanged.getAndSet(false)
                        val managed = Store.hasManagedEnrollment
                        inventoryJob = scope.launch {
                            val succeeded = syncInstalledApps(refreshId)
                            if (!succeeded && packageChanged) packageInventoryChanged.set(true)
                            inventorySchedule.recordAttempt(SystemClock.elapsedRealtime(), managed, refreshId, succeeded)
                        }
                    }
                    runCatching { WebsitePolicy.sync() }
                        .onFailure { Log.w(TAG, "Website policy synchronization will retry") }
                    ManagedKiosk.check(this)
                    Store.supportConsentVersion = json.optInt("support_consent_version")
                    if (json.has("consent_valid")) {
                        Store.consentValid = json.optBoolean("consent_valid", false)
                    }
                    if (json.has("consent_version")) {
                        Store.consentVersion = json.optInt("consent_version", Store.consentVersion)
                    }
                    if (json.optJSONObject("android_management")?.optBoolean("policy_sync") == true &&
                        policySyncJob?.isActive != true
                    ) {
                        policySyncJob = scope.launch {
                            runCatching {
                                ManagedPolicySync.checkIn(this@AgentService)
                                if (json.optJSONObject("android_management")?.optBoolean("app_sync") == true &&
                                    Store.hasManagedEnrollment && EnterprisePackages.runOne(this@AgentService)
                                ) {
                                    requestPackageInventory()
                                }
                            }
                                .onFailure { Log.w(TAG, "Android policy check-in will retry", it) }
                        }
                    }
                    val policyObj = json.optJSONObject("policy")
                    PolicyManager.applyFromHeartbeat(this, policyObj)
                    LocationCollector.collectIfDue(this, policyObj)
                    val session = json.optJSONObject("screen_session")
                        ?.takeUnless { EnterpriseSecurity.screenCaptureBlocked(this) }
                    val notified = withContext(Dispatchers.Main) {
                        RustDeskHelper.clearActiveSessionNotification(this@AgentService)
                        RemoteSupportActivity.update(this@AgentService, json.optJSONObject("remote_support"))
                        ScreenShareRequests.update(this@AgentService, session)
                    }
                    if (notified && session?.optString("status") == "requested") {
                        runCatching { Api.acknowledgeScreenShare(session.getLong("id")) }
                    }
                    LockController.refreshUi()
                } else {
                    Log.e(TAG, "heartbeat non-OK status=${r.code} msg=${r.message}")
                    if (r.code != 401) {
                        recordReachability(succeeded = false)
                        LockController.refreshUi()
                        evaluateOfflineGraceLock()
                    }
                }
                UsageCollector.collect(this)
                ActivityQueue.flush()
                if (SystemClock.elapsedRealtime() >= nextDownloadPollAt) {
                    DownloadWatcher.collect(this)
                    nextDownloadPollAt = SystemClock.elapsedRealtime() + 60_000L
                }
                runCatching { BrowserEventQueue.flush(this) }
                    .onFailure { Log.w(TAG, "Work Browser reporting will retry", it) }
            } catch (e: Exception) {
                Log.e(TAG, "heartbeat cycle failed: ${e.message}", e)
                recordReachability(succeeded = false)
                LockController.refreshUi()
                evaluateOfflineGraceLock()
            }
            withTimeoutOrNull(interval * 1000L) {
                wakeupChannel.receive()
            }
        }
    }

    private fun syncInstalledApps(refreshId: String?): Boolean {
        return try {
            val apps = AppInventory.collect(this)
            if (apps.length() == 0) {
                Log.w(TAG, "Installed applications not available; will retry")
                return false
            }
            val response = Api.applications(apps, refreshId)
            Log.i(TAG, "Applications sync HTTP ${response.code}, entries=${apps.length()}")
            response.ok
        } catch (e: Exception) {
            Log.w(TAG, "Applications sync failed (${e.javaClass.simpleName}); will retry")
            false
        }
    }

    private fun recordReachability(succeeded: Boolean) {
        val (nextReachable, nextFailures) = OfflineUnlockPolicy.nextReachabilityState(
            currentReachable = Store.serverReachable,
            consecutiveFailures = consecutiveReachabilityFailures,
            probeSucceeded = succeeded,
            hasNetworkTransport = Api.hasNetworkTransport(this)
        )
        consecutiveReachabilityFailures = nextFailures
        if (Store.serverReachable != nextReachable) {
            Store.serverReachable = nextReachable
        }
    }

    private fun evaluateOfflineGraceLock() {
        val now = System.currentTimeMillis()
        if (OfflineUnlockPolicy.isGraceExpired(
                Store.lastSuccessfulHeartbeatAt,
                now,
                Store.offlineGraceSeconds,
                Store.offlineGraceLockEnabled
            )
        ) {
            LockController.applyGraceLock(this)
            syncLockReceiver(Store.effectiveLocked)
        }
    }

    private fun updateOfflineGraceFromHeartbeat(j: JSONObject) {
        if (j.has("offline_grace_lock_enabled")) {
            val enabled = j.optBoolean("offline_grace_lock_enabled", false)
            Store.offlineGraceLockEnabled = enabled
            if (!enabled && Store.graceLocked) {
                LockController.clearGraceLock(this)
                syncLockReceiver(Store.effectiveLocked)
            }
        }
        if (j.has("offline_grace_seconds")) {
            val grace = j.optInt("offline_grace_seconds", Store.offlineGraceSeconds)
            if (grace > 0) {
                Store.offlineGraceSeconds = grace
            }
        }
    }

    /** Honors server heartbeat_interval but never polls faster than 30s (battery / Doze). */
    private fun handle(j: JSONObject): Int {
        updateOfflineGraceFromHeartbeat(j)
        val adminLocked = j.optBoolean("admin_locked", false)
        val lockMessage = j.optString("lock_message")
        val cmds = j.optJSONArray("pending_commands")
        val cmdCount = cmds?.length() ?: 0
        val interval = maxOf(30, j.optInt("heartbeat_interval", 30))

        Log.i(
            TAG,
            "heartbeat parsed admin_locked=$adminLocked pending_commands=$cmdCount grace=${Store.offlineGraceSeconds}s next_interval=${interval}s"
        )

        var restartId: Long? = null
        if (cmds != null) {
            for (i in 0 until cmds.length()) {
                val c = cmds.getJSONObject(i)
                val type = c.getString("type")
                if (type == "restart") {
                    restartId = c.getLong("id")
                } else {
                    CommandHandler.run(this, c.getLong("id"), type, c.optJSONObject("payload"))
                }
            }
        }

        // Apply the server lock state before a restart can interrupt the agent.
        LockController.apply(this, adminLocked, lockMessage, fromCommand = false)
        syncLockReceiver(Store.effectiveLocked)
        restartId?.let { CommandHandler.run(this, it, "restart", null) }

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
            if (!Store.effectiveLocked) {
                syncLockReceiver(false)
                return
            }
            Log.i(TAG, "lockScreenReceiver triggered action=${i.action}")
            LockController.enforceIfLocked(c)
            // Keep screen awake whenever our lock UI is displayed so user can enter offline unlock code;
            // only call lockNow() as a fallback if neither overlay nor LockActivity is visible.
            if (DeviceOwnerSetup.isAdminActive(c)) {
                cancelPendingLockNow()
                val task = Runnable {
                    if (Store.effectiveLocked && !OverlayLockManager.isShowing() && LockActivity.instance == null) {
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
            if (Store.effectiveLocked) return
            when (i.action) {
                Intent.ACTION_SCREEN_OFF -> {
                    ScreenShareRequests.update(this@AgentService, null)
                    if (Store.idleStart == 0L) {
                        Store.idleStart = System.currentTimeMillis()
                        Events.enqueue("idle_start")
                    }
                }
                Intent.ACTION_USER_PRESENT -> {
                    unlocked()
                    if (Store.hasManagedEnrollment && ManagedKiosk.hasPendingUnlockActivation()) {
                        Log.i(TAG, "Device unlocked while kiosk activation pending -> waking sync loop")
                        wakeupChannel.trySend(Unit)
                    }
                }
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
