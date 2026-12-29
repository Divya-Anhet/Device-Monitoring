package com.company.deviceagent

import android.app.Activity
import android.app.ActivityManager
import android.app.Instrumentation
import android.graphics.Bitmap
import android.os.Bundle
import android.os.ParcelFileDescriptor
import org.json.JSONArray
import org.json.JSONObject
import java.io.File
import java.security.MessageDigest

/** Native Lock Task acceptance on a disposable, locally provisioned Device Owner emulator. */
class KioskSourcesInstrumentation : Instrumentation() {
    private lateinit var arguments: Bundle
    private val recoveryCodes = mutableMapOf<Long, String>()

    override fun onCreate(arguments: Bundle?) {
        super.onCreate(arguments)
        this.arguments = arguments ?: Bundle()
        start()
    }

    override fun onStart() {
        val result = Bundle()
        val c = targetContext
        var cleanup = false
        try {
            check(android.os.Build.HARDWARE == "ranchu" && android.os.Build.VERSION.SDK_INT == 34 &&
                BuildConfig.DEBUG && BuildConfig.SERVER_URL == "https://qa.example.test")
            check(DeviceOwnerSetup.isOwner(c) && DeviceOwnerSetup.isAdminActive(c))
            waitForIdleSync()
            runOnMainSync { Store.init(c) }
            check(Store.deviceUid.isBlank() || Store.deviceUid == "DEV-KIOSKQA1")
            Store.deviceUid = "DEV-KIOSKQA1"
            Store.managementState = "enrolled"
            cleanup = true
            val first = checkNotNull(arguments.getString("first"))
            val second = checkNotNull(arguments.getString("second"))
            check(first != second && KioskInventory.validPackageName(first) && KioskInventory.validPackageName(second))
            check(DeviceOwnerSetup.isOwner(c))

            ManagedKiosk.exit(c)
            val revision = android.os.SystemClock.elapsedRealtime().coerceAtLeast(1000L)
            val scenario = arguments.getString("scenario", "all")
            check(scenario in listOf("all", "single", "multi", "mixed", "restrictions", "prepare_reboot"))
            if (scenario == "restrictions") {
                val approved = entry("org.example.kiosklab1", "catalog")
                val blocked = "org.example.kiosklab2"
                val observed = JSONObject()
                val settings = JSONObject().put("app_rules", JSONArray()).put("max_screen_lock_seconds", 0)
                    .put("password_complexity", 0)
                for (key in listOf("disable_screen_capture", "disable_usb_data", "restrict_bluetooth_config",
                    "restrict_wifi_config", "restrict_app_install", "restrict_app_uninstall")) settings.put(key, false)
                try {
                    settings.put("app_inventory_policy", JSONObject().put("strict", true)
                        .put("approved", JSONArray().put(approved)).put("installed", JSONArray()).put("suspend_installed", false))
                    check(!EnterpriseSecurity.apply(c, settings, observed) && observed.getBoolean("application_rules_applied"))
                    check(c.packageManager.isPackageSuspended(blocked))
                    check(!c.packageManager.isPackageSuspended("org.example.kiosklab1"))
                    check(!c.packageManager.isPackageSuspended(c.packageName))
                } finally {
                    settings.remove("app_inventory_policy")
                    EnterpriseSecurity.apply(c, settings, JSONObject())
                }
                check(!c.packageManager.isPackageSuspended(blocked))
            }
            if (scenario == "prepare_reboot") {
                Store.deviceToken = "qa-kiosk-local-fixture"
                Store.serverUrl = BuildConfig.SERVER_URL
                val now = System.currentTimeMillis() / 1000
                val continuity = lease(revision).put("server_time", now).put("recovery_expires_at", now + 1800)
                check(ManagedKiosk.apply(c, policy("single", entry(first, "installed")), revision, continuity).first == "single")
                check(Store.kioskContinuation.isNotBlank())
                await("single app active before reboot") { locked() && foreground(first) }
                capture("DPC-AND-01_before_reboot.png")
                if (arguments.getString("wait_for_reboot") == "true") {
                    val signal = java.io.File(c.getExternalFilesDir(null), "DPC-AND-ready-to-reboot")
                    signal.writeText("LOCKED")
                    Thread.sleep(90_000)
                    error("The host did not reboot the emulator while the kiosk was active.")
                }
                cleanup = false
            }
            if (scenario == "all" || scenario == "single") {
                val single = policy("single", entry(first, "installed"))
                val wrong = policy("single", entry(first, "installed").put("signer", "0".repeat(64)))
                check(ManagedKiosk.apply(c, wrong, revision, lease(revision)).second != null)
                check(!locked())
                check(ManagedKiosk.apply(c, single, revision + 1, lease(revision + 1)).first == "single")
                await("single app in foreground") { foreground(first) }
                verifyPackages(first)
                tryUnapprovedSettings(first)
                capture("KIOSK-AND-01_single_installed.png")
                check(!ManagedKiosk.administratorExit(c, "0".repeat(32)))
                check(ManagedKiosk.administratorExit(c, recoveryCode(revision + 1)))
                await("single app recovery") { !locked() }
            }
            if (scenario == "all" || scenario == "multi") {
                val secondInstalled = entry(second, "installed")
                check(ManagedKiosk.apply(c, policy("multi", entry(first, "installed"), secondInstalled), revision + 2, lease(revision + 2)).first == "multi")
                verifyPackages(first, second)
                capture("KIOSK-AND-02_multi_installed.png")
                await("multi app launcher") { foreground(c.packageName) }
                selectPackage(first)
                shell("input keyevent KEYCODE_HOME")
                await("return to kiosk launcher") { foreground(c.packageName) }
                selectPackage(second)
                tryUnapprovedSettings(second)
                capture("KIOSK-AND-03_multi_second_app.png")
                check(ManagedKiosk.apply(c, policy("off"), revision + 3, null).first == "off")
                await("normal navigation") { !locked() }
            }
            if (scenario == "all" || scenario == "mixed") {
                val mixed = policy("multi", entry(first, "installed"), entry(second, "catalog"))
                check(ManagedKiosk.apply(c, mixed, revision + 4, lease(revision + 4)).first == "multi")
                verifyPackages(first, second)
                capture("KIOSK-AND-05_mixed_launcher.png")
                await("mixed kiosk launcher") { foreground(c.packageName) }
                selectPackage(second)
                capture("KIOSK-AND-04_mixed_catalog_app.png")
                check(ManagedKiosk.apply(c, policy("off"), revision + 5, null).first == "off")
                await("mixed policy deactivation") { !locked() }
            }
            result.putString("stream", "PASS: Device Owner kiosk scenario $scenario.\n")
            finish(Activity.RESULT_OK, result)
        } catch (error: Throwable) {
            runCatching { capture("KIOSK-AND-99_diagnostic.png") }
            result.putString("stream", "FAIL: ${error.message}\n")
            finish(Activity.RESULT_CANCELED, result)
        } finally {
            if (cleanup) runCatching { ManagedKiosk.exit(c) }
        }
    }

