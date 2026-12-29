package com.company.deviceagent

import android.content.Context
import android.content.SharedPreferences
import androidx.security.crypto.EncryptedSharedPreferences
import androidx.security.crypto.MasterKey

/** Token + agent state in Keystore-backed EncryptedSharedPreferences (Windows agent used plain config.json). */
object Store {
    private lateinit var sp: SharedPreferences

    fun init(c: Context) {
        val app = c.applicationContext
        val key = MasterKey.Builder(app).setKeyScheme(MasterKey.KeyScheme.AES256_GCM).build()
        sp = EncryptedSharedPreferences.create(
            app, "agent_secure", key,
            EncryptedSharedPreferences.PrefKeyEncryptionScheme.AES256_SIV,
            EncryptedSharedPreferences.PrefValueEncryptionScheme.AES256_GCM
        )
        migrateLegacyServerUrl()
    }

    private fun migrateLegacyServerUrl() {
        val current = serverUrl.trim()
        val target = BuildConfig.SERVER_URL.trim().trimEnd('/')
        if (enrolled && !hasManagedEnrollment && target.startsWith("https://", ignoreCase = true) &&
            (current.contains("52.66.178.114") ||
                current.contains("deicemonitoring.duckdns.org") ||
                !current.startsWith("https://", ignoreCase = true))
        ) {
            serverUrl = target
        }
    }

    private fun s(k: String) = sp.getString(k, "") ?: ""
    private fun s(k: String, v: String) = sp.edit().putString(k, v).apply()
    private fun l(k: String) = sp.getLong(k, 0L)
    private fun l(k: String, v: Long) = sp.edit().putLong(k, v).apply()

    var serverUrl: String get() = s("server"); set(v) = s("server", v)
    var deviceToken: String get() = s("token"); set(v) = s("token", v)
    var deviceUid: String get() = s("uid"); set(v) = s("uid", v)
    var deviceUser: String get() = s("user"); set(v) = s("user", v)
    var managementOrganization: String get() = s("management_organization"); set(v) = s("management_organization", v)
    var managementState: String get() = s("management_state"); set(v) = s("management_state", v)
    val hasManagedEnrollment get() = managementState.isNotBlank()

    fun saveManagedEnrollment(server: String, token: String, uid: String): Boolean =
        sp.edit()
            .putString("server", server)
            .putString("token", token)
            .putString("uid", uid)
            .putString("management_state", "awaiting_check_in")
            .commit()

    var pendingServer: String get() = s("p_server"); set(v) = s("p_server", v)
    var pendingToken: String get() = s("p_token"); set(v) = s("p_token", v)
    var openPkg: String get() = s("open_pkg"); set(v) = s("open_pkg", v)
    var lockMessage: String get() = s("lock_msg"); set(v) = s("lock_msg", v)
    var graceLockMessage: String get() = s("grace_lock_msg"); set(v) = s("grace_lock_msg", v)
    var openStart: Long get() = l("open_start"); set(v) = l("open_start", v)
    var usageCursor: Long get() = l("usage_cursor"); set(v) = l("usage_cursor", v)
    var idleStart: Long get() = l("idle_start"); set(v) = l("idle_start", v)
    val websitePolicy: String get() = s("website_policy")
    fun saveWebsitePolicy(value: String): Boolean = sp.edit().putString("website_policy", value).commit()

    val appRestrictionSnapshot: String get() = s("app_restriction_snapshot")
    fun saveAppRestrictionSnapshot(value: String): Boolean =
        sp.edit().putString("app_restriction_snapshot", value).commit()

    val kioskContinuation: String get() = s("kiosk_continuation")
    fun saveKioskContinuation(value: String): Boolean = sp.edit().putString("kiosk_continuation", value).commit()

    val enterpriseAppJournal: String get() = s("enterprise_app_journal")
    fun saveEnterpriseAppJournal(value: String): Boolean =
        sp.edit().putString("enterprise_app_journal", value).commit()

    var browserToken: String get() = s("work_browser_token"); set(v) = s("work_browser_token", v)
    var downloadCursorMs: Long get() = l("download_cursor_ms"); set(v) = l("download_cursor_ms", v)
    var browserHeldReportsJson: String get() = s("work_browser_held_reports"); set(v) = s("work_browser_held_reports", v)
    var browserQueueBinding: String get() = s("work_browser_queue_binding"); set(v) = s("work_browser_queue_binding", v)
    var browserQueueJson: String get() = s("work_browser_queue"); set(v) = s("work_browser_queue", v)
    var workDownloadsJson: String get() = s("work_downloads"); set(v) = s("work_downloads", v)
    var pendingRestart: String
        get() = s("pending_restart")
        set(v) { sp.edit().putString("pending_restart", v).commit() }

