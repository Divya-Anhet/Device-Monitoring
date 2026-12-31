package com.company.deviceagent

import android.app.PendingIntent
import android.content.BroadcastReceiver
import android.content.Context
import android.content.Intent
import android.content.pm.ApplicationInfo
import android.content.pm.PackageInfo
import android.content.pm.PackageInstaller
import android.content.pm.PackageManager
import android.net.Uri
import android.os.Build
import android.provider.Settings
import org.json.JSONObject
import java.io.File
import java.security.MessageDigest
import java.util.UUID
import java.util.concurrent.ConcurrentHashMap
import java.util.concurrent.CountDownLatch
import java.util.concurrent.TimeUnit

class ManagedPackageResultReceiver : BroadcastReceiver() {
    override fun onReceive(context: Context, intent: Intent) {
        val key = intent.data?.lastPathSegment ?: return
        val result = waiting[key] ?: return
        result.status = intent.getIntExtra(PackageInstaller.EXTRA_STATUS, PackageInstaller.STATUS_FAILURE)
        result.done.countDown()
    }

    internal class Result {
        val done = CountDownLatch(1)
        @Volatile var status = PackageInstaller.STATUS_FAILURE
    }

    companion object {
        internal val waiting = ConcurrentHashMap<String, Result>()
    }
}

