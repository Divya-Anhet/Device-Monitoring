package com.company.deviceagent

import java.text.SimpleDateFormat
import java.util.Date
import java.util.Locale
import java.util.TimeZone

object Fmt {
    /** "8.0 GB" - same string format the Windows agent sends, so dashboard works unchanged. */
    fun gb(bytes: Long): String = String.format(Locale.US, "%.1f GB", bytes / 1024.0 / 1024.0 / 1024.0)
    fun iso(ms: Long): String = SimpleDateFormat("yyyy-MM-dd'T'HH:mm:ssXXX", Locale.US).format(Date(ms))
    fun utcIso(ms: Long): String = SimpleDateFormat("yyyy-MM-dd'T'HH:mm:ss'Z'", Locale.US).apply {
        timeZone = TimeZone.getTimeZone("UTC")
    }.format(Date(ms))
    fun utcIsoMs(ms: Long): String = SimpleDateFormat("yyyy-MM-dd'T'HH:mm:ss.SSS'Z'", Locale.US).apply {
        timeZone = TimeZone.getTimeZone("UTC")
    }.format(Date(ms))
    fun date(ms: Long): String = SimpleDateFormat("yyyy-MM-dd", Locale.US).format(Date(ms))
}

object Consent {
    const val VERSION = 1
    const val SUPPORT_TEXT = "An authorized administrator may request to view your screen for support. " +
        "You decide whether to share each time, and Android shows a sharing notification with a stop control.\n\n" +
        "If your organization enables RustDesk remote support, its optional Android Accessibility permission lets the support technician interact with the screen during an approved session. " +
        "You enable that permission separately in Android settings and can turn it off at any time. Accepting this notice authorizes neither screen capture nor input by itself."

    const val TEXT = "This device is company-owned and managed by your organization.\n\n" +
        "Collected: device info, battery/storage/RAM, installed apps, app usage, screen-on time, and (only when enabled by policy) periodic device location.\n" +
        "Admin actions: lock, restart, and (with your approval) screen viewing.\n\n" +
        "Never collected: passwords, keystrokes, messages, camera or microphone data.\n" +
        "Screen viewing always asks for your approval and shows an indicator while active.\n\n" + SUPPORT_TEXT
}
