package com.company.deviceagent

import android.app.Notification
import android.app.NotificationChannel
import android.app.NotificationManager
import android.app.PendingIntent
import android.content.Context
import android.content.Intent
import android.content.pm.PackageInstaller
import android.content.pm.PackageManager
import android.net.Uri
import android.os.Build
import android.provider.Settings
import android.util.Log
import okhttp3.OkHttpClient
import okhttp3.Request
import java.io.File
import java.util.concurrent.TimeUnit

object RustDeskHelper {
    private const val TAG = "DeviceAgent"
    const val RUSTDESK_PACKAGE = "com.carriez.flutter_hbb"
    const val RUSTDESK_FALLBACK_URL = "https://github.com/rustdesk/rustdesk/releases/latest"
    private const val REMOTE_NOTIF_CHANNEL = "remote_support"
    private const val REMOTE_NOTIF_ID = 4002

    fun showActiveSessionNotification(context: Context, adminName: String) {
        val nm = context.getSystemService(NotificationManager::class.java) ?: return
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
            val ch = NotificationChannel(
                REMOTE_NOTIF_CHANNEL,
                "Remote Support Session",
                NotificationManager.IMPORTANCE_HIGH
            )
            nm.createNotificationChannel(ch)
        }
        val n = Notification.Builder(context, REMOTE_NOTIF_CHANNEL)
            .setContentTitle("Remote support session active")
            .setContentText("Remote support session active by $adminName")
            .setSmallIcon(android.R.drawable.ic_menu_view)
            .setOngoing(true)
            .setAutoCancel(false)
            .build()
        nm.notify(REMOTE_NOTIF_ID, n)
    }

    fun clearActiveSessionNotification(context: Context) {
        context.getSystemService(NotificationManager::class.java)?.cancel(REMOTE_NOTIF_ID)
    }

    fun isInstalled(context: Context): Boolean {
        return try {
            context.packageManager.getPackageInfo(RUSTDESK_PACKAGE, 0)
            true
        } catch (_: PackageManager.NameNotFoundException) {
            false
        } catch (e: Exception) {
            Log.w(TAG, "RustDeskHelper.isInstalled check error: ${e.message}")
            false
        }
    }

    fun isAccessibilityEnabled(context: Context): Boolean {
        return try {
            val enabled = Settings.Secure.getInt(
                context.contentResolver,
                Settings.Secure.ACCESSIBILITY_ENABLED,
                0
            )
            if (enabled != 1) return false
            val services = Settings.Secure.getString(
                context.contentResolver,
                Settings.Secure.ENABLED_ACCESSIBILITY_SERVICES
            ) ?: return false
            services.split(':').any { it.contains(RUSTDESK_PACKAGE, ignoreCase = true) }
        } catch (e: Exception) {
            Log.w(TAG, "RustDeskHelper.isAccessibilityEnabled check error: ${e.message}")
            false
        }
    }

    fun isReady(context: Context): Boolean = isInstalled(context) && isAccessibilityEnabled(context)

    fun launch(context: Context): Boolean {
        val intent = context.packageManager.getLaunchIntentForPackage(RUSTDESK_PACKAGE) ?: return false
        intent.addFlags(Intent.FLAG_ACTIVITY_NEW_TASK)
        return try {
            context.startActivity(intent)
            true
        } catch (e: Exception) {
            Log.e(TAG, "Failed to launch RustDesk: ${e.message}", e)
            false
        }
    }

    fun openDownloadPage(context: Context, url: String = RUSTDESK_FALLBACK_URL) {
        val intent = Intent(Intent.ACTION_VIEW, Uri.parse(url))
            .addFlags(Intent.FLAG_ACTIVITY_NEW_TASK)
        runCatching { context.startActivity(intent) }
            .onFailure { Log.e(TAG, "Failed to open RustDesk download URL: ${it.message}") }
    }

    /**
     * Attempts to read RustDesk's local ID/password if accessible; on standard non-rooted
     * Android devices, app sandboxing prevents reading another app's private files, so this
     * returns null and the approval UI falls back to one-time manual copy during PoC.
     */
    fun tryReadLocalCredentials(context: Context): Pair<String?, String?> {
        return try {
            val ctx = context.createPackageContext(RUSTDESK_PACKAGE, 0)
            val prefs = ctx.getSharedPreferences("FlutterSharedPreferences", Context.MODE_PRIVATE)
            val id = prefs.getString("flutter.id", null)
                ?: prefs.getString("id", null)
            val pwd = prefs.getString("flutter.password", null)
                ?: prefs.getString("password", null)
            id?.takeIf { it.isNotBlank() } to pwd?.takeIf { it.isNotBlank() }
        } catch (_: Exception) {
            null to null
        }
    }

    /**
     * Silently installs RustDesk APK via PackageInstaller when Device Owner mode is active.
     */
    fun installSilentlyIfOwner(
        context: Context,
        apkUrl: String,
        onResult: (started: Boolean, message: String) -> Unit
    ) {
        if (!DeviceOwnerSetup.isOwner(context)) {
            onResult(false, "Device Owner is not active.")
            return
        }
        Thread {
            try {
                val client = OkHttpClient.Builder()
                    .connectTimeout(15, TimeUnit.SECONDS)
                    .readTimeout(60, TimeUnit.SECONDS)
                    .build()
                val req = Request.Builder().url(apkUrl).get().build()
                val apkFile = File(context.cacheDir, "rustdesk_install.apk")
                client.newCall(req).execute().use { resp ->
                    if (!resp.isSuccessful) {
                        onResult(false, "APK download failed (HTTP ${resp.code}).")
                        return@Thread
                    }
                    val body = resp.body ?: run {
                        onResult(false, "Empty APK response.")
                        return@Thread
                    }
                    apkFile.outputStream().use { out -> body.byteStream().copyTo(out) }
                }

                val pi = context.packageManager.packageInstaller
                val params = PackageInstaller.SessionParams(PackageInstaller.SessionParams.MODE_FULL_INSTALL)
                params.setAppPackageName(RUSTDESK_PACKAGE)
                val sessionId = pi.createSession(params)
                pi.openSession(sessionId).use { session ->
                    session.openWrite("rustdesk.apk", 0, apkFile.length()).use { out ->
                        apkFile.inputStream().use { input -> input.copyTo(out) }
                        session.fsync(out)
                    }
                    val intent = Intent("com.company.deviceagent.RUSTDESK_INSTALL_STATUS")
                        .setPackage(context.packageName)
                    val piFlag = PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_MUTABLE
                    val sender = PendingIntent.getBroadcast(context, sessionId, intent, piFlag).intentSender
                    session.commit(sender)
                }
                onResult(true, "Silent installation started.")
            } catch (e: Exception) {
                Log.e(TAG, "Silent RustDesk install failed: ${e.message}", e)
                onResult(false, e.message ?: "Silent install failed.")
            }
        }.start()
    }
}
