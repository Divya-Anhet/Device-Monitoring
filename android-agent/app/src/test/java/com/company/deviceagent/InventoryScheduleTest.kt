package com.company.deviceagent

import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

class InventoryScheduleTest {
    @Test
    fun periodicAndPackageChangeUseTheSameSchedule() {
        val schedule = InventorySchedule()
        assertTrue(schedule.isDue(0, false, null))
        schedule.recordAttempt(0, true, null, true)
        assertFalse(schedule.isDue(1, false, null))
        assertTrue(schedule.isDue(1, true, null))
        assertTrue(schedule.isDue(15 * 60_000, false, null))
    }

    @Test
    fun failedRefreshCanRetryAndCompletedRefreshIsNotRepeated() {
        val schedule = InventorySchedule()
        schedule.recordAttempt(0, true, null, true)
        assertTrue(schedule.isDue(1, false, "refresh"))
        schedule.recordAttempt(1, true, "refresh", false)
        assertFalse(schedule.isDue(30_000, true, "refresh"))
        assertTrue(schedule.isDue(30_001, false, "refresh"))
        schedule.recordAttempt(30_001, true, "refresh", true)
        assertFalse(schedule.isDue(30_002, false, "refresh"))
        assertTrue(schedule.isDue(30_002, false, "next-refresh"))
    }
}
