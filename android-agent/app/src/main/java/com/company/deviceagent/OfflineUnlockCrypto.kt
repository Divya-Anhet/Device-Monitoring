package com.company.deviceagent

import java.security.MessageDigest
import java.security.SecureRandom
import java.util.Locale
import javax.crypto.Mac
import javax.crypto.spec.SecretKeySpec

/**
 * Computes and verifies offline challenge-response unlock codes.
 *
 * Matches app/Services/OfflineUnlockService.php byte-for-byte:
 * - UTF-8 bytes of the 64-char hex device_secret used directly as the HMAC-SHA256 key
 * - UTF-8 bytes of the challenge string hashed with HmacSHA256
 * - RFC-4226 dynamic truncation using offset = hmac[31] & 0x0F
 * - 31-bit big-endian integer mod 10^8, zero-padded to 8 digits
 *
 * Production upgrade note: Replace symmetric HMAC-SHA256 + shared device_secret with
 * Ed25519 asymmetric signing so only the server holds the private signing key while
 * endpoints verify unlock challenges locally using a pinned public key.
 */
object OfflineUnlockCrypto {
    private val secureRandom = SecureRandom()

    fun generateChallenge(random: SecureRandom = secureRandom): String =
        String.format(Locale.US, "%06d", random.nextInt(1_000_000))

    fun generateCode(challenge: String, deviceSecret: String): String {
        val mac = Mac.getInstance("HmacSHA256")
        mac.init(SecretKeySpec(deviceSecret.toByteArray(Charsets.UTF_8), "HmacSHA256"))
        val hmac = mac.doFinal(challenge.toByteArray(Charsets.UTF_8))
        val offset = hmac[31].toInt() and 0x0F
        val binary = ((hmac[offset].toInt() and 0x7F) shl 24) or
            ((hmac[offset + 1].toInt() and 0xFF) shl 16) or
            ((hmac[offset + 2].toInt() and 0xFF) shl 8) or
            (hmac[offset + 3].toInt() and 0xFF)
        return String.format(Locale.US, "%08d", binary % 100_000_000)
    }

    fun verifyCode(challenge: String, deviceSecret: String, candidate: String): Boolean {
        if (deviceSecret.isBlank() || challenge.isBlank()) return false
        val normalized = candidate.trim()
        if (normalized.length != 8 || !normalized.all { it.isDigit() }) return false
        val expected = generateCode(challenge, deviceSecret)
        return MessageDigest.isEqual(
            expected.toByteArray(Charsets.US_ASCII),
            normalized.toByteArray(Charsets.US_ASCII)
        )
    }
}
