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

    data class Candidate(val packageName: String, val signer: String)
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
        val suspended = if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.Q) {
            c.packageManager.isPackageSuspended(candidate.packageName)
        } else {
            false
        }
        return EnterprisePackages.verifiedManagedTarget(c, candidate.packageName, candidate.signer) != null
            && !suspended
            && c.packageManager.getLaunchIntentForPackage(candidate.packageName) != null
    }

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
        if (!hash.matches(Regex("^[0-9a-f]{64}$"))) {
            exit(c, "lease_expired")
            return
        }
        val duration = authorization.optLong("lease_seconds").coerceIn(1, 300) * 1000
        val next = current.copy(deadline = SystemClock.elapsedRealtime() + duration, recoveryHash = hash)
        active = next
        watch(c, next.deadline)
    }

    fun apply(c: Context, desired: JSONObject, version: Long, authorization: JSONObject?): Pair<String, String?> {
        val mode = desired.getString("mode")
        if (mode == "off") {
            exit(c)
            return actualMode(c) to if (prefs(c).contains("journal")) "restore_failed" else null
        }
        if (authorization?.optLong("version_id") != version || version == 0L) {
            exit(c, "lease_expired")
            return actualMode(c) to "recovery_or_lease_unavailable"
        }
        if (prefs(c).getLong("exit_version", 0L) == version) return "off" to "version_exited"
        val apps = desired.getJSONArray("packages")
        val targets = (0 until apps.length()).map { i ->
            val item = apps.getJSONObject(i)
            Candidate(item.getString("package"), item.optString("signer"))
        }
        if (targets.isEmpty() || targets.any { !eligible(c, it) }) {
            exit(c, "app_unavailable")
            return actualMode(c) to "app_missing_suspended_or_ineligible"
        }
        if (Store.effectiveLocked || ScreenShareService.sessionId != 0L) {
            exit(c)
            return "off" to "device_busy"
        }
        val hash = authorization.optString("recovery_hash")
        if (!hash.matches(Regex("^[0-9a-f]{64}$"))) return "off" to "recovery_or_lease_unavailable"
        if (active?.version == version && actualMode(c) == mode) {
            renewal(c, authorization)
            return actualMode(c) to null
        }
        exit(c)
        if (prefs(c).contains("journal")) return "off" to "restore_failed"
        val keyguard = c.getSystemService(KeyguardManager::class.java)
        if (keyguard.isDeviceLocked || locked(c)) return "off" to "device_busy"

        val features = desired.getJSONArray("features")
        val flags = (0 until features.length()).fold(DevicePolicyManager.LOCK_TASK_FEATURE_HOME) { mask, i ->
            mask or when (features.getString(i)) {
                "overview" -> DevicePolicyManager.LOCK_TASK_FEATURE_OVERVIEW
                "notifications" -> DevicePolicyManager.LOCK_TASK_FEATURE_NOTIFICATIONS
                "system_info" -> DevicePolicyManager.LOCK_TASK_FEATURE_SYSTEM_INFO
                "global_actions" -> DevicePolicyManager.LOCK_TASK_FEATURE_GLOBAL_ACTIONS
                else -> 0
            }
        }
        val session = Session(version, mode, targets, flags, hash,
            SystemClock.elapsedRealtime() + authorization.optLong("lease_seconds").coerceIn(1, 300) * 1000)
        return try {
            start(c, session)
            repeat(25) {
                if (actualMode(c) == mode) return mode to null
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
        val journal = prefs(c)
        val raw = journal.getString("journal", null) ?: return
        val saved = JSONObject(raw)
        val version = saved.getLong("version")
        if (reason != null) {
            journal.edit().putLong("exit_version", version).putString("exit_reason", reason)
                .putBoolean("exit_pending", true).commit()
        }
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
        if (!kioskRecoveryMatches(current.recoveryHash, code)) return false
        exit(c, "administrator")
        return !prefs(c).contains("journal")
    }

    fun check(c: Context) {
        val current = active
        if (current == null) {
            if (prefs(c).contains("journal")) exit(c, "restarted")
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
        if (intent.action == Intent.ACTION_BOOT_COMPLETED || intent.action == Intent.ACTION_LOCKED_BOOT_COMPLETED) {
            ManagedKiosk.exit(context, "restarted")
        } else {
            ManagedKiosk.watchdog(context)
        }
    }
}

class ManagedKioskActivity : android.app.Activity() {
    private var firstResume = true
    private var attempts = 0
    private var cooldown = 0L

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
        if (SystemClock.elapsedRealtime() < cooldown) {
            android.widget.Toast.makeText(this, "Wait before retrying", android.widget.Toast.LENGTH_SHORT).show()
            return
        }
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
                    attempts++
                    if (attempts >= 5) {
                        attempts = 0
                        cooldown = SystemClock.elapsedRealtime() + 30_000
                    }
                    android.widget.Toast.makeText(this, "Recovery code rejected", android.widget.Toast.LENGTH_SHORT).show()
                }
                input.text.clear()
            }.show()
    }
}



internal fun kioskLeaseIsValid(version: Long, deadline: Long, now: Long, authorizedVersion: Long?) =
    version > 0 && version == authorizedVersion && now < deadline

internal fun kioskRecoveryMatches(expected: String, code: String): Boolean {
    val normalized = code.trim().lowercase(java.util.Locale.ROOT)
    if (!normalized.matches(Regex("^[0-9a-f]{32}$"))) return false
    val digest = MessageDigest.getInstance("SHA-256").digest(normalized.toByteArray())
        .joinToString("") { "%02x".format(it) }
    return MessageDigest.isEqual(digest.toByteArray(), expected.toByteArray())
}
