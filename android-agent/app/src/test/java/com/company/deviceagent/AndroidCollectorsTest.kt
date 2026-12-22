package com.company.deviceagent

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertTrue
import org.junit.Test

class AndroidCollectorsTest {
    @Test
    fun screenTimeTracker_tracksScreenOnAndUnlockTransitions() {
        val tracker = ScreenTimeTracker()
        tracker.onScreenOn(10_000L)
        assertTrue(tracker.onUserPresent(12_000L))
        assertFalse(tracker.onUserPresent(15_000L))

        val session = tracker.onScreenOff(72_000L)
        assertNotNull(session)
        assertEquals(62L, session!!.durationSeconds)
        assertFalse(tracker.unlocked)
    }

    @Test
    fun locationPolicyGate_enforcesOptInAndInterval() {
        val gate = LocationPolicyGate()
        assertFalse(gate.shouldCollect(enabledByPolicy = false, intervalSeconds = 300, nowMs = 1_000_000L))
        assertTrue(gate.shouldCollect(enabledByPolicy = true, intervalSeconds = 300, nowMs = 1_000_000L))

        gate.markReported(1_000_000L)
        assertFalse(gate.shouldCollect(enabledByPolicy = true, intervalSeconds = 300, nowMs = 1_200_000L))
        assertTrue(gate.shouldCollect(enabledByPolicy = true, intervalSeconds = 300, nowMs = 1_300_000L))
    }
}
