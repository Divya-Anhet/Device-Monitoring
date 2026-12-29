package com.company.deviceagent

import org.junit.Assert.assertEquals
import org.junit.Assert.assertNotEquals
import org.junit.Assert.assertNull
import org.junit.Test

class BrowserAndDownloadsUnitTest {
    @Test
    fun sharedDownloadEventIdIsDeterministicForDuplicatePrevention() {
        val first = DownloadWatcher.sharedDownloadEventId("DEV-100", "invoice.pdf", 1734860000000L)
        val duplicate = DownloadWatcher.sharedDownloadEventId("DEV-100", "invoice.pdf", 1734860000000L)
        val differentTime = DownloadWatcher.sharedDownloadEventId("DEV-100", "invoice.pdf", 1734860005000L)
        val differentFile = DownloadWatcher.sharedDownloadEventId("DEV-100", "other.pdf", 1734860000000L)

        assertEquals(first, duplicate)
        assertNotEquals(first, differentTime)
        assertNotEquals(first, differentFile)
    }

    @Test
    fun onlyVerifiedSameAssignmentCanResumeHeldReports() {
        val server = "https://work.example.test"
        val uid = "DEV-100"
        val scope = "a".repeat(64)
        val bound = requireNotNull(BrowserQueueRecovery.binding(server, uid, scope))

        assertEquals(scope, BrowserQueueRecovery.scopeFor(server, uid, bound))
        assertNull(BrowserQueueRecovery.scopeFor("https://other.example.test", uid, bound))
        assertNull(BrowserQueueRecovery.scopeFor(server, "DEV-200", bound))
        assertEquals(true, BrowserQueueRecovery.canEnable(true, bound, BrowserQueueRecovery.binding("$server/", uid, scope)))
        assertEquals(false, BrowserQueueRecovery.canEnable(true, bound, BrowserQueueRecovery.binding(server, uid, "b".repeat(64))))
        assertEquals(false, BrowserQueueRecovery.canEnable(true, "", bound))
        assertEquals(false, BrowserQueueRecovery.canEnable(true, bound, null))
        assertEquals(true, BrowserQueueRecovery.canEnable(false, "", null))
    }

    @Test
    fun sanitizeUrlStripsQueryFragmentsAndCredentials() {
        assertEquals(
            "https://portal.example.com/docs/page",
            BrowserEventQueue.sanitizeUrl("https://user:pass@portal.example.com/docs/page?token=secret#section")
        )
        assertNull(BrowserEventQueue.sanitizeUrl("chrome://history"))
        assertNull(BrowserEventQueue.sanitizeUrl("not a url"))
    }
}
