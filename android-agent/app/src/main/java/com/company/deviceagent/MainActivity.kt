package com.company.deviceagent

import android.Manifest
import android.app.Activity
import android.app.AlertDialog
import android.app.NotificationManager
import android.app.admin.DevicePolicyManager
import android.content.Intent
import android.content.pm.PackageManager
import android.graphics.Color
import android.net.Uri
import android.os.Build
import android.os.Bundle
import android.os.PowerManager
import android.provider.Settings
import android.widget.CheckBox
import android.widget.ScrollView

class MainActivity : Activity() {
    private lateinit var box: android.widget.LinearLayout

    private var removingAgent = false

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        box = Ui.root(this)
        setContentView(ScrollView(this).apply { addView(box) })
        if (Build.VERSION.SDK_INT >= 33 &&
            checkSelfPermission(Manifest.permission.POST_NOTIFICATIONS) != PackageManager.PERMISSION_GRANTED
        ) {
            requestPermissions(arrayOf(Manifest.permission.POST_NOTIFICATIONS), 1)
        }
        requestBatteryExemptionOnce()
    }

    override fun onResume() {
        super.onResume()
        render()
        if (Store.enrolled && Api.isHttps(Store.serverUrl)) {
            Thread {
                val response = runCatching { Api.supportStatus() }.getOrNull()
                if (response?.ok == true) {
                    val version = response.json?.optInt("support_consent_version") ?: 0
                    runOnUiThread {
                        if (!isFinishing && !isDestroyed && Store.supportConsentVersion != version) {
                            Store.supportConsentVersion = version
                            render()
                        }
                    }
                }
            }.start()
        }
    }

    private fun requestBatteryExemptionOnce() {
        if (Store.batteryPromptShown) return
        val pm = getSystemService(PowerManager::class.java)
        if (!pm.isIgnoringBatteryOptimizations(packageName)) {
            Store.batteryPromptShown = true
            openBatteryOptimization()
        }
    }

    private fun openBatteryOptimization() {
        val direct = Intent(
            Settings.ACTION_REQUEST_IGNORE_BATTERY_OPTIMIZATIONS,
            Uri.parse("package:$packageName")
        )
        runCatching { startActivity(direct) }
            .onFailure {
                runCatching { startActivity(Intent(Settings.ACTION_IGNORE_BATTERY_OPTIMIZATION_SETTINGS)) }
            }
    }

    private fun notificationsEnabled(): Boolean {
        val permOk = if (Build.VERSION.SDK_INT >= 33) {
            checkSelfPermission(Manifest.permission.POST_NOTIFICATIONS) == PackageManager.PERMISSION_GRANTED
        } else {
            true
        }
        val nmOk = getSystemService(NotificationManager::class.java).areNotificationsEnabled()
        return permOk && nmOk
    }

    private fun renderChecklist() {
        val adminOk = DeviceOwnerSetup.isAdminActive(this)
        val overlayOk = OverlayLockManager.canDraw(this)
        val usageOk = UsageCollector.hasAccess(this)
        val batteryOk = getSystemService(PowerManager::class.java).isIgnoringBatteryOptimizations(packageName)
        val notifOk = notificationsEnabled()
        val rustDeskInstalled = RustDeskHelper.isInstalled(this)
        val rustDeskA11yOk = RustDeskHelper.isAccessibilityEnabled(this)
        val downloadsPermOk = DownloadWatcher.hasStoragePermission(this)

        box.addView(Ui.text(this, "Device Permissions Checklist", 18f))

        addCheckRow("Device Admin (force-lock)", adminOk) {
            startActivity(
                Intent(DevicePolicyManager.ACTION_ADD_DEVICE_ADMIN)
                    .putExtra(DevicePolicyManager.EXTRA_DEVICE_ADMIN, DeviceOwnerSetup.admin(this))
                    .putExtra(
                        DevicePolicyManager.EXTRA_ADD_EXPLANATION,
                        "Required so administrators can remotely lock this device."
                    )
            )
        }

        addCheckRow("Display over other apps (overlay lock)", overlayOk) {
            startActivity(
                Intent(Settings.ACTION_MANAGE_OVERLAY_PERMISSION, Uri.parse("package:$packageName"))
            )
        }

        addCheckRow("Usage Access (app activity reporting)", usageOk) {
            startActivity(Intent(Settings.ACTION_USAGE_ACCESS_SETTINGS))
        }

        addCheckRow("Battery unrestricted", batteryOk) {
            openBatteryOptimization()
        }

        addCheckRow("Notifications", notifOk) {
            startActivity(
                Intent(Settings.ACTION_APP_NOTIFICATION_SETTINGS)
                    .putExtra(Settings.EXTRA_APP_PACKAGE, packageName)
            )
        }

        addCheckRow("Shared Downloads access (All files access)", downloadsPermOk) {
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.R) {
                startActivity(
                    Intent(Settings.ACTION_MANAGE_APP_ALL_FILES_ACCESS_PERMISSION, Uri.parse("package:$packageName"))
                )
            } else {
                requestPermissions(arrayOf(android.Manifest.permission.READ_EXTERNAL_STORAGE), 1002)
            }
        }

        addCheckRow("RustDesk app (remote control)", rustDeskInstalled) {
            RustDeskHelper.openDownloadPage(this)
        }

        addCheckRow("RustDesk Accessibility Service (Settings > Accessibility)", rustDeskA11yOk) {
            startActivity(Intent(Settings.ACTION_ACCESSIBILITY_SETTINGS))
        }

        box.addView(
            Ui.text(
                this,
                "Honor tablet background rule:\n" +
                    "Open Settings > Battery > App launch > Device Agent > Manage manually, " +
                    "and enable all three toggles (Auto-launch, Secondary launch, Run in background).",
                13f
            ).apply { setTextColor(Color.parseColor("#B45309")) }
        )

        box.addView(Ui.button(this, "Open App Info / Battery Settings") {
            startActivity(
                Intent(Settings.ACTION_APPLICATION_DETAILS_SETTINGS, Uri.parse("package:$packageName"))
            )
        })
        DebugTools.attachDebugActions(this, box)
    }

    private fun addCheckRow(label: String, ok: Boolean, onFix: () -> Unit) {
        val mark = if (ok) "[OK]" else "[MISSING]"
        val tv = Ui.text(this, "$mark $label", 14f).apply {
            setTextColor(if (ok) Color.parseColor("#15803D") else Color.parseColor("#B91C1C"))
        }
        box.addView(tv)
        if (!ok) {
            box.addView(Ui.button(this, "Enable $label", onFix))
        }
    }

    private fun showSupportConsent() {
        box.addView(Ui.text(this, "Remote support notice", 18f))
        box.addView(Ui.text(this, Consent.SUPPORT_TEXT, 13f))
        val status = Ui.text(this, "", 13f)
        val accept = Ui.button(this, "Accept remote support notice") {
            status.text = "Recording acceptance..."
            Thread {
                val result = runCatching { Api.acceptSupportConsent() }
                runOnUiThread {
                    if (isFinishing || isDestroyed) return@runOnUiThread
                    val response = result.getOrNull()
                    val version = response?.json?.optInt("support_consent_version")
                    if (response?.ok == true && version == Consent.VERSION) {
                        Store.supportConsentVersion = version
                        render()
                    } else {
                        status.text = response?.message ?: "Could not record acceptance. Try again."
                    }
                }
            }.start()
        }
        box.addView(accept)
        box.addView(status)
    }

    private fun confirmRemoval() {
        if (removingAgent || !Store.enrolled || Store.effectiveLocked || DeviceOwnerSetup.isOwner(this)) return
        AlertDialog.Builder(this)
            .setTitle("End monitoring and remove Device Agent?")
            .setMessage("Device Agent will notify IT and end enrollment. Android will then ask you to confirm app removal. Canceling that final prompt leaves the app unenrolled.")
            .setNegativeButton("Cancel", null)
            .setPositiveButton("Notify IT and continue") { _, _ ->
                removingAgent = true
                val token = Store.deviceToken
                Thread {
                    val result = runCatching { Api.notifyRemoval() }
                    runOnUiThread {
                        removingAgent = false
                        if (result.getOrNull()?.ok != true) {
                            if (!isFinishing && !isDestroyed) {
                                render()
                                AlertDialog.Builder(this).setMessage("Removal could not be confirmed. Check your connection and contact IT if the problem continues.")
                                    .setPositiveButton("OK", null).show()
                            }
                            return@runOnUiThread
                        }
                        if (Store.deviceToken != token) return@runOnUiThread
                        Store.clearEnrollment()
                        stopService(Intent(this, AgentService::class.java))
                        stopService(Intent(this, ScreenShareService::class.java))
                        runCatching {
                            if (DeviceOwnerSetup.isAdminActive(this)) {
                                DeviceOwnerSetup.dpm(this).removeActiveAdmin(DeviceOwnerSetup.admin(this))
                            }
                        }
                        if (isFinishing || isDestroyed) return@runOnUiThread
                        render()
                        AlertDialog.Builder(this)
                            .setMessage("IT was notified. Confirm Uninstall in Android. If Android still lists Device Agent under Device admin apps, deactivate it there before uninstalling.")
                            .setPositiveButton("Continue") { _, _ ->
                                val uninstall = Intent(Intent.ACTION_DELETE, Uri.parse("package:$packageName"))
                                runCatching { startActivity(uninstall) }.onFailure {
                                    startActivity(Intent(Settings.ACTION_APPLICATION_DETAILS_SETTINGS, Uri.parse("package:$packageName")))
                                }
                            }
                            .show()
                    }
                }.start()
            }
            .show()
    }

    private fun render() {
        box.removeAllViews()
        box.addView(Ui.text(this, "Device Agent", 24f))
        if (Store.enrolled) {
            if (!BuildConfig.DEBUG && !Api.isHttps(Store.serverUrl)) {
                box.addView(Ui.text(this, "This device was enrolled over HTTP. Ask your administrator for the HTTPS enrollment address and a fresh enrollment token."))
                return
            }
            Keepalive.startServiceSafe(this, "main_activity")
            Keepalive.ensure(this)
            val offlineUnlockStatus = if (OfflineUnlockManager.hasSecret()) {
                "Enabled (grace ${Store.offlineGraceSeconds}s)"
            } else {
                "Disabled (re-enroll required)"
            }
            box.addView(
                Ui.text(
                    this,
                    "Enrolled: ${Store.deviceUid}\nServer: ${Store.serverUrl}\n" +
                        (if (Store.hasManagedEnrollment) "Management enrollment: ${Store.managementState.replace('_', ' ')}\n" else "") +
                        "Device Owner: ${DeviceOwnerSetup.isOwner(this)} | Locked: ${Store.effectiveLocked} " +
                        "(admin=${Store.adminLocked}, grace=${Store.graceLocked})\n" +
                        "Offline Unlock: $offlineUnlockStatus"
                )
            )
            if (!Store.effectiveLocked && Api.isHttps(Store.serverUrl)) {
                box.addView(Ui.button(this, "Work Browser") {
                    startActivity(Intent(this, WorkBrowserActivity::class.java))
                })
                if (!DeviceOwnerSetup.isOwner(this)) {
                    box.addView(Ui.button(this, "Notify IT and remove Device Agent", ::confirmRemoval))
                }
            }
            if (Store.supportConsentVersion != Consent.VERSION) showSupportConsent()
            renderChecklist()
            box.addView(Ui.text(this, Consent.TEXT, 13f))
            return
        }
        // Manual enrollment (Level 1 / sideload / testing). Server URL is fixed at build time via BuildConfig.SERVER_URL.
        val token = Ui.input(this, "Enrollment code or management ticket", Store.pendingToken).apply {
            inputType = android.text.InputType.TYPE_CLASS_TEXT or android.text.InputType.TYPE_TEXT_VARIATION_PASSWORD
        }
        val consent = CheckBox(this).apply { text = "I have read the notice below" }
        val err = Ui.text(this, "", 14f)

        box.addView(
            Ui.text(this, "Server: ${BuildConfig.SERVER_URL}", 13f).apply {
                setTextColor(Color.parseColor("#475569"))
            }
        )

        // Developer override input exists ONLY in debug builds for local LAN testing without rebuilding
        var devOverrideInput: android.widget.EditText? = null
        if (BuildConfig.DEBUG) {
            val overrideBox = Ui.input(
                this,
                "Debug Server URL override (optional)",
                Store.pendingServer.ifBlank { BuildConfig.SERVER_URL }
            ).apply {
                visibility = android.view.View.GONE
            }
            devOverrideInput = overrideBox
            val toggleBtn = Ui.text(this, "Dev: override server URL", 12f).apply {
                setTextColor(Color.parseColor("#2563EB"))
                setOnClickListener {
                    overrideBox.visibility =
                        if (overrideBox.visibility == android.view.View.GONE) android.view.View.VISIBLE
                        else android.view.View.GONE
                }
            }
            box.addView(toggleBtn)
            box.addView(overrideBox)
        }

        box.addView(token)
        box.addView(Ui.text(this, Consent.TEXT, 13f))
        box.addView(consent)
        box.addView(Ui.button(this, "Enroll device") {
            if (!consent.isChecked) {
                err.text = "Please accept the notice."
                return@button
            }
            val selectedServer = if (BuildConfig.DEBUG) {
                devOverrideInput?.takeIf { it.visibility == android.view.View.VISIBLE }
                    ?.text?.toString()?.trim()?.takeIf { it.isNotEmpty() }
                    ?: BuildConfig.SERVER_URL
            } else {
                BuildConfig.SERVER_URL
            }
            val enteredToken = token.text.toString().trim()
            err.text = "Enrolling..."
            Thread {
                val e = Enroller.enroll(this, enteredToken, selectedServer)
                runOnUiThread { if (e == null) render() else err.text = e }
            }.start()
        })
        box.addView(err)
        renderChecklist()
    }
}
