package com.company.deviceagent

import android.app.ActivityManager
import android.app.ActivityOptions
import android.app.AlarmManager
import android.app.KeyguardManager
import android.app.PendingIntent
import android.app.admin.DevicePolicyManager
import android.content.BroadcastReceiver
import android.content.ComponentName
import android.content.Context
import android.content.Intent
import android.content.IntentFilter
import android.content.pm.PackageManager
import android.os.Build
import android.os.Handler
import android.os.Looper
import android.os.SystemClock
import org.json.JSONArray
import org.json.JSONObject
import java.security.MessageDigest

internal object ManagedKiosk {
    private const val JOURNAL = "android_kiosk"
    private const val ALIAS = "ManagedKioskHome"
    private val handler = Handler(Looper.getMainLooper())

    data class Candidate(val packageName: String, val signer: String, val source: String = "catalog", val version: Long? = null)
    data class Session(
        val version: Long,
        val mode: String,
        val candidates: List<Candidate>,
        val features: Int,
        val recoveryHash: String,
        val deadline: Long
    )

    @Volatile var active: Session? = null
        private set

    @Volatile private var pendingUnlockVersion: Long = 0L

    fun hasPendingUnlockActivation(): Boolean = pendingUnlockVersion > 0L

    fun clearPendingUnlock() {
        pendingUnlockVersion = 0L
    }

    private fun prefs(c: Context) = c.createDeviceProtectedStorageContext().getSharedPreferences(JOURNAL, Context.MODE_PRIVATE)
    private fun home(c: Context) = ComponentName(c.packageName, c.packageName+".$ALIAS")

    fun pendingExit(c: Context): Pair<Long, String>? = prefs(c).let {
        val version = it.getLong("exit_version", 0L)
        if (it.contains("journal") || !it.getBoolean("exit_pending", false) || version == 0L) null else version to (it.getString("exit_reason", null) ?: "restarted")
    }

    fun exitReported(c: Context, version: Long) {
        val prefs = prefs(c)
        if (prefs.getLong("exit_version", 0L) == version) prefs.edit().putBoolean("exit_pending", false).commit()
    }

    fun eligible(c: Context, candidate: Candidate): Boolean {
        if (!DeviceOwnerSetup.isOwner(c) || !KioskInventory.validPackageName(candidate.packageName)) return false
        return runCatching {
            when (candidate.source) {
                "installed" -> KioskInventory.verifies(c, candidate.packageName, candidate.signer, candidate.version ?: return false)
                "catalog" -> {
                    val state = EnterprisePackages.verifiedManagedTarget(c, candidate.packageName, candidate.signer)
                    state != null && state.applicationInfo?.enabled == true &&
                        (candidate.version == null || EnterprisePackages.versionCodeOf(state) == candidate.version) &&
                        EnterprisePackages.isSuspendedCompat(c, candidate.packageName) != true &&
                        c.packageManager.getLaunchIntentForPackage(candidate.packageName) != null
                }
                else -> false
            }
        }.getOrDefault(false)
    }

