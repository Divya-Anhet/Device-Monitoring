package com.company.deviceagent

import android.accessibilityservice.AccessibilityService
import android.net.Uri
import android.util.Log
import android.view.accessibility.AccessibilityEvent
import android.view.accessibility.AccessibilityNodeInfo

/**
 * Observes Google Chrome's address bar (url_bar) via AccessibilityService
 * to record visited page URLs without needing Chrome extensions or root.
 */
class ChromeAccessibilityService : AccessibilityService() {
    companion object {
        private const val TAG = "DeviceAgent"
        private const val CHROME_PKG = "com.android.chrome"
        private const val URL_BAR_ID = "com.android.chrome:id/url_bar"
        private const val DEDUPE_WINDOW_MS = 10_000L

        /** Normalize Chrome address bar text to match server URL regex (strip query/fragment). */
        fun normalizeUrl(raw: String): String? {
            val trimmed = raw.trim()
            if (trimmed.isEmpty() || trimmed.contains(' ')) return null
            if (trimmed.startsWith("chrome://", ignoreCase = true) ||
                trimmed.startsWith("about:", ignoreCase = true)
            ) {
                return null
            }

            val withScheme = if (trimmed.startsWith("http://", ignoreCase = true) ||
                trimmed.startsWith("https://", ignoreCase = true)
            ) {
                trimmed
            } else if (trimmed.contains('.')) {
                "https://$trimmed"
            } else {
                return null
            }

            val uri = runCatching { Uri.parse(withScheme) }.getOrNull() ?: return null
            val scheme = uri.scheme?.lowercase() ?: return null
            val host = uri.host?.lowercase() ?: return null
            if (scheme !in listOf("http", "https") || !host.contains('.')) return null

            val portPart = if (uri.port != -1) ":${uri.port}" else ""
            val pathPart = uri.encodedPath?.takeIf { it.isNotEmpty() } ?: ""
            return "$scheme://$host$portPart$pathPart".take(4096)
        }
    }

    private var lastUrl: String = ""
    private var lastUrlAtMs: Long = 0L

    override fun onAccessibilityEvent(event: AccessibilityEvent?) {
        if (event == null || event.packageName?.toString() != CHROME_PKG) return
        val root = rootInActiveWindow ?: return

        val urlNodes: List<AccessibilityNodeInfo> = try {
            root.findAccessibilityNodeInfosByViewId(URL_BAR_ID) ?: emptyList()
        } catch (e: Exception) {
            emptyList()
        }

        for (node in urlNodes) {
            // Skip while the user is actively typing in the address bar
            if (node.isFocused) continue
            val text = node.text?.toString() ?: continue
            val normalized = normalizeUrl(text) ?: continue

            val now = System.currentTimeMillis()
            if (normalized == lastUrl && (now - lastUrlAtMs) < DEDUPE_WINDOW_MS) {
                continue
            }

            lastUrl = normalized
            lastUrlAtMs = now
            Log.d(TAG, "Chrome visit captured: $normalized")
            BrowserEventQueue.enqueueVisit(normalized, now)
        }
    }

    override fun onInterrupt() {
        // No-op
    }
}
