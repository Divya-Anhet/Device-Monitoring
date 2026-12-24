package com.company.deviceagent

import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

class EnterprisePackagesTest {
    @Test
    fun installRequiresTheApprovedSignerAndExactVersion() {
        assertTrue(verifiedEnterprisePackageState("install", true, true, 5, 5, false))
        assertFalse(verifiedEnterprisePackageState("install", true, false, 5, 5, false))
        assertFalse(verifiedEnterprisePackageState("install", true, true, 4, 5, false))
    }

    @Test
    fun removalAndSuspensionDependOnObservedPackageState() {
        assertFalse(verifiedEnterprisePackageState("uninstall", true, true, 5, 5, null))
        assertTrue(verifiedEnterprisePackageState("uninstall", false, false, null, 5, null))
        assertTrue(verifiedEnterprisePackageState("block", true, true, 5, 5, true))
        assertFalse(verifiedEnterprisePackageState("block", true, true, 5, 5, null))
        assertTrue(verifiedEnterprisePackageState("unblock", true, true, 5, 5, false))
    }
}