    private fun persistContinuation(c: Context, session: Session, authorization: JSONObject): Boolean {
        val server = authorization.optLong("server_time")
        if (server == 0L) return Store.saveKioskContinuation("")
        val now = System.currentTimeMillis() / 1000
        if (kotlin.math.abs(server - now) > 120L ||
            android.provider.Settings.Global.getInt(c.contentResolver, android.provider.Settings.Global.AUTO_TIME, 0) != 1) {
            // Keep ordinary online Lock Task available. Disallow reboot continuation on this clock.
            return Store.saveKioskContinuation("")
        }
        val apps = session.candidates.map { app ->
            JSONObject().put("package", app.packageName).put("signer", app.signer)
                .put("source", app.source).put("version_code", app.version ?: JSONObject.NULL)
        }
        val features = if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.P) {
            listOf(
                "overview" to DevicePolicyManager.LOCK_TASK_FEATURE_OVERVIEW,
                "notifications" to DevicePolicyManager.LOCK_TASK_FEATURE_NOTIFICATIONS,
                "system_info" to DevicePolicyManager.LOCK_TASK_FEATURE_SYSTEM_INFO,
                "global_actions" to DevicePolicyManager.LOCK_TASK_FEATURE_GLOBAL_ACTIONS,
            ).filter { (_, flag) -> session.features and flag != 0 }.map { it.first }
        } else {
            emptyList()
        }
        val policy = JSONObject().put("mode", session.mode).put("packages", JSONArray(apps)).put("features", JSONArray(features))
        return Store.saveKioskContinuation(JSONObject()
            .put("uid", Store.deviceUid).put("server", Store.serverUrl).put("version", session.version)
            .put("issued", now).put("expires", now + authorization.optLong("lease_seconds").coerceIn(1, 1800))
            .put("recovery_expires_at", authorization.optLong("recovery_expires_at"))
            .put("recovery_hash", session.recoveryHash).put("policy", policy).toString())
    }

    private val restoring = java.util.concurrent.atomic.AtomicBoolean(false)

    fun restoreAfterUnlock(c: Context) {
        if (!restoring.compareAndSet(false, true)) return
        try {
            restoreAuthorizedSession(c)
        } finally {
            restoring.set(false)
        }
    }

    @Synchronized
    private fun restoreAuthorizedSession(c: Context) {
        if (!c.getSystemService(android.os.UserManager::class.java).isUserUnlocked || active != null) return
        if (!prefs(c).contains("journal")) return
        val saved = runCatching { JSONObject(Store.kioskContinuation) }.getOrNull()
        val now = System.currentTimeMillis() / 1000
        if (saved == null || !Store.enrolled || !Store.hasManagedEnrollment || !DeviceOwnerSetup.isOwner(c) ||
            saved.optString("uid") != Store.deviceUid || saved.optString("server") != Store.serverUrl ||
            android.provider.Settings.Global.getInt(c.contentResolver, android.provider.Settings.Global.AUTO_TIME, 0) != 1 ||
            now < saved.optLong("issued") || now >= saved.optLong("expires") ||
            now >= saved.optLong("recovery_expires_at") || saved.optLong("expires") - now > 1800) {
            exit(c, "restarted")
            return
        }
        val version = saved.getLong("version")
        val authorization = JSONObject().put("version_id", version)
            .put("recovery_hash", saved.getString("recovery_hash"))
            .put("lease_seconds", saved.getLong("expires") - now)
            .put("server_time", now).put("recovery_expires_at", saved.getLong("recovery_expires_at"))
        exit(c)
        if (apply(c, saved.getJSONObject("policy"), version, authorization).second != null) {
            recordLocalExit(c, version, "restarted")
        }
    }

    private fun recordLocalExit(c: Context, version: Long, reason: String) {
        prefs(c).edit().putLong("exit_version", version).putString("exit_reason", reason)
            .putBoolean("exit_pending", true).commit()
    }

    private fun leaseSeconds(authorization: JSONObject) =
        authorization.optLong("lease_seconds").coerceIn(1, if (authorization.has("server_time")) 1800 else 300)

    @Synchronized
    fun renewal(c: Context, authorization: JSONObject?) {
        val current = active
        if (current == null) {
            if (prefs(c).contains("journal")) exit(c, "restarted")
            return
        }
        if (authorization == null || !kioskLeaseIsValid(current.version, current.deadline, SystemClock.elapsedRealtime(), authorization.optLong("version_id"))) {
            exit(c, "lease_expired")
            return
        }
        if (current.candidates.any { !eligible(c, it) }) {
            exit(c, "app_unavailable")
            return
        }
        val hash = authorization.optString("recovery_hash")
        if (!hash.matches(Regex("^[0-9a-f]{64}$")) || prefs(c).getString("used_recovery", "") == hash) {
            exit(c, "lease_expired")
            return
        }
        val duration = leaseSeconds(authorization) * 1000
        val next = current.copy(deadline = SystemClock.elapsedRealtime() + duration, recoveryHash = hash)
        if (!persistContinuation(c, next, authorization)) {
            exit(c, "lease_expired")
            return
        }
        active = next
        watch(c, next.deadline)
    }

    fun apply(c: Context, desired: JSONObject, version: Long, authorization: JSONObject?): Pair<String, String?> {
        val mode = desired.getString("mode")
        if (mode == "off") {
            clearPendingUnlock()
            exit(c)
            return actualMode(c) to if (prefs(c).contains("journal")) "restore_failed" else null
        }
        if (!DeviceOwnerSetup.isOwner(c) || !DeviceOwnerSetup.isAdminActive(c)) return "off" to "owner_required"
        val apps = desired.getJSONArray("packages")
        for (i in 0 until apps.length()) {
            val requirement = apps.getJSONObject(i).optString("availability", "ready")
            if (requirement != "ready") {
                exit(c)
                return actualMode(c) to requirement
            }
        }
        if (authorization?.optLong("version_id") != version || version == 0L) {
            exit(c, "lease_expired")
            return actualMode(c) to "recovery_or_lease_unavailable"
        }
        if (prefs(c).getLong("exit_version", 0L) == version) {
            clearPendingUnlock()
            return "off" to "version_exited"
        }
        val targets = (0 until apps.length()).map { i ->
            val item = apps.getJSONObject(i)
            Candidate(item.getString("package"), item.optString("signer"), item.optString("source", "catalog"),
                if (item.isNull("version_code")) null else item.getLong("version_code"))
        }
        val validCount = when (mode) {
            "single" -> targets.size == 1
            "multi" -> targets.size in 2..8
            else -> false
        }
        if (!validCount || targets.map { it.packageName }.toSet().size != targets.size || targets.any { !eligible(c, it) }) {
            exit(c, "app_unavailable")
            return actualMode(c) to "app_missing_suspended_or_ineligible"
        }
        if (Store.effectiveLocked || ScreenShareService.sessionId != 0L) {
            exit(c)
            return "off" to "device_busy"
        }
        val hash = authorization.optString("recovery_hash")
        if (!hash.matches(Regex("^[0-9a-f]{64}$")) || prefs(c).getString("used_recovery", "") == hash) {
            exit(c)
            return "off" to "recovery_or_lease_unavailable"
        }
        if (active?.version == version && actualMode(c) == mode) {
            renewal(c, authorization)
            return actualMode(c) to null
        }
        exit(c)
        if (prefs(c).contains("journal")) return "off" to "restore_failed"
        val keyguard = c.getSystemService(KeyguardManager::class.java)
        if (isSecureKeyguardBlockingKiosk(keyguard.isDeviceLocked, keyguard.isKeyguardLocked, keyguard.isDeviceSecure)) {
            pendingUnlockVersion = version
            return "off" to "waiting_for_unlock"
        }
        if (locked(c)) return "off" to "device_busy"

        val features = desired.getJSONArray("features")
        val flags = if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.P) {
            (0 until features.length()).fold(DevicePolicyManager.LOCK_TASK_FEATURE_HOME) { mask, i ->
                mask or when (features.getString(i)) {
                    "overview" -> DevicePolicyManager.LOCK_TASK_FEATURE_OVERVIEW
                    "notifications" -> DevicePolicyManager.LOCK_TASK_FEATURE_NOTIFICATIONS
                    "system_info" -> DevicePolicyManager.LOCK_TASK_FEATURE_SYSTEM_INFO
                    "global_actions" -> DevicePolicyManager.LOCK_TASK_FEATURE_GLOBAL_ACTIONS
                    else -> 0
                }
            }
        } else {
            0
        }
        val session = Session(version, mode, targets, flags, hash,
            SystemClock.elapsedRealtime() + leaseSeconds(authorization) * 1000)
        return try {
            if (!persistContinuation(c, session, authorization)) return "off" to "recovery_storage_failed"
            start(c, session)
            repeat(if (restoring.get()) 60 else 25) {
                if (actualMode(c) == mode) {
                    clearPendingUnlock()
                    return mode to null
                }
                Thread.sleep(200)
            }
            exit(c, "app_unavailable")
            actualMode(c) to "lock_task_not_active"
        } catch (_: Exception) {
            exit(c, "app_unavailable")
            actualMode(c) to "platform_rejected"
        }
    }

    private fun locked(c: Context): Boolean =
        c.getSystemService(ActivityManager::class.java).lockTaskModeState == ActivityManager.LOCK_TASK_MODE_LOCKED

    fun actualMode(c: Context): String {
        val current = active ?: return "off"
        val dpm = DeviceOwnerSetup.dpm(c)
        val admin = DeviceOwnerSetup.admin(c)
        val featuresOk = if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.P) {
            dpm.getLockTaskFeatures(admin) == current.features
        } else {
            true
        }
        val verified = locked(c) && featuresOk
            && dpm.getLockTaskPackages(admin).toSet() == (current.candidates.map { it.packageName } + c.packageName).toSet()
        return if (verified) current.mode else "off"
    }

    @Synchronized
    private fun start(c: Context, session: Session) {
        val dpm = DeviceOwnerSetup.dpm(c)
        val component = DeviceOwnerSetup.admin(c)
        val saved = JSONObject().put("version", session.version)
            .put("packages", JSONArray(dpm.getLockTaskPackages(component).toList()))
            .put("features", if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.P) dpm.getLockTaskFeatures(component) else 0)
        check(prefs(c).edit().putString("journal", saved.toString()).commit())
        active = session
        watch(c, session.deadline)
        c.packageManager.setComponentEnabledSetting(home(c), PackageManager.COMPONENT_ENABLED_STATE_ENABLED, PackageManager.DONT_KILL_APP)
        dpm.setLockTaskPackages(component, (session.candidates.map { it.packageName } + c.packageName).toTypedArray())
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.P) {
            dpm.setLockTaskFeatures(component, session.features)
        }
        val filter = IntentFilter(Intent.ACTION_MAIN).apply {
            addCategory(Intent.CATEGORY_HOME)
            addCategory(Intent.CATEGORY_DEFAULT)
        }
        dpm.addPersistentPreferredActivity(component, filter, home(c))
        c.startActivity(Intent(c, ManagedKioskActivity::class.java).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK))
    }


    @Synchronized
    fun exit(c: Context, reason: String? = null) {
        clearPendingUnlock()
        val journal = prefs(c)
        val raw = journal.getString("journal", null) ?: return
        val saved = JSONObject(raw)
        val version = saved.getLong("version")
        if (reason != null) recordLocalExit(c, version, reason)
        runCatching { Store.saveKioskContinuation("") }
        active = null
        val success = runCatching {
            val admin = DeviceOwnerSetup.admin(c)
            val dpm = DeviceOwnerSetup.dpm(c)
            val prior = saved.getJSONArray("packages")
            dpm.setLockTaskPackages(admin, emptyArray())
            dpm.clearPackagePersistentPreferredActivities(admin, c.packageName)
            c.packageManager.setComponentEnabledSetting(home(c), PackageManager.COMPONENT_ENABLED_STATE_DISABLED, PackageManager.DONT_KILL_APP)
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.P) {
                dpm.setLockTaskFeatures(admin, saved.getInt("features"))
            }
            dpm.setLockTaskPackages(admin, Array(prior.length()) { prior.getString(it) })
        }.isSuccess
        if (success) {
            journal.edit().remove("journal").commit()
            c.getSystemService(AlarmManager::class.java).cancel(alarm(c))
        } else {
            watch(c, SystemClock.elapsedRealtime() + 10_000)
        }
    }

    @Synchronized
    fun administratorExit(c: Context, code: String): Boolean {
        val current = active ?: return false
        val state = prefs(c)
        val now = System.currentTimeMillis()
        if (SystemClock.elapsedRealtime() >= current.deadline || state.getLong("cooldown_until", 0L) > now ||
            state.getString("used_recovery", "") == current.recoveryHash) return false
        if (!kioskRecoveryMatches(current.recoveryHash, code)) {
            val attempts = state.getInt("failed_attempts", 0) + 1
            state.edit().putInt("failed_attempts", attempts % 5)
                .putLong("cooldown_until", if (attempts >= 5) now + 30_000L else 0L).commit()
            return false
        }
        if (!state.edit().putString("used_recovery", current.recoveryHash)
                .putInt("failed_attempts", 0).putLong("cooldown_until", 0L).commit()) return false
        exit(c, "administrator")
        return !prefs(c).contains("journal")
    }

    fun check(c: Context) {
        if (restoring.get()) return
        val current = active
        if (current == null) {
            if (prefs(c).contains("journal")) {
                val context = c.applicationContext
                Thread { restoreAfterUnlock(context) }.start()
            }
        } else if (SystemClock.elapsedRealtime() >= current.deadline || Store.effectiveLocked || !Store.hasManagedEnrollment) {
            exit(c, "lease_expired")
        } else if (current.candidates.any { !eligible(c, it) }) {
            exit(c, "app_unavailable")
        }
    }

    fun watchdog(c: Context) {
        check(c)
        active?.let { watch(c, it.deadline) }
    }

    private fun alarm(c: Context) = PendingIntent.getBroadcast(c, 0,
        Intent(c, KioskWatchdogReceiver::class.java), PendingIntent.FLAG_IMMUTABLE)

    private fun watch(c: Context, deadline: Long) {
        val context = c.applicationContext
        context.getSystemService(AlarmManager::class.java).setAndAllowWhileIdle(AlarmManager.ELAPSED_REALTIME_WAKEUP, deadline, alarm(context))
        handler.removeCallbacksAndMessages(this)
        handler.postAtTime({ watchdog(context) }, this, android.os.SystemClock.uptimeMillis() +
            (deadline - SystemClock.elapsedRealtime()).coerceAtLeast(1))
    }
}

