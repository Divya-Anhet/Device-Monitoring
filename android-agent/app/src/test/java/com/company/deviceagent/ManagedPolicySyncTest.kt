package com.company.deviceagent

import org.junit.Assert.assertEquals
import org.junit.Test

class ManagedPolicySyncTest {
    private class Restrictions : PolicyRestrictionAccess {
        var camera = false
        var unknown = false
        var refuseCamera = false

        override fun setCameraDisabled(value: Boolean) {
            check(!refuseCamera)
            camera = value
        }

        override fun setUnknownSourcesBlocked(value: Boolean) {
            unknown = value
        }

        override fun isCameraDisabled() = camera
        override fun isUnknownSourcesBlocked() = unknown
    }

    @Test
    fun appliesReadsAndClearsBothRestrictions() {
        val access = Restrictions()
        val restrict = PolicyRestrictions(true, true)
        val clear = PolicyRestrictions(false, false)
        assertEquals(PolicyObservation(true, true, false), applyPolicyRestrictions(restrict, access))
        assertEquals(PolicyObservation(true, true, false), applyPolicyRestrictions(restrict, access))
        assertEquals(PolicyObservation(false, false, false), applyPolicyRestrictions(clear, access))
    }

    @Test
    fun failedSettingDoesNotPreventReadbackOfTheOtherSetting() {
        val access = Restrictions().apply { refuseCamera = true }
        assertEquals(
            PolicyObservation(null, true, true),
            applyPolicyRestrictions(PolicyRestrictions(true, true), access)
        )
    }
}