    private fun policy(mode: String, vararg apps: JSONObject) = JSONObject()
        .put("mode", mode).put("packages", JSONArray(apps.toList())).put("features", JSONArray())

    private fun entry(pkg: String, source: String): JSONObject {
        val info = checkNotNull(EnterprisePackages.installed(targetContext, pkg))
        return JSONObject().put("package", pkg).put("source", source).put("availability", "ready")
            .put("signer", checkNotNull(EnterprisePackages.signerFingerprint(info))).put("version_code", info.longVersionCode)
    }

    private fun lease(version: Long) = JSONObject().put("version_id", version).put("lease_seconds", 300)
        .put("recovery_hash", MessageDigest.getInstance("SHA-256").digest(recoveryCode(version).toByteArray())
            .joinToString("") { "%02x".format(it) })

    private fun locked() = targetContext.getSystemService(ActivityManager::class.java).lockTaskModeState ==
        ActivityManager.LOCK_TASK_MODE_LOCKED

    private fun foreground(pkg: String) = uiAutomation.rootInActiveWindow?.packageName?.toString() == pkg

    private fun verifyPackages(vararg apps: String) {
        check(locked())
        val dpm = DeviceOwnerSetup.dpm(targetContext)
        val allowed = dpm.getLockTaskPackages(DeviceOwnerSetup.admin(targetContext)).toSet()
        check(allowed == (apps.toSet() + targetContext.packageName))
    }

    private fun selectPackage(pkg: String) {
        val info = checkNotNull(EnterprisePackages.installed(targetContext, pkg))
        val label = checkNotNull(info.applicationInfo).loadLabel(targetContext.packageManager).toString()
        val button = uiAutomation.rootInActiveWindow?.findAccessibilityNodeInfosByText(label)
            ?.firstOrNull { it.isClickable }
        check(button?.performAction(android.view.accessibility.AccessibilityNodeInfo.ACTION_CLICK) == true) { "Could not select $label" }
        await("$label foreground") { foreground(pkg) }
    }

    private fun tryUnapprovedSettings(allowed: String) {
        shell("am start -n com.android.settings/.Settings")
        await("allowed app remains foreground after an unapproved launch") { locked() && foreground(allowed) }
    }

    private fun shell(cmd: String) {
        ParcelFileDescriptor.AutoCloseInputStream(uiAutomation.executeShellCommand(cmd)).use { it.readBytes() }
    }

    private fun await(label: String, condition: () -> Boolean) {
        repeat(75) {
            if (condition()) return
            android.os.SystemClock.sleep(200)
        }
        error("Timed out waiting for $label")
    }

    private fun capture(name: String) {
        waitForIdleSync()
        android.os.SystemClock.sleep(800)
        val screenshot = checkNotNull(uiAutomation.takeScreenshot())
        val directory = checkNotNull(targetContext.getExternalFilesDir(null))
        File(directory, name).outputStream().use { check(screenshot.compress(Bitmap.CompressFormat.PNG, 100, it)) }
    }

    private fun recoveryCode(version: Long): String = recoveryCodes.getOrPut(version) {
        java.util.UUID.randomUUID().toString().replace("-", "")
    }
}
