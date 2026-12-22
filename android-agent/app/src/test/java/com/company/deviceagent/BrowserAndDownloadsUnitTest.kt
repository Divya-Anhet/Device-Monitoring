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
    fun sanitizeUrlStripsQueryFragmentsAndCredentials() {
        assertEquals(
            "https://portal.example.com/docs/page",
            BrowserEventQueue.sanitizeUrl("https://user:pass@portal.example.com/docs/page?token=secret#section")
        )
        assertNull(BrowserEventQueue.sanitizeUrl("chrome://history"))
        assertNull(BrowserEventQueue.sanitizeUrl("not a url"))
    }
}
