package com.company.deviceagent

import okhttp3.HttpUrl.Companion.toHttpUrl
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

class WebsitePolicyTest {
    private val host = "portal.example.test"

    @Test fun allowlistPreservesHostPortAndPathBoundaries() {
        val policy = WebsitePolicy.Snapshot(1, "allowlist", listOf(WebsiteRule(host, false, 443, "/login")))
        assertTrue(policy.permits("https://portal.example.test/login".toHttpUrl()))
        for (url in listOf(
            "https://sub.portal.example.test/login",
            "https://portal.example.test.evil.test/login",
            "https://portal.example.test:444/login",
            "https://portal.example.test/login/extra",
            "https://portal.example.test/%6cogin",
            "https://portal.example.test@evil.test/login",
            "http://portal.example.test/login"
        )) assertFalse(policy.permits(url.toHttpUrl()))
    }

    @Test fun blocklistUsesDomainLabelBoundaries() {
        val policy = WebsitePolicy.Snapshot(1, "blocklist", listOf(WebsiteRule(host, true, null, null)))
        assertFalse(policy.permits("https://portal.example.test/".toHttpUrl()))
        assertFalse(policy.permits("https://sub.portal.example.test/".toHttpUrl()))
        assertTrue(policy.permits("https://otherportal.example.test/".toHttpUrl()))
    }
}