internal object EnterprisePackages {
    private val PACKAGE_FLAGS = if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.P) {
        PackageManager.GET_SIGNING_CERTIFICATES
    } else {
        @Suppress("DEPRECATION")
        PackageManager.GET_SIGNATURES
    }
    private val fingerprint = Regex("^[0-9a-f]{64}$")

    internal fun packageFlags(): Int = PACKAGE_FLAGS

    @Suppress("DEPRECATION")
    internal fun versionCodeOf(info: PackageInfo): Long =
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.P) info.longVersionCode else info.versionCode.toLong()

    internal fun isSuspendedCompat(c: Context, pkg: String): Boolean? =
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.Q) c.packageManager.isPackageSuspended(pkg) else null

    fun runOne(context: Context): Boolean {
        val token = Store.deviceToken
        val identity = Store.serverUrl + "|" + Store.deviceUid + "|" +
            MessageDigest.getInstance("SHA-256").digest(token.toByteArray()).joinToString("") { "%02x".format(it) }
        val saved = Store.enterpriseAppJournal.takeIf { it.isNotBlank() }?.let(::JSONObject)
        if (saved?.optString("identity") == identity) {
            val command = saved.getJSONObject("command")
            val outcome = saved.optJSONObject("result") ?: observe(context, command, "state_mismatch", reconcile = true)
            return deliver(token, identity, command, outcome)
        }
        val response = Api.pollEnterpriseApp()
        val command = response.json?.optJSONObject("command") ?: return false
        if (!response.ok || token != Store.deviceToken || !DeviceOwnerSetup.isOwner(context)) return false
        val id = command.getLong("id")
        if (!Store.saveEnterpriseAppJournal(JSONObject().put("identity", identity)
                .put("command", command).toString())) return false
        val pkg = command.getString("package_id")
        val signer = command.getString("signer_sha256")
        val expectedVersion = command.getLong("version_code")
        val action = command.getString("action")
        val reason = try {
            perform(context, id, pkg, signer, expectedVersion, command.getString("sha256"), action)
        } catch (_: Exception) {
            "installer"
        }
        return deliver(token, identity, command, observe(context, command, reason))
    }

    private fun deliver(token: String, identity: String, command: JSONObject, outcome: JSONObject): Boolean {
        if (token != Store.deviceToken) return false
        if (!Store.saveEnterpriseAppJournal(JSONObject().put("identity", identity)
                .put("command", command).put("result", outcome).toString())) return false
        val response = Api.reportEnterpriseApp(command.getLong("id"), outcome)
        // 409 is the authenticated terminal response for a superseded command.
        if (response.code == 204 || response.code == 409) {
            return Store.saveEnterpriseAppJournal("")
        }
        return false
    }

    private fun observe(context: Context, command: JSONObject, outcome: String, reconcile: Boolean = false): JSONObject {
        val pkg = command.getString("package_id")
        val signer = command.getString("signer_sha256")
        val action = command.getString("action")
        val expectedVersion = command.getLong("version_code")
        val packageState = installed(context, pkg)
        val matching = packageState?.let { signerMatches(it, signer) } ?: false
        val suspended = packageState?.let { isSuspendedCompat(context, pkg) }
        val installedVer = packageState?.let { versionCodeOf(it) }
        val verified = verifiedEnterprisePackageState(
            action, packageState != null, matching, installedVer, expectedVersion, suspended
        )
        val reason = when {
            reconcile && verified -> "verified"
            outcome == "verified" && !verified -> "state_mismatch"
            else -> outcome
        }
        return JSONObject().put("reason", reason).put("installed", packageState != null)
            .put("signer_matches", matching).put("version_code", installedVer ?: JSONObject.NULL)
            .put("suspended", suspended ?: JSONObject.NULL)
    }

    private fun perform(c: Context, id: Long, pkg: String, signer: String, version: Long, digest: String, action: String): String {
        if (protected(c, pkg, null)) return "protected"
        if (!fingerprint.matches(signer) || !fingerprint.matches(digest)) return "integrity"
        val state = installed(c, pkg)
        if (state != null && (protected(c, pkg, state) || !signerMatches(state, signer))) return "protected"
        val installer = c.packageManager.packageInstaller
        return when (action) {
            "install" -> {
                if (state != null && versionCodeOf(state) == version) return "verified"
                if (state != null && versionCodeOf(state) > version) return "state_mismatch"
                val file = File.createTempFile("enterprise-", ".apk", c.cacheDir)
                try {
                    if (!Api.downloadEnterpriseApp(id, file, digest)) return "integrity"
                    @Suppress("DEPRECATION")
                    val archive = c.packageManager.getPackageArchiveInfo(file.path, PACKAGE_FLAGS)
                    if (archive == null || archive.packageName != pkg || versionCodeOf(archive) != version
                        || !signerMatches(archive, signer) || protected(c, pkg, archive)
                    ) return "integrity"
                    val params = PackageInstaller.SessionParams(PackageInstaller.SessionParams.MODE_FULL_INSTALL)
                    params.setAppPackageName(pkg)
                    if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.S) {
                        params.setRequireUserAction(PackageInstaller.SessionParams.USER_ACTION_NOT_REQUIRED)
                    }
                    val sessionId = installer.createSession(params)
                    var committed = false
                    try {
                        installer.openSession(sessionId).use { session ->
                            session.openWrite("base.apk", 0, file.length()).use { output ->
                                file.inputStream().use { it.copyTo(output) }
                                session.fsync(output)
                            }
                            awaitResult(c) {
                                session.commit(it.intentSender)
                                committed = true
                            }
                        }
                    } finally {
                        if (!committed) runCatching { installer.abandonSession(sessionId) }
                    }
                } finally {
                    file.delete()
                }
            }
            "uninstall" -> if (state == null) "verified" else awaitResult(c) { installer.uninstall(pkg, it.intentSender) }
            "block", "unblock" -> if (state != null && setSuspension(c, pkg, signer, action == "block")) "verified" else "protected"
            else -> "protected"
        }
    }

    internal fun restrictableApp(c: Context, pkg: String, state: PackageInfo): Boolean =
        KioskInventory.validPackageName(pkg) && !protected(c, pkg, state) &&
            c.packageManager.getLaunchIntentForPackage(pkg) != null

    fun setSuspension(c: Context, pkg: String, signer: String, suspend: Boolean): Boolean {
        if (Build.VERSION.SDK_INT < Build.VERSION_CODES.Q) return false
        if (protected(c, pkg, null)) return false
        val state = installed(c, pkg) ?: return true
        if (protected(c, pkg, state) || !signerMatches(state, signer)) return false
        if (c.packageManager.isPackageSuspended(pkg) == suspend) return true
        return DeviceOwnerSetup.dpm(c).setPackagesSuspended(DeviceOwnerSetup.admin(c), arrayOf(pkg), suspend).isEmpty() &&
            c.packageManager.isPackageSuspended(pkg) == suspend
    }

    private fun awaitResult(context: Context, run: (PendingIntent) -> Unit): String {
        val key = UUID.randomUUID().toString()
        val result = ManagedPackageResultReceiver.Result()
        ManagedPackageResultReceiver.waiting[key] = result
        val intent = Intent(context, ManagedPackageResultReceiver::class.java).setData(Uri.parse("dpc-result://local/$key"))
        val callback = PendingIntent.getBroadcast(context, 0, intent, PendingIntent.FLAG_MUTABLE)
        return try {
            run(callback)
            if (!result.done.await(45, TimeUnit.SECONDS)) return "installer"
            when (result.status) {
                PackageInstaller.STATUS_SUCCESS -> "verified"
                PackageInstaller.STATUS_PENDING_USER_ACTION -> "interactive_required"
                else -> "installer"
            }
        } finally {
            callback.cancel()
            ManagedPackageResultReceiver.waiting.remove(key)
        }
    }

    @Suppress("DEPRECATION")
    fun installed(c: Context, pkg: String): PackageInfo? = try {
        c.packageManager.getPackageInfo(pkg, PACKAGE_FLAGS)
    } catch (_: PackageManager.NameNotFoundException) {
        null
    }

    fun verifiedManagedTarget(context: Context, pkg: String, signer: String): PackageInfo? {
        val state = installed(context, pkg) ?: return null
        return state.takeIf { !protected(context, pkg, it) && signerMatches(it, signer) }
    }

    internal fun signerMatches(info: PackageInfo, approved: String): Boolean = signerFingerprint(info) == approved

    internal fun signerFingerprint(info: PackageInfo): String? {
        if (Build.VERSION.SDK_INT < Build.VERSION_CODES.P) return null
        val current = info.signingInfo?.apkContentsSigners?.singleOrNull() ?: return null
        val hash = MessageDigest.getInstance("SHA-256").digest(current.toByteArray()).joinToString("") { "%02x".format(it) }
        return hash
    }

    private fun protected(c: Context, pkg: String, info: PackageInfo?): Boolean {
        if (pkg == c.packageName || pkg == "android" || pkg.startsWith("com.android.") ||
            pkg.startsWith("com.google.android.") || pkg == "com.carriez.flutter_hbb") return true
        val flags = info?.applicationInfo?.flags ?: 0
        if ((flags and (ApplicationInfo.FLAG_SYSTEM or ApplicationInfo.FLAG_UPDATED_SYSTEM_APP)) != 0) return true
        return protectedRole(c, pkg)
    }

    internal fun protectedRole(c: Context, pkg: String): Boolean {
        val dpm = DeviceOwnerSetup.dpm(c)
        if (dpm.activeAdmins.orEmpty().any { it.packageName == pkg } ||
            dpm.getAlwaysOnVpnPackage(DeviceOwnerSetup.admin(c)) == pkg) return true
        if (c.getSystemService(android.telecom.TelecomManager::class.java)?.defaultDialerPackage == pkg) return true
        val home = Intent(Intent.ACTION_MAIN).addCategory(Intent.CATEGORY_HOME)
        if (c.packageManager.resolveActivity(home, PackageManager.MATCH_DEFAULT_ONLY)?.activityInfo?.packageName == pkg) return true
        val keyboard = Settings.Secure.getString(c.contentResolver, Settings.Secure.DEFAULT_INPUT_METHOD)
        return keyboard?.substringBefore('/') == pkg
    }
}



internal fun verifiedEnterprisePackageState(
    action: String, installed: Boolean, signerMatches: Boolean, version: Long?, expectedVersion: Long, suspended: Boolean?
): Boolean = when (action) {
    "install" -> installed && signerMatches && version == expectedVersion
    "uninstall" -> !installed
    "block" -> installed && signerMatches && suspended == true
    "unblock" -> installed && signerMatches && suspended == false
    else -> false
}
