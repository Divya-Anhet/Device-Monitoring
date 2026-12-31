package com.company.deviceagent

import android.app.admin.DevicePolicyManager
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Test

class ManagedRuntimePermissionsTest {
    private class FakeAccess : RuntimePermissionAccess {
        var acceptSet = true
        var policyStates: MutableList<Int> = mutableListOf(DevicePolicyManager.PERMISSION_GRANT_STATE_DEFAULT)
        var effectiveGrants: MutableList<Boolean> = mutableListOf(false)
        var readCalls = 0
        var sleepCalls = 0

        override fun setPermissionGrantState(pkg: String, permission: String, state: Int): Boolean = acceptSet

        override fun getPermissionGrantState(pkg: String, permission: String): Int {
            val idx = readCalls.coerceAtMost(policyStates.lastIndex)
            return policyStates[idx]
        }

        override fun isPermissionGranted(pkg: String, permission: String): Boolean {
            val idx = readCalls.coerceAtMost(effectiveGrants.lastIndex)
            readCalls++
            return effectiveGrants[idx]
        }

        override fun sleepMs(ms: Long) {
            sleepCalls++
        }
    }

    @Test
    fun grantDenyAndDefaultVerifyImmediatelyWhenConsistent() {
        val grantAccess = FakeAccess().apply {
            policyStates = mutableListOf(DevicePolicyManager.PERMISSION_GRANT_STATE_GRANTED)
            effectiveGrants = mutableListOf(true)
        }
        assertNull(
            applyAndVerifyPermissionGrant(
                "org.example.app",
                "android.permission.CAMERA",
                DevicePolicyManager.PERMISSION_GRANT_STATE_GRANTED,
                "grant",
                grantAccess
            )
        )
        assertEquals(0, grantAccess.sleepCalls)

        val denyAccess = FakeAccess().apply {
            policyStates = mutableListOf(DevicePolicyManager.PERMISSION_GRANT_STATE_DENIED)
            effectiveGrants = mutableListOf(false)
        }
        assertNull(
            applyAndVerifyPermissionGrant(
                "org.example.app",
                "android.permission.READ_CONTACTS",
                DevicePolicyManager.PERMISSION_GRANT_STATE_DENIED,
                "deny",
                denyAccess
            )
        )

        val defaultAccess = FakeAccess().apply {
            policyStates = mutableListOf(DevicePolicyManager.PERMISSION_GRANT_STATE_DEFAULT)
            effectiveGrants = mutableListOf(true) // effective state is user-controlled under default
        }
        assertNull(
            applyAndVerifyPermissionGrant(
                "org.example.app",
                "android.permission.RECORD_AUDIO",
                DevicePolicyManager.PERMISSION_GRANT_STATE_DEFAULT,
                "default",
                defaultAccess
            )
        )
    }

    @Test
    fun delayedPolicyAndEffectiveReadbackSettlesWithinBoundedRetries() {
        val access = FakeAccess().apply {
            policyStates = mutableListOf(
                DevicePolicyManager.PERMISSION_GRANT_STATE_DEFAULT,
                DevicePolicyManager.PERMISSION_GRANT_STATE_DEFAULT,
                DevicePolicyManager.PERMISSION_GRANT_STATE_GRANTED
            )
            effectiveGrants = mutableListOf(false, true, true)
        }
        assertNull(
            applyAndVerifyPermissionGrant(
                "org.example.app",
                "android.permission.ACCESS_FINE_LOCATION",
                DevicePolicyManager.PERMISSION_GRANT_STATE_GRANTED,
                "grant",
                access,
                maxReadbackAttempts = 5,
                retryDelayMs = 10L
            )
        )
        assertEquals(3, access.readCalls)
        assertEquals(2, access.sleepCalls)
    }

    @Test
    fun effectiveGrantedWithoutPolicyReadbackConfirmationIsNotFalselyCompliant() {
        val access = FakeAccess().apply {
            policyStates = mutableListOf(DevicePolicyManager.PERMISSION_GRANT_STATE_DEFAULT)
            effectiveGrants = mutableListOf(true)
        }
        assertEquals(
            "policy_control_unverified",
            applyAndVerifyPermissionGrant(
                "org.example.app",
                "android.permission.ACCESS_FINE_LOCATION",
                DevicePolicyManager.PERMISSION_GRANT_STATE_GRANTED,
                "grant",
                access,
                maxReadbackAttempts = 4,
                retryDelayMs = 10L
            )
        )
        assertEquals(4, access.readCalls)
        assertEquals(3, access.sleepCalls)
    }

    @Test
    fun distinguishesGenuineRejectionEffectiveMismatchAndFullMismatch() {
        val rejected = FakeAccess().apply { acceptSet = false }
        assertEquals(
            "rejected",
            applyAndVerifyPermissionGrant(
                "org.example.app",
                "android.permission.CAMERA",
                DevicePolicyManager.PERMISSION_GRANT_STATE_GRANTED,
                "grant",
                rejected
            )
        )

        val effectiveMismatch = FakeAccess().apply {
            policyStates = mutableListOf(DevicePolicyManager.PERMISSION_GRANT_STATE_GRANTED)
            effectiveGrants = mutableListOf(false)
        }
        assertEquals(
            "effective_state_mismatch",
            applyAndVerifyPermissionGrant(
                "org.example.app",
                "android.permission.CAMERA",
                DevicePolicyManager.PERMISSION_GRANT_STATE_GRANTED,
                "grant",
                effectiveMismatch,
                maxReadbackAttempts = 3,
                retryDelayMs = 10L
            )
        )

        val fullMismatch = FakeAccess().apply {
            policyStates = mutableListOf(DevicePolicyManager.PERMISSION_GRANT_STATE_DEFAULT)
            effectiveGrants = mutableListOf(false)
        }
        assertEquals(
            "state_mismatch",
            applyAndVerifyPermissionGrant(
                "org.example.app",
                "android.permission.ACCESS_COARSE_LOCATION",
                DevicePolicyManager.PERMISSION_GRANT_STATE_GRANTED,
                "grant",
                fullMismatch,
                maxReadbackAttempts = 3,
                retryDelayMs = 10L
            )
        )

        val defaultMismatch = FakeAccess().apply {
            policyStates = mutableListOf(DevicePolicyManager.PERMISSION_GRANT_STATE_GRANTED)
            effectiveGrants = mutableListOf(true)
        }
        assertEquals(
            "policy_state_mismatch",
            applyAndVerifyPermissionGrant(
                "org.example.app",
                "android.permission.CAMERA",
                DevicePolicyManager.PERMISSION_GRANT_STATE_DEFAULT,
                "default",
                defaultMismatch,
                maxReadbackAttempts = 3,
                retryDelayMs = 10L
            )
        )
    }
}
