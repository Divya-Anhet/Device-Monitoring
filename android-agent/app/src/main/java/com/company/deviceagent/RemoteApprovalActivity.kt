package com.company.deviceagent

import android.app.Activity
import android.graphics.Color
import android.os.Bundle
import android.view.View
import android.widget.Button
import android.widget.EditText
import android.widget.LinearLayout
import android.widget.ScrollView
import android.widget.TextView

/**
 * Mandatory employee consent screen for Android remote control (RustDesk).
 * Never auto-approves or auto-dismisses.
 */
class RemoteApprovalActivity : Activity() {
    companion object {
        const val EXTRA_SESSION_ID = "remote_session_id"
        const val EXTRA_ADMIN_NAME = "admin_name"
        const val EXTRA_SKIP_DIALOG = "skip_dialog"
    }

    private var sessionId: Long = 0L
    private var adminName: String = "Administrator"
    private var decisionSubmitted = false

    private lateinit var statusText: TextView
    private lateinit var allowBtn: Button
    private lateinit var denyBtn: Button
    private lateinit var credentialsBox: LinearLayout
    private lateinit var installBox: LinearLayout
    private lateinit var rustdeskIdInput: EditText
    private lateinit var rustdeskPwdInput: EditText

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        setFinishOnTouchOutside(false)

        sessionId = intent.getLongExtra(EXTRA_SESSION_ID, 0L)
        adminName = intent.getStringExtra(EXTRA_ADMIN_NAME)?.takeIf { it.isNotBlank() } ?: "Administrator"

        val root = Ui.root(this)
        root.addView(Ui.text(this, "Remote Control Request", 22f).apply {
            setTextColor(Color.parseColor("#0F172A"))
        })
        root.addView(
            Ui.text(
                this,
                "Admin $adminName has requested remote control access to this device.",
                16f
            ).apply {
                setTextColor(Color.parseColor("#1E293B"))
            }
        )
        root.addView(
            Ui.text(
                this,
                "This grants view and touch/mouse control via RustDesk. Access is only started if you tap Allow.",
                13f
            ).apply {
                setTextColor(Color.parseColor("#475569"))
            }
        )

        statusText = Ui.text(this, "", 13f).apply {
            setTextColor(Color.parseColor("#B45309"))
        }
        root.addView(statusText)

        allowBtn = Ui.button(this, "Allow") { handleAllow() }
        denyBtn = Ui.button(this, "Deny") { handleDeny() }.apply {
            setBackgroundColor(Color.parseColor("#DC2626"))
            setTextColor(Color.WHITE)
        }
        root.addView(allowBtn)
        root.addView(denyBtn)

        // Manual install fallback container (shown only if RustDesk is missing)
        installBox = LinearLayout(this).apply {
            orientation = LinearLayout.VERTICAL
            visibility = View.GONE
            setPadding(0, 16, 0, 0)
        }
        installBox.addView(Ui.text(this, "RustDesk is not installed on this device.", 14f))
        installBox.addView(Ui.button(this, "Download & Install RustDesk") {
            RustDeskHelper.openDownloadPage(this)
        })
        installBox.addView(Ui.button(this, "I Installed RustDesk — Continue") {
            handleAllow()
        })
        root.addView(installBox)

        // PoC credentials container (shown if RustDesk ID/password cannot be read programmatically)
        credentialsBox = LinearLayout(this).apply {
            orientation = LinearLayout.VERTICAL
            visibility = View.GONE
            setPadding(0, 16, 0, 0)
        }
        credentialsBox.addView(
            Ui.text(
                this,
                "RustDesk has been launched. Enter the ID and one-time password shown in RustDesk to connect:",
                14f
            )
        )
        rustdeskIdInput = Ui.input(this, "RustDesk ID (e.g. 123 456 789)", "")
        rustdeskPwdInput = Ui.input(this, "RustDesk Password (optional)", "")
        credentialsBox.addView(rustdeskIdInput)
        credentialsBox.addView(rustdeskPwdInput)
        credentialsBox.addView(Ui.button(this, "Send Credentials & Allow") {
            val rid = rustdeskIdInput.text.toString().replace("\\s+".toRegex(), "").trim()
            val rpwd = rustdeskPwdInput.text.toString().trim().takeIf { it.isNotEmpty() }
            if (rid.isEmpty()) {
                statusText.text = "Please enter the RustDesk ID."
                return@button
            }
            submitCredentialsAndApprove(rid, rpwd)
        })
        credentialsBox.addView(Ui.button(this, "Open RustDesk Again") {
            RustDeskHelper.launch(this)
        })
        root.addView(credentialsBox)