    fun rememberRestart(value: String): Boolean =
        sp.edit().putString("pending_restart", value).commit()

    /** Server-reconciled admin lock (never set by local grace timeout). */
    var adminLocked: Boolean
        get() = sp.getBoolean("admin_locked", false)
        set(v) { sp.edit().putBoolean("admin_locked", v).commit() }

    /** Separate local offline-grace lock (cleared only on server heartbeat success or offline unlock). */
    var graceLocked: Boolean
        get() = sp.getBoolean("grace_locked", false)
        set(v) { sp.edit().putBoolean("grace_locked", v).commit() }

    /** Tracks whether the last server heartbeat / reachability check succeeded (controls offline card visibility). */
    var serverReachable: Boolean
        get() = sp.getBoolean("server_reachable", true)
        set(v) { sp.edit().putBoolean("server_reachable", v).commit() }

    val effectiveLocked: Boolean get() = adminLocked || graceLocked

    /**
     * Symmetric HMAC-SHA256 secret stored in Keystore-backed EncryptedSharedPreferences.
     * Production upgrade note: replace with pinned Ed25519 verification public key.
     */
    var deviceSecret: String
        get() = sp.getString("device_secret", "") ?: ""
        set(v) { sp.edit().putString("device_secret", v).commit() }

    var offlineGraceLockEnabled: Boolean
        get() = sp.getBoolean("offline_grace_lock_enabled", false)
        set(v) { sp.edit().putBoolean("offline_grace_lock_enabled", v).commit() }

    var offlineGraceSeconds: Int
        get() = sp.getInt("offline_grace_seconds", OfflineUnlockPolicy.DEFAULT_OFFLINE_GRACE_SECONDS)
            .let { if (it > 0) it else OfflineUnlockPolicy.DEFAULT_OFFLINE_GRACE_SECONDS }
        set(v) {
            val safe = if (v > 0) v else OfflineUnlockPolicy.DEFAULT_OFFLINE_GRACE_SECONDS
            sp.edit().putInt("offline_grace_seconds", safe).commit()
        }

    var lastSuccessfulHeartbeatAt: Long
        get() = sp.getLong("last_hb_ok_at", 0L)
        set(v) { sp.edit().putLong("last_hb_ok_at", v).commit() }

    var offlineChallenge: String
        get() = sp.getString("offline_challenge", "") ?: ""
        set(v) { sp.edit().putString("offline_challenge", v).commit() }

    var offlineFailedAttempts: Int
        get() = sp.getInt("offline_failed_attempts", 0)
        set(v) { sp.edit().putInt("offline_failed_attempts", v).commit() }

    var offlineLockoutUntilMs: Long
        get() = sp.getLong("offline_lockout_until", 0L)
        set(v) { sp.edit().putLong("offline_lockout_until", v).commit() }

    var batteryPromptShown: Boolean
        get() = sp.getBoolean("battery_prompt_shown", false)
        set(v) { sp.edit().putBoolean("battery_prompt_shown", v).commit() }

    var supportConsentVersion: Int
        get() = sp.getInt("support_consent_version", 0)
        set(value) { sp.edit().putInt("support_consent_version", value).apply() }

    var consentVersion: Int
        get() = sp.getInt("consent_version", 0)
        set(value) { sp.edit().putInt("consent_version", value).commit() }

    var consentValid: Boolean
        get() = sp.getBoolean("consent_valid", false)
        set(value) { sp.edit().putBoolean("consent_valid", value).commit() }

    val enrolled: Boolean get() = deviceToken.isNotEmpty()

    /** Handled command ids (max 500) so a command never runs twice - same idea as executed_commands.json. */
    fun wasExecuted(id: Long) = s("executed").split(',').contains(id.toString())
    fun markExecuted(id: Long) {
        val list = s("executed").split(',').filter { it.isNotBlank() } + id.toString()
        s("executed", list.takeLast(500).joinToString(","))
    }

    fun clearEnrollment(preserveBrowserReports: Boolean = false) {
        if (preserveBrowserReports) BrowserEventQueue.suspendReporting() else BrowserEventQueue.clear()
        managementState = ""
        deviceToken = ""
        deviceUid = ""
        pendingRestart = ""
        supportConsentVersion = 0
        deviceSecret = ""
        adminLocked = false
        graceLocked = false
        offlineGraceLockEnabled = false
        serverReachable = true
        graceLockMessage = ""
        offlineChallenge = ""
        offlineFailedAttempts = 0
        offlineLockoutUntilMs = 0L
        lastSuccessfulHeartbeatAt = 0L
    }
}
