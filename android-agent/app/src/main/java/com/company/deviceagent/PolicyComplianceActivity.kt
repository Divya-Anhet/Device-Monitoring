package com.company.deviceagent

import android.app.Activity
import android.app.admin.DevicePolicyManager
import android.os.Bundle
import android.os.PersistableBundle
import android.text.InputType
import android.view.WindowManager
import android.widget.Button
import android.widget.ScrollView
import android.widget.TextView

/** Shown at the end of QR provisioning: transparency notice + consent, then enrolls with the QR token. */
class PolicyComplianceActivity : Activity() {
    private lateinit var err: TextView

    @Suppress("DEPRECATION")
    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        window.addFlags(WindowManager.LayoutParams.FLAG_SECURE)
        val extras = intent.getParcelableExtra<PersistableBundle>(DevicePolicyManager.EXTRA_PROVISIONING_ADMIN_EXTRAS_BUNDLE)
        val server = extras?.getString("server_url")?.takeIf { it.isNotEmpty() } ?: BuildConfig.SERVER_URL
        val token = extras?.getString("enrollment_token")?.takeIf { it.isNotEmpty() } ?: Store.pendingToken
        if (Store.enrolled && Store.hasManagedEnrollment && DeviceOwnerSetup.isOwner(this)
            && DeviceOwnerSetup.isAdminActive(this) && ManagedProvisioning.isTrustedServer(server, BuildConfig.SERVER_URL)
        ) {
            setResult(RESULT_OK)
            finish()
            return
        }

        val box = Ui.root(this)
        box.addView(Ui.text(this, "Managed device setup", 24f))
        box.addView(Ui.text(this, Consent.TEXT, 15f))
        err = Ui.text(this, "", 14f); box.addView(err)
        val replacement = Ui.input(this, "Replacement management ticket (if needed)").apply {
            inputType = InputType.TYPE_CLASS_TEXT or InputType.TYPE_TEXT_VARIATION_PASSWORD
        }
        if (token.isEmpty() || ManagedProvisioning.isManagedTicket(token)) box.addView(replacement)
        lateinit var enrollButton: Button
        enrollButton = Ui.button(this, "I understand - Accept & Enroll") {
            val replacementToken = replacement.text.toString().trim()
            if (replacementToken.isNotEmpty() && !ManagedProvisioning.isValidTicket(replacementToken)) {
                err.text = "Enter a valid replacement management ticket."
                return@button
            }
            val selectedToken = replacementToken.ifEmpty { token }
            if (selectedToken.isEmpty()) { err.text = "Enter an enrollment ticket issued by IT."; return@button }
            enrollButton.isEnabled = false
            err.text = "Enrolling..."
            Thread {
                val e = Enroller.enroll(this, selectedToken, server)
                runOnUiThread {
                    if (e == null) {
                        setResult(RESULT_OK)
                        finish()
                    } else {
                        err.text = e
                        enrollButton.isEnabled = true
                    }
                }
            }.start()
        }
        box.addView(enrollButton)
        setContentView(ScrollView(this).apply { addView(box) })
    }
}
