package com.company.deviceagent

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test
import java.security.SecureRandom

class OfflineUnlockUnitTest {

    /**
     * Exact parity check against PHP app/Services/OfflineUnlockService::generateCode().
     *
     * Verified with PHP tinker:
     *   php artisan tinker --execute="echo App\Services\OfflineUnlockService::generateCode('482910', '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef') . PHP_EOL;"
     *   => 96487792
     *
     *   php artisan tinker --execute="echo App\Services\OfflineUnlockService::generateCode('000001', 'deadbeefdeadbeefdeadbeefdeadbeefdeadbeefdeadbeefdeadbeefdeadbeef') . PHP_EOL;"
     *   => 40088263
     */
    @Test
    fun hmacMatchesPhpOfflineUnlockServiceVectors() {
        val secret1 = "0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef"
        assertEquals("96487792", OfflineUnlockCrypto.generateCode("482910", secret1))
        assertTrue(OfflineUnlockCrypto.verifyCode("482910", secret1, "96487792"))
        assertFalse(OfflineUnlockCrypto.verifyCode("482910", secret1, "96487791"))
        assertFalse(OfflineUnlockCrypto.verifyCode("482910", "", "96487792"))

        val secret2 = "deadbeefdeadbeefdeadbeefdeadbeefdeadbeefdeadbeefdeadbeefdeadbeef"
        assertEquals("40088263", OfflineUnlockCrypto.generateCode("000001", secret2))
        assertTrue(OfflineUnlockCrypto.verifyCode("000001", secret2, "40088263"))
        assertFalse(OfflineUnlockCrypto.verifyCode("000001", secret2, "4008826"))
    }

    @Test
    fun challengeIsSixZeroPaddedDigits() {
        val rng = SecureRandom(byteArrayOf(1, 2, 3, 4))
        repeat(20) {
            val c = OfflineUnlockCrypto.generateChallenge(rng)
            assertEquals(6, c.length)
            assertTrue(c.all { it.isDigit() })
        }
    }

    @Test
    fun fiveWrongAttemptsTriggersSixtySecondLockoutAndResetsAfterExpiry() {
        var state = OfflineUnlockPolicy.AttemptState(failedAttempts = 0, lockoutUntilMs = 0L)
        val t0 = 1_700_000_000_000L

        for (attempt in 1..4) {
            val d = OfflineUnlockPolicy.evaluateAttempt(state, isCodeValid = false, nowMs = t0 + attempt)
            assertTrue(d is OfflineUnlockPolicy.AttemptDecision.Invalid)
            d as OfflineUnlockPolicy.AttemptDecision.Invalid
            assertEquals(5 - attempt, d.attemptsRemaining)
            state = d.nextState
            assertEquals(attempt, state.failedAttempts)
            assertEquals(0L, state.lockoutUntilMs)
        }

        // 5th wrong attempt engages 60s lockout
        val fifth = OfflineUnlockPolicy.evaluateAttempt(state, isCodeValid = false, nowMs = t0 + 100)
        assertTrue(fifth is OfflineUnlockPolicy.AttemptDecision.LockedOut)
        fifth as OfflineUnlockPolicy.AttemptDecision.LockedOut
        assertEquals(60, fifth.remainingSeconds)
        state = fifth.nextState
        assertEquals(5, state.failedAttempts)
        assertEquals(t0 + 100 + 60_000L, state.lockoutUntilMs)

        // Even a valid code cannot unlock while lockout is active
        val duringLockout = OfflineUnlockPolicy.evaluateAttempt(state, isCodeValid = true, nowMs = t0 + 30_100)
        assertTrue(duringLockout is OfflineUnlockPolicy.AttemptDecision.LockedOut)
        duringLockout as OfflineUnlockPolicy.AttemptDecision.LockedOut
        assertEquals(30, duringLockout.remainingSeconds)

        // After 60s expires, a valid code unlocks cleanly
        val afterExpiry = OfflineUnlockPolicy.evaluateAttempt(state, isCodeValid = true, nowMs = state.lockoutUntilMs)
        assertTrue(afterExpiry is OfflineUnlockPolicy.AttemptDecision.Success)
    }

    @Test
    fun offlineGraceDisabledByDefaultAndExpiresOnlyWhenEnabled() {
        val lastOk = 1_700_000_000_000L
        assertFalse(OfflineUnlockPolicy.isGraceExpired(lastOk, lastOk + 600_000L, 120))
        assertFalse(OfflineUnlockPolicy.isGraceExpired(0L, lastOk + 200_000L, 120, graceLockEnabled = true))
        assertFalse(OfflineUnlockPolicy.isGraceExpired(lastOk, lastOk + 119_999L, 120, graceLockEnabled = true))
        assertTrue(OfflineUnlockPolicy.isGraceExpired(lastOk, lastOk + 120_000L, 120, graceLockEnabled = true))
        assertTrue(OfflineUnlockPolicy.isGraceExpired(lastOk, lastOk + 45_000L, 45, graceLockEnabled = true))
    }

    @Test
    fun buildConfigServerUrlIsValidAndNormalized() {
        val url = BuildConfig.SERVER_URL
        assertTrue(url.isNotBlank())
        assertTrue(url.startsWith("http://") || url.startsWith("https://"))
        assertFalse(url.endsWith("/"))
        assertEquals("https://15.252.184.240", Enroller.normalizeServerUrl(" https://15.252.184.240/// "))
    }

    @Test
    fun offlineCardHiddenWhenOnlineAndShownWhenOfflineOrGraceLocked() {
        assertFalse(
            OfflineUnlockPolicy.shouldShowOfflineUnlockCard(
                adminLocked = true,
                graceLocked = false,
                serverReachable = true
            )
        )
        assertTrue(
            OfflineUnlockPolicy.shouldShowOfflineUnlockCard(
                adminLocked = true,
                graceLocked = false,
                serverReachable = false
            )
        )
        assertFalse(
            OfflineUnlockPolicy.shouldShowOfflineUnlockCard(
                adminLocked = false,
                graceLocked = true,
                serverReachable = true
            )
        )
        assertTrue(
            OfflineUnlockPolicy.shouldShowOfflineUnlockCard(
                adminLocked = false,
                graceLocked = true,
                serverReachable = true,
                graceLockEnabled = true
            )
        )
        assertFalse(
            OfflineUnlockPolicy.shouldShowOfflineUnlockCard(
                adminLocked = false,
                graceLocked = false,
                serverReachable = false
            )
        )
    }

    @Test
    fun reachabilityDebouncesThreeFailuresUnlessNoNetworkTransport() {
        val f1 = OfflineUnlockPolicy.nextReachabilityState(true, 0, probeSucceeded = false, hasNetworkTransport = true)
        assertEquals(true to 1, f1)

        val f2 = OfflineUnlockPolicy.nextReachabilityState(f1.first, f1.second, probeSucceeded = false, hasNetworkTransport = true)
        assertEquals(true to 2, f2)

        val f3 = OfflineUnlockPolicy.nextReachabilityState(f2.first, f2.second, probeSucceeded = false, hasNetworkTransport = true)
        assertEquals(false to 3, f3)

        val recovered = OfflineUnlockPolicy.nextReachabilityState(f3.first, f3.second, probeSucceeded = true, hasNetworkTransport = true)
        assertEquals(true to 0, recovered)

        val noTransport = OfflineUnlockPolicy.nextReachabilityState(true, 0, probeSucceeded = false, hasNetworkTransport = false)
        assertEquals(false to 3, noTransport)
    }
}
