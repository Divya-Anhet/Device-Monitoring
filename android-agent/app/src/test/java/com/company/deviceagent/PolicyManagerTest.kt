package com.company.deviceagent

import org.junit.Assert.assertEquals
import org.junit.Test

class PolicyManagerTest {
    @Test
    fun buildChromeRestrictionsSpec_setsUrlBlocklistAndIncognito() {
        val spec = PolicyManager.buildChromeRestrictionsSpec(
            listOf("facebook.com", " *.tiktok.com ", ""),
            disableIncognito = true
        )
        assertEquals(listOf("facebook.com", "*.tiktok.com"), spec.urlBlocklist)
        assertEquals(1, spec.incognitoModeAvailability)
    }
}
