package com.company.deviceagent

import android.app.PendingIntent
import android.content.Context
import android.content.Intent
import android.content.pm.PackageInstaller
import android.os.Build
import okhttp3.OkHttpClient
import okhttp3.Request
import org.json.JSONObject
import java.io.File
import java.security.MessageDigest
import java.util.concurrent.TimeUnit

object AppDeployer {
    private val http = OkHttpClient.Builder()
        .connectTimeout(15, TimeUnit.SECONDS)
        .readTimeout(120, TimeUnit.SECONDS)
        .build()

    fun install(c: Context, payload: JSONObject?): Pair<String, String> {
        if (!DeviceOwnerSetup.isOwner(c)) {
            return "failed" to "Device Owner required for managed app install"
        }
        val url = payload?.optString("download_url", "")?.trim() ?: ""
        val expectedSha = payload?.optString("sha256", "")?.trim()?.lowercase() ?: ""
        val pkgName = payload?.optString("package_id", "")?.trim() ?: ""
        if (!Api.isHttps(url)) return "failed" to "download_url must use HTTPS"
        if (!expectedSha.matches(Regex("^[a-f0-9]{64}$"))) return "failed" to "Invalid sha256"
        if (pkgName.equals(c.packageName, ignoreCase = true)) {
            return "failed" to "Cannot overwrite monitoring agent via managed apps"
        }

        val tmpApk = File(c.cacheDir, "managed_app_${System.currentTimeMillis()}.apk")
        return try {
            val req = Request.Builder().url(url).get().build()
            http.newCall(req).execute().use { res ->
                if (!res.isSuccessful) return "failed" to "Download failed: HTTP ${res.code}"
                val body = res.body ?: return "failed" to "Empty APK response"
                tmpApk.outputStream().use { out -> body.byteStream().copyTo(out) }
            }

            val digest = MessageDigest.getInstance("SHA-256")
            tmpApk.inputStream().use { inp ->
                val buf = ByteArray(8192)
                while (true) {
                    val read = inp.read(buf)
                    if (read <= 0) break
                    digest.update(buf, 0, read)
                }
            }
            val actualSha = digest.digest().joinToString("") { "%02x".format(it) }
            if (actualSha != expectedSha) {
                return "failed" to "SHA-256 mismatch"
            }

            val installer = c.packageManager.packageInstaller
            val params = PackageInstaller.SessionParams(PackageInstaller.SessionParams.MODE_FULL_INSTALL)
            if (Build.VERSION.SDK_INT >= 31) {
                params.setRequireUserAction(PackageInstaller.SessionParams.USER_ACTION_NOT_REQUIRED)
            }
            val sessionId = installer.createSession(params)
            installer.openSession(sessionId).use { session ->
                session.openWrite("app.apk", 0, tmpApk.length()).use { out ->
                    tmpApk.inputStream().use { inp -> inp.copyTo(out) }
                    session.fsync(out)
                }
                val flags = if (Build.VERSION.SDK_INT >= 31) PendingIntent.FLAG_MUTABLE else 0
                val pi = PendingIntent.getBroadcast(
                    c,
                    sessionId,
                    Intent("com.company.deviceagent.INSTALL_STATUS").setPackage(c.packageName),
                    flags
                )
                session.commit(pi.intentSender)
            }
            "success" to "PackageInstaller install committed for $pkgName"
        } catch (e: Exception) {
            "failed" to "Install failed: ${e.message ?: "error"}"
        } finally {
            tmpApk.delete()
        }
    }

    fun uninstall(c: Context, payload: JSONObject?): Pair<String, String> {
        if (!DeviceOwnerSetup.isOwner(c)) {
            return "failed" to "Device Owner required for managed app uninstall"
        }
        val pkgName = payload?.optString("package_id", "")?.trim() ?: ""
        val managedAppId = payload?.optLong("managed_app_id", 0L) ?: 0L
        if (managedAppId <= 0L || pkgName.isEmpty()) {
            return "failed" to "Uninstall requires a managed_app_id from catalog"
        }
        if (pkgName.equals(c.packageName, ignoreCase = true)) {
            return "failed" to "Uninstalling the monitoring agent is forbidden"
        }
        return try {
            val flags = if (Build.VERSION.SDK_INT >= 31) PendingIntent.FLAG_MUTABLE else 0
            val pi = PendingIntent.getBroadcast(
                c,
                pkgName.hashCode(),
                Intent("com.company.deviceagent.UNINSTALL_STATUS").setPackage(c.packageName),
                flags
            )
            c.packageManager.packageInstaller.uninstall(pkgName, pi.intentSender)
            "success" to "PackageInstaller uninstall requested for $pkgName"
        } catch (e: Exception) {
            "failed" to "Uninstall failed: ${e.message ?: "error"}"
        }
    }
}
