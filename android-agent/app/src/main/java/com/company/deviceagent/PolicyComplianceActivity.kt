package com.company.deviceagent

import android.app.Activity
import android.app.admin.DevicePolicyManager
import android.os.Bundle
import android.os.PersistableBundle
import android.widget.ScrollView
import android.widget.TextView

/** Shown at the end of QR provisioning: transparency notice + consent, then enrolls with the QR token. */
class PolicyComplianceActivity : Activity() {
    private lateinit var err: TextView

    @Suppress("DEPRECATION")
    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        val extras = intent.getParcelableExtra<PersistableBundle>(DevicePolicyManager.EXTRA_PROVISIONING_ADMIN_EXTRAS_BUNDLE)
        val server = extras?.getString("server_url")?.takeIf { it.isNotEmpty() } ?: Store.pendingServer
        val token = extras?.getString("enrollment_token")?.takeIf { it.isNotEmpty() } ?: Store.pendingToken

        val box = Ui.root(this)
        box.addView(Ui.text(this, "Managed device setup", 24f))
        box.addView(Ui.text(this, Consent.TEXT, 15f))
        err = Ui.text(this, "", 14f); box.addView(err)
        box.addView(Ui.button(this, "I understand - Accept & Enroll") {
            if (server.isEmpty() || token.isEmpty()) { err.text = "Missing enrollment data in QR."; return@button }
            err.text = "Enrolling..."
            Thread {
                val e = Enroller.enroll(this, server, token)
                runOnUiThread {
                    if (e == null) { setResult(RESULT_OK); finish() } else err.text = e
                }
            }.start()
        })
        setContentView(ScrollView(this).apply { addView(box) })
    }
}