class KioskWatchdogReceiver : BroadcastReceiver() {
    override fun onReceive(context: Context, intent: Intent) {
        if (intent.action == Intent.ACTION_LOCKED_BOOT_COMPLETED) {
            return
        }
        if (intent.action == Intent.ACTION_BOOT_COMPLETED || intent.action == Intent.ACTION_USER_UNLOCKED) {
            val pending = goAsync()
            Thread {
                try { ManagedKiosk.restoreAfterUnlock(context) } finally { pending.finish() }
            }.start()
        } else {
            ManagedKiosk.watchdog(context)
        }
    }
}

class ManagedKioskActivity : android.app.Activity() {
    private var firstResume = true

    override fun onCreate(state: android.os.Bundle?) {
        super.onCreate(state)
        ManagedKiosk.check(this)
        val session = ManagedKiosk.active
        if (session == null) {
            finish()
            return
        }
        val box = android.widget.LinearLayout(this).apply {
            orientation = android.widget.LinearLayout.VERTICAL
            setPadding(48, 40, 48, 40)
        }
        box.addView(android.widget.TextView(this).apply {
            text = if (session.mode == "single") "Single-app kiosk" else "Multi-app kiosk"
            textSize = 24f
        })
        session.candidates.forEach { item ->
            val label = EnterprisePackages.installed(this, item.packageName)?.applicationInfo?.loadLabel(packageManager)
            box.addView(android.widget.Button(this).apply {
                text = label ?: item.packageName
                setOnClickListener { open(item) }
            })
        }
        box.addView(android.widget.Button(this).apply {
            text = "Administrator exit"
            setOnClickListener { recovery() }
        })
        setContentView(box)
    }

