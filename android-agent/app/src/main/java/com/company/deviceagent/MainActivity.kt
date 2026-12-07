package com.company.deviceagent

import android.Manifest
import android.app.Activity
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

    private fun render() {
        box.removeAllViews()
        box.addView(Ui.text(this, "Device Agent", 24f))
        if (Store.enrolled) {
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
                        "Device Owner: ${DeviceOwnerSetup.isOwner(this)} | Locked: ${Store.effectiveLocked} " +
                        "(admin=${Store.adminLocked}, grace=${Store.graceLocked})\n" +
                        "Offline Unlock: $offlineUnlockStatus"
                )
            )
            renderChecklist()
            box.addView(Ui.text(this, Consent.TEXT, 13f))
            return
        }
        // Manual enrollment (Level 1 / sideload / testing). QR path uses PolicyComplianceActivity.
        val server = Ui.input(this, "Server URL (https://...)", Store.pendingServer)
        val token = Ui.input(this, "ENROLL-XXXX-XXXX-XXXX", Store.pendingToken)
        val consent = CheckBox(this).apply { text = "I have read the notice below" }
        val err = Ui.text(this, "", 14f)
        box.addView(server)
        box.addView(token)
        box.addView(Ui.text(this, Consent.TEXT, 13f))
        box.addView(consent)
        box.addView(Ui.button(this, "Enroll device") {
            if (!consent.isChecked) {
                err.text = "Please accept the notice."
                return@button
            }
            err.text = "Enrolling..."
            Thread {
                val e = Enroller.enroll(this, server.text.toString(), token.text.toString())
                runOnUiThread { if (e == null) render() else err.text = e }
            }.start()
        })
        box.addView(err)
        renderChecklist()
    }
}
