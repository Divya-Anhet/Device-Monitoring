package com.company.deviceagent

import android.app.Activity
import android.content.Intent
import android.media.projection.MediaProjectionManager
import android.os.Bundle
import android.widget.Toast
import androidx.core.content.ContextCompat
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.launch

class ScreenShareActivity : Activity() {
    private val sessionId get() = intent.getLongExtra(ScreenShareRequests.EXTRA_ID, 0)

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        val request = ScreenShareRequests.find(sessionId)
        if (request == null) {
            finish()
            return
        }
        setContentView(Ui.root(this).apply {
            addView(Ui.text(this@ScreenShareActivity, "Screen sharing request", 24f))
            addView(Ui.text(this@ScreenShareActivity, "${request.requester} requests a view-only session. Android will ask you what to share. " +
                "You can decline now or stop sharing at any time from the notification."))
            addView(Ui.button(this@ScreenShareActivity, "Continue to Android approval") {
                val projection = getSystemService(MediaProjectionManager::class.java)
                startActivityForResult(projection.createScreenCaptureIntent(), CAPTURE_REQUEST)
            })
            addView(Ui.button(this@ScreenShareActivity, "Deny") { deny() })
        })
    }

    private fun deny() {
        val request = ScreenShareRequests.complete(this, sessionId)
        if (request != null) {
            CoroutineScope(Dispatchers.IO).launch {
                runCatching { Api.respondToScreenShare(request.id, false) }
            }
        }
        finish()
    }

    override fun onActivityResult(requestCode: Int, resultCode: Int, data: Intent?) {
        super.onActivityResult(requestCode, resultCode, data)
        if (requestCode != CAPTURE_REQUEST) return
        if (resultCode != RESULT_OK || data == null) {
            deny()
            return
        }
        val request = ScreenShareRequests.complete(this, sessionId)
        if (request != null) {
            runCatching {
                ContextCompat.startForegroundService(this, ScreenShareService.startIntent(this, request, data))
            }.onFailure {
                Toast.makeText(this, "Could not start screen sharing", Toast.LENGTH_LONG).show()
            }
        }
        finish()
    }

    companion object {
        private const val CAPTURE_REQUEST = 1
    }
}
