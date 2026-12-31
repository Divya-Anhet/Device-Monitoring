package com.company.deviceagent

import android.content.Context
import android.content.Intent
import android.content.pm.ApplicationInfo
import android.content.pm.PackageInfo
import android.view.inputmethod.InputMethodManager
import org.json.JSONObject

internal object KioskInventory {
    private val packageName = Regex("""[A-Za-z][A-Za-z0-9_]*(?:\.[A-Za-z][A-Za-z0-9_]*)+""")
    private val fingerprint = Regex("^[0-9a-f]{64}$")
    private val systemApps = setOf(
        "com.android.calculator2", "com.google.android.calculator",
        "com.android.deskclock", "com.google.android.deskclock",
        "com.android.camera2", "com.android.gallery3d"
    )

    fun validPackageName(value: String) = value.length <= 191 && packageName.matches(value)

    fun describe(c: Context, info: PackageInfo, launchable: Boolean): JSONObject {
        val state = if (launchable && validPackageName(info.packageName)) EnterprisePackages.installed(c, info.packageName) else null
        val signer = state?.let(EnterprisePackages::signerFingerprint)
        return JSONObject().put("system", isSystem(info.applicationInfo)).put("signer", signer ?: JSONObject.NULL)
            .put("eligible", state != null && signer != null && available(c, state))
    }

    fun verifies(c: Context, pkg: String, signer: String, version: Long): Boolean {
        if (!validPackageName(pkg) || !fingerprint.matches(signer)) return false
        val state = EnterprisePackages.installed(c, pkg) ?: return false
        return EnterprisePackages.versionCodeOf(state) == version &&
            EnterprisePackages.signerMatches(state, signer) && available(c, state)
    }

    private fun isSystem(ai: ApplicationInfo?) =
        ((ai?.flags ?: 0) and (ApplicationInfo.FLAG_SYSTEM or ApplicationInfo.FLAG_UPDATED_SYSTEM_APP)) != 0

    private fun available(c: Context, state: PackageInfo): Boolean {
        val pkg = state.packageName
        if (pkg == c.packageName || pkg == "android" || pkg == "com.carriez.flutter_hbb") return false
        if ((isSystem(state.applicationInfo) || pkg.startsWith("com.android.") || pkg.startsWith("com.google.android."))
            && pkg !in systemApps) return false
        if (((state.applicationInfo?.flags ?: 0) and ApplicationInfo.FLAG_PERSISTENT) != 0) return false
        if (EnterprisePackages.protectedRole(c, pkg) || state.applicationInfo?.enabled != true ||
            EnterprisePackages.isSuspendedCompat(c, pkg) == true) return false
        val home = Intent(Intent.ACTION_MAIN).addCategory(Intent.CATEGORY_HOME).setPackage(pkg)
        if (c.packageManager.queryIntentActivities(home, 0).isNotEmpty()) return false
        val methods = c.getSystemService(InputMethodManager::class.java)
        if (methods?.enabledInputMethodList.orEmpty().any { it.packageName == pkg }) return false
        return c.packageManager.getLaunchIntentForPackage(pkg) != null
    }
}