    override fun onResume() {
        super.onResume()
        ManagedKiosk.check(this)
        val current = ManagedKiosk.active
        if (current == null) {
            finish()
            return
        }
        if (!firstResume) return
        firstResume = false
        val state = getSystemService(ActivityManager::class.java).lockTaskModeState
        if (state == ActivityManager.LOCK_TASK_MODE_NONE &&
            DeviceOwnerSetup.dpm(this).isLockTaskPermitted(packageName)
        ) {
            runCatching { startLockTask() }.onFailure {
                ManagedKiosk.exit(this, "app_unavailable")
                finish()
                return
            }
        }
        if (current.mode == "single" && !intent.action.orEmpty().equals(Intent.ACTION_MAIN)) {
            open(current.candidates.single())
        }
    }

    private fun open(item: ManagedKiosk.Candidate) {
        if (!ManagedKiosk.eligible(this, item)) {
            ManagedKiosk.exit(this, "app_unavailable")
            finish()
            return
        }
        val intent = packageManager.getLaunchIntentForPackage(item.packageName) ?: return
        val options = ActivityOptions.makeBasic().apply {
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.P) {
                setLockTaskEnabled(true)
            }
        }
        runCatching { startActivity(intent, options.toBundle()) }.onFailure {
            ManagedKiosk.exit(this, "app_unavailable")
            finish()
        }
    }

    private fun recovery() {
        val input = android.widget.EditText(this).apply {
            hint = "Recovery code"
            inputType = android.text.InputType.TYPE_CLASS_TEXT or android.text.InputType.TYPE_TEXT_VARIATION_PASSWORD
        }
        android.app.AlertDialog.Builder(this).setTitle("Administrator exit").setView(input)
            .setNegativeButton("Cancel", null)
            .setPositiveButton("Exit kiosk") { _, _ ->
                if (ManagedKiosk.administratorExit(this, input.text.toString())) {
                    finish()
                } else {
                    android.widget.Toast.makeText(this, "Recovery code rejected", android.widget.Toast.LENGTH_SHORT).show()
                }
                input.text.clear()
            }.show()
    }
}



internal fun isSecureKeyguardBlockingKiosk(
    isDeviceLocked: Boolean,
    isKeyguardLocked: Boolean,
    isDeviceSecure: Boolean
): Boolean = isDeviceLocked || (isKeyguardLocked && isDeviceSecure)

internal fun kioskLeaseIsValid(version: Long, deadline: Long, now: Long, authorizedVersion: Long?) =
    version > 0 && version == authorizedVersion && now < deadline

internal fun kioskRecoveryMatches(expected: String, code: String): Boolean {
    val normalized = code.trim().lowercase(java.util.Locale.ROOT)
    if (!normalized.matches(Regex("^[0-9a-f]{32}$"))) return false
    val digest = MessageDigest.getInstance("SHA-256").digest(normalized.toByteArray())
        .joinToString("") { "%02x".format(it) }
    return MessageDigest.isEqual(digest.toByteArray(), expected.toByteArray())
}
