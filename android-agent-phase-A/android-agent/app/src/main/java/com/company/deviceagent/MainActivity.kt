package com.company.deviceagent

import android.Manifest
import android.app.Activity
import android.content.Intent
import android.content.pm.PackageManager
import android.os.Build
import android.os.Bundle
import android.provider.Settings
import android.widget.CheckBox
import android.widget.ScrollView
import androidx.core.content.ContextCompat

class MainActivity : Activity() {
    private lateinit var box: android.widget.LinearLayout

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        box = Ui.root(this)
        setContentView(ScrollView(this).apply { addView(box) })
        if (Build.VERSION.SDK_INT >= 33 &&
            checkSelfPermission(Manifest.permission.POST_NOTIFICATIONS) != PackageManager.PERMISSION_GRANTED
        ) requestPermissions(arrayOf(Manifest.permission.POST_NOTIFICATIONS), 1)
    }

    override fun onResume() { super.onResume(); render() }

    private fun render() {
        box.removeAllViews()
        box.addView(Ui.text(this, "Device Agent", 24f))
        if (Store.enrolled) {
            ContextCompat.startForegroundService(this, Intent(this, AgentService::class.java))
            val usage = UsageCollector.hasAccess(this)
            box.addView(Ui.text(this,
                "Enrolled: ${Store.deviceUid}\nServer: ${Store.serverUrl}\n" +
                "Device Owner: ${DeviceOwnerSetup.isOwner(this)}\nUsage access: $usage"))
            if (!usage) box.addView(Ui.button(this, "Grant usage access") {
                startActivity(Intent(Settings.ACTION_USAGE_ACCESS_SETTINGS))
            })
            box.addView(Ui.text(this, Consent.TEXT, 13f))
            return
        }
        // Manual enrollment (Level 1 / sideload / testing). QR path uses PolicyComplianceActivity.
        val server = Ui.input(this, "Server URL (https://...)", Store.pendingServer)
        val token = Ui.input(this, "ENROLL-XXXX-XXXX-XXXX", Store.pendingToken)
        val consent = CheckBox(this).apply { text = "I have read the notice below" }
        val err = Ui.text(this, "", 14f)
        box.addView(server); box.addView(token)
        box.addView(Ui.text(this, Consent.TEXT, 13f)); box.addView(consent)
        box.addView(Ui.button(this, "Enroll device") {
            if (!consent.isChecked) { err.text = "Please accept the notice."; return@button }
            err.text = "Enrolling..."
            Thread {
                val e = Enroller.enroll(this, server.text.toString(), token.text.toString())
                runOnUiThread { if (e == null) render() else err.text = e }
            }.start()
        })
        box.addView(err)
    }
}
