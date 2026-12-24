package com.company.deviceagent

import android.app.admin.DeviceAdminReceiver
import android.app.admin.DevicePolicyManager
import android.content.Context
import android.content.Intent
import android.os.Build
import android.os.PersistableBundle

class AdminReceiver : DeviceAdminReceiver() {
    @Suppress("DEPRECATION")
    override fun onProfileProvisioningComplete(context: Context, intent: Intent) {
        val extras = intent.getParcelableExtra<PersistableBundle>(
            DevicePolicyManager.EXTRA_PROVISIONING_ADMIN_EXTRAS_BUNDLE
        )
        Store.pendingServer = extras?.getString("server_url") ?: ""
        val token = extras?.getString("enrollment_token").orEmpty()
        if (!ManagedProvisioning.isManagedTicket(token)) Store.pendingToken = token
        // Android 9+: PolicyComplianceActivity runs next. Android 8: open consent screen ourselves.
        if (Build.VERSION.SDK_INT < 28) {
            context.startActivity(Intent(context, MainActivity::class.java).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK))
        }
    }
}
