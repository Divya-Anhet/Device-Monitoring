package com.company.deviceagent

import android.content.Context
import android.content.Intent
import android.content.pm.PackageManager
import android.os.Bundle
import android.util.Log
import org.json.JSONObject

object PolicyManager {
    private const val TAG = "DeviceAgent"
    const val CHROME_PACKAGE = "com.android.chrome"

    private var lastAppliedKey: String? = null

    data class ChromeRestrictionsSpec(
        val urlBlocklist: List<String>,
        val incognitoModeAvailability: Int
    )

    fun buildChromeRestrictionsSpec(blockedUrls: List<String>, disableIncognito: Boolean): ChromeRestrictionsSpec {
        return ChromeRestrictionsSpec(
            urlBlocklist = blockedUrls.map { it.trim() }.filter { it.isNotEmpty() },
            incognitoModeAvailability = if (disableIncognito) 1 else 0
        )
    }

    /**
     * Build Chrome managed restrictions Bundle for DevicePolicyManager.setApplicationRestrictions.
     */
    fun buildChromeRestrictionsBundle(blockedUrls: List<String>, disableIncognito: Boolean): Bundle {
        val spec = buildChromeRestrictionsSpec(blockedUrls, disableIncognito)
        return Bundle().apply {
            putStringArray("URLBlocklist", spec.urlBlocklist.toTypedArray())
            putInt("IncognitoModeAvailability", spec.incognitoModeAvailability)
        }
    }

    fun applyFromHeartbeat(c: Context, policy: JSONObject?) {
        if (policy == null) return
        val policyId = policy.optLong("id", 0L)
        val version = policy.optInt("version", 0)
        if (policyId <= 0L || version <= 0) return

        val key = "$policyId:$version"
        if (lastAppliedKey == key) return

        val settings = policy.optJSONObject("settings") ?: JSONObject()
        val blockedArr = settings.optJSONArray("blocked_urls")
        val blockedUrls = mutableListOf<String>()
        if (blockedArr != null) {
            for (i in 0 until blockedArr.length()) {
                val u = blockedArr.optString(i, "").trim()
                if (u.isNotEmpty()) blockedUrls += u
            }
        }
        val disableIncognito = settings.optBoolean("disable_incognito", true)

        val allowedArr = settings.optJSONArray("allowed_browsers")
        val allowedBrowsers = mutableSetOf(CHROME_PACKAGE, c.packageName)
        if (allowedArr != null) {
            for (i in 0 until allowedArr.length()) {
                val pkg = allowedArr.optString(i, "").trim()
                if (pkg.isNotEmpty()) allowedBrowsers += pkg
            }
        }

        val results = JSONObject()
        if (!DeviceOwnerSetup.isOwner(c)) {
            results.put("url_blocklist", "failed: Device Owner required")
            results.put("disable_incognito", "failed: Device Owner required")
            results.put("browser_allowlist", "failed: Device Owner required")
            runCatching { Api.reportPolicyStatus(policyId, version, "failed", results) }
            lastAppliedKey = key
            return
        }

        val dpm = DeviceOwnerSetup.dpm(c)
        val admin = DeviceOwnerSetup.admin(c)

        val restrictionsApplied = runCatching {
            val bundle = buildChromeRestrictionsBundle(blockedUrls, disableIncognito)
            dpm.setApplicationRestrictions(admin, CHROME_PACKAGE, bundle)
            true
        }.getOrElse {
            Log.w(TAG, "setApplicationRestrictions failed: ${it.message}")
            false
        }
        results.put("url_blocklist", if (restrictionsApplied) "applied" else "failed")
        results.put("disable_incognito", if (restrictionsApplied) "applied" else "failed")

        // Hide non-allowlisted browsers
        val browserAllowlistOk = runCatching {
            val browserIntent = Intent(Intent.ACTION_VIEW, android.net.Uri.parse("https://example.com"))
            val resolved = c.packageManager.queryIntentActivities(browserIntent, PackageManager.MATCH_ALL)
            for (ri in resolved) {
                val pkg = ri.activityInfo?.packageName ?: continue
                if (!allowedBrowsers.contains(pkg)) {
                    runCatching { dpm.setApplicationHidden(admin, pkg, true) }
                }
            }
            true
        }.getOrDefault(false)
        results.put("browser_allowlist", if (browserAllowlistOk) "applied" else "failed")

        val status = if (restrictionsApplied && browserAllowlistOk) "applied"
            else if (restrictionsApplied || browserAllowlistOk) "partial"
            else "failed"

        lastAppliedKey = key
        runCatching { Api.reportPolicyStatus(policyId, version, status, results) }
    }
}
