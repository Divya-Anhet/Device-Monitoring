package com.company.deviceagent

import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test
import java.security.MessageDigest

class ManagedKioskTest {
    @Test fun expiredOrRevokedLeaseCannotKeepTheKioskAuthorized() {
        assertTrue(kioskLeaseIsValid(9, 1000, 999, 9))
        assertFalse(kioskLeaseIsValid(9, 1000, 1000, 9))
        assertFalse(kioskLeaseIsValid(9, 1000, 999, null))
        assertFalse(kioskLeaseIsValid(9, 1000, 999, 10))
        assertFalse(kioskLeaseIsValid(0, 1000, 999, 0))
    }

    @Test fun offlineExitRequiresTheExactIssuedHighEntropyCode() {
        val fixture = "0123456789abcdef1122334455667788"
        val digest = MessageDigest.getInstance("SHA-256").digest(fixture.toByteArray())
            .joinToString("") { "%02x".format(it) }
        assertTrue(kioskRecoveryMatches(digest, " $fixture "))
        assertFalse(kioskRecoveryMatches(digest, "1234"))
        assertFalse(kioskRecoveryMatches(digest, fixture.replaceFirst('0', '1')))
    }

    @Test fun secureKeyguardBlocksKioskActivationWithoutBypassingCredentials() {
        assertTrue(isSecureKeyguardBlockingKiosk(isDeviceLocked = true, isKeyguardLocked = true, isDeviceSecure = true))
        assertTrue(isSecureKeyguardBlockingKiosk(isDeviceLocked = false, isKeyguardLocked = true, isDeviceSecure = true))
        assertFalse(isSecureKeyguardBlockingKiosk(isDeviceLocked = false, isKeyguardLocked = true, isDeviceSecure = false))
        assertFalse(isSecureKeyguardBlockingKiosk(isDeviceLocked = false, isKeyguardLocked = false, isDeviceSecure = true))
        assertFalse(isSecureKeyguardBlockingKiosk(isDeviceLocked = false, isKeyguardLocked = false, isDeviceSecure = false))
    }
}