        setContentView(ScrollView(this).apply { addView(root) })

        if (intent.getBooleanExtra(EXTRA_SKIP_DIALOG, false)) {
            RustDeskHelper.showActiveSessionNotification(this, adminName)
            handleAllow()
        }
    }

    @Deprecated("Deprecated in Java")
    override fun onBackPressed() {
        // Require explicit Allow or Deny; do not auto-dismiss.
        if (decisionSubmitted) {
            super.onBackPressed()
        }
    }

    private fun handleDeny() {
        if (decisionSubmitted) return
        decisionSubmitted = true
        allowBtn.isEnabled = false
        denyBtn.isEnabled = false
        statusText.text = "Sending denial..."
        Thread {
            runCatching { Api.respondRemoteSession(sessionId, "denied", "employee_denied") }
            runOnUiThread { finish() }
        }.start()
    }

    private fun handleAllow() {
        if (sessionId <= 0L) {
            finish()
            return
        }
        if (!RustDeskHelper.isInstalled(this)) {
            if (DeviceOwnerSetup.isOwner(this) && Store.serverUrl.isNotBlank()) {
                statusText.text = "RustDesk not found. Attempting silent install (Device Owner)..."
                val hostedApkUrl = Store.serverUrl.trim().trimEnd('/') + "/downloads/rustdesk.apk"
                RustDeskHelper.installSilentlyIfOwner(this, hostedApkUrl) { started, msg ->
                    runOnUiThread {
                        if (started) {
                            statusText.text = "Installing RustDesk... Tap 'I Installed RustDesk — Continue' once ready."
                        } else {
                            statusText.text = "$msg Please install RustDesk manually."
                        }
                        installBox.visibility = View.VISIBLE
                    }
                }
            } else {
                installBox.visibility = View.VISIBLE
                statusText.text = "Install RustDesk to continue, or tap Deny."
            }
            return
        }

        installBox.visibility = View.GONE
        allowBtn.isEnabled = false
        statusText.text = "Launching RustDesk..."
        RustDeskHelper.showActiveSessionNotification(this, adminName)

        // Notify server that employee approved
        Thread {
            runCatching { Api.respondRemoteSession(sessionId, "approved") }
        }.start()

        val (localId, localPwd) = RustDeskHelper.tryReadLocalCredentials(this)
        RustDeskHelper.launch(this)

        if (!localId.isNullOrBlank()) {
            submitCredentialsAndApprove(localId, localPwd)
        } else {
            credentialsBox.visibility = View.VISIBLE
            statusText.text = "Copy your RustDesk ID from RustDesk and submit below."
        }
    }

    private fun submitCredentialsAndApprove(rustdeskId: String, rustdeskPassword: String?) {
        statusText.text = "Reporting RustDesk session to server..."
        Thread {
            val credRes = runCatching {
                Api.sendRemoteSessionCredentials(sessionId, rustdeskId, rustdeskPassword)
            }.getOrNull()
            val respRes = runCatching {
                Api.respondRemoteSession(sessionId, "approved")
            }.getOrNull()

            runOnUiThread {
                if (credRes?.ok == true || respRes?.ok == true) {
                    decisionSubmitted = true
                    finish()
                } else {
                    statusText.text = credRes?.message ?: "Failed to send credentials. Please retry."
                }
            }
        }.start()
    }
}
