package com.company.deviceagent

import android.app.admin.DevicePolicyManager
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

class ManagedProvisioningTest {
    @Test
    fun managementTicketDoesNotMatchLegacyEnrollmentCode() {
        assertTrue(ManagedProvisioning.isValidTicket("DPC-" + "a1".repeat(24)))
        assertFalse(ManagedProvisioning.isValidTicket("DPC-" + "a".repeat(49)))
        assertFalse(ManagedProvisioning.isManagedTicket("ENROLL-TEST-1234-5678"))
    }

    @Test
    fun onlyTheConfiguredHttpsServerMayReceiveManagementCredentials() {
        val expected = "https://dpc.example.test"
        assertTrue(ManagedProvisioning.isTrustedServer("$expected/", expected))
        assertFalse(ManagedProvisioning.isTrustedServer("http://dpc.example.test", expected))
        assertFalse(ManagedProvisioning.isTrustedServer("https://dpc.example.test.other.test", expected))
        assertFalse(ManagedProvisioning.isTrustedServer("https://operator@dpc.example.test", expected))
        assertFalse(ManagedProvisioning.isTrustedServer("$expected?redirect=no", expected))
    }

    @Test
    fun setupWizardMustAllowFullyManagedMode() {
        assertTrue(ManagedProvisioning.canSelectFullyManaged(listOf(DevicePolicyManager.PROVISIONING_MODE_FULLY_MANAGED_DEVICE)))
        assertFalse(ManagedProvisioning.canSelectFullyManaged(listOf(DevicePolicyManager.PROVISIONING_MODE_MANAGED_PROFILE)))
        assertFalse(ManagedProvisioning.canSelectFullyManaged(null))
    }
}
