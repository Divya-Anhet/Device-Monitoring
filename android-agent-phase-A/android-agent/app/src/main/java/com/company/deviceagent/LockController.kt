package com.company.deviceagent

import android.content.Context
import android.content.Intent
import android.os.Handler
import android.os.Looper

/** Android equivalent of the Windows lock overlay: full-screen lock-task activity. Server's admin_locked is authoritative. */
object LockController {
    fun apply(c: Context, locked: Boolean, message: String?) {
        val changed = Store.adminLocked != locked
        Store.adminLocked = locked
        if (!message.isNullOrBlank()) Store.lockMessage = message
        if (locked) {
            if (LockActivity.instance == null) {
                c.startActivity(Intent(c, LockActivity::class.java)
                    .addFlags(Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_CLEAR_TOP))
            }
        } else {
            Handler(Looper.getMainLooper()).post { LockActivity.instance?.release() }
        }
        if (changed) Events.enqueue(if (locked) "lock" else "unlock")
    }
}
