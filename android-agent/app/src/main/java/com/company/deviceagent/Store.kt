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
    }

    private fun s(k: String) = sp.getString(k, "") ?: ""
    private fun s(k: String, v: String) = sp.edit().putString(k, v).apply()
    private fun l(k: String) = sp.getLong(k, 0L)
    private fun l(k: String, v: Long) = sp.edit().putLong(k, v).apply()

    var serverUrl: String get() = s("server"); set(v) = s("server", v)
    var deviceToken: String get() = s("token"); set(v) = s("token", v)
    var deviceUid: String get() = s("uid"); set(v) = s("uid", v)
    var deviceUser: String get() = s("user"); set(v) = s("user", v)
    var pendingServer: String get() = s("p_server"); set(v) = s("p_server", v)
    var pendingToken: String get() = s("p_token"); set(v) = s("p_token", v)
    var openPkg: String get() = s("open_pkg"); set(v) = s("open_pkg", v)
    var lockMessage: String get() = s("lock_msg"); set(v) = s("lock_msg", v)
    var openStart: Long get() = l("open_start"); set(v) = l("open_start", v)
    var usageCursor: Long get() = l("usage_cursor"); set(v) = l("usage_cursor", v)
    var idleStart: Long get() = l("idle_start"); set(v) = l("idle_start", v)
    var lastAppsSync: Long get() = l("apps_sync"); set(v) = l("apps_sync", v)
    var adminLocked: Boolean
        get() = sp.getBoolean("admin_locked", false)
        set(v) { sp.edit().putBoolean("admin_locked", v).commit() }
    var batteryPromptShown: Boolean
        get() = sp.getBoolean("battery_prompt_shown", false)
        set(v) { sp.edit().putBoolean("battery_prompt_shown", v).commit() }

    val enrolled: Boolean get() = deviceToken.isNotEmpty()

    /** Handled command ids (max 500) so a command never runs twice - same idea as executed_commands.json. */
    fun wasExecuted(id: Long) = s("executed").split(',').contains(id.toString())
    fun markExecuted(id: Long) {
        val list = s("executed").split(',').filter { it.isNotBlank() } + id.toString()
        s("executed", list.takeLast(500).joinToString(","))
    }

    fun clearEnrollment() { deviceToken = ""; deviceUid = "" }
}
