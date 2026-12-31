package com.company.deviceagent

import android.Manifest
import android.annotation.SuppressLint
import android.content.Context
import android.content.pm.PackageManager
import android.location.Location
import android.location.LocationManager
import android.os.Build
import android.util.Log
import androidx.core.content.ContextCompat
import org.json.JSONObject

class LocationPolicyGate {
    var lastReportedAtMs: Long = 0L
        private set

    fun shouldCollect(enabledByPolicy: Boolean, intervalSeconds: Int, nowMs: Long): Boolean {
        if (!enabledByPolicy) return false
        val intervalMs = intervalSeconds.coerceAtLeast(60) * 1000L
        return lastReportedAtMs == 0L || (nowMs - lastReportedAtMs) >= intervalMs
    }

    fun markReported(nowMs: Long) {
        lastReportedAtMs = nowMs
    }
}

object LocationCollector {
    private const val TAG = "DeviceAgent"
    val gate = LocationPolicyGate()

    @SuppressLint("MissingPermission")
    fun collectIfDue(c: Context, policy: JSONObject?) {
        val settings = policy?.optJSONObject("settings") ?: return
        val enabled = settings.optBoolean("location_tracking_enabled", false)
        val intervalSec = settings.optInt("location_interval_seconds", 300)
        val now = System.currentTimeMillis()
        if (!gate.shouldCollect(enabled, intervalSec, now)) return

        DeviceOwnerSetup.grantLocationPermissions(c)
        val hasFine = ContextCompat.checkSelfPermission(c, Manifest.permission.ACCESS_FINE_LOCATION) == PackageManager.PERMISSION_GRANTED
        val hasCoarse = ContextCompat.checkSelfPermission(c, Manifest.permission.ACCESS_COARSE_LOCATION) == PackageManager.PERMISSION_GRANTED
        if (!hasFine && !hasCoarse) {
            Log.w(TAG, "Location opt-in enabled by policy, but location permission not granted")
            return
        }

        val lm = c.getSystemService(LocationManager::class.java) ?: return
        val fused = if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.S) {
            runCatching { lm.getLastKnownLocation(LocationManager.FUSED_PROVIDER) }.getOrNull()
        } else {
            null
        }
        val loc: Location = fused
            ?: lm.getLastKnownLocation(LocationManager.GPS_PROVIDER)
            ?: lm.getLastKnownLocation(LocationManager.NETWORK_PROVIDER)
            ?: return

        val res = runCatching {
            Api.reportLocation(loc.latitude, loc.longitude, loc.accuracy.toDouble(), Fmt.iso(now))
        }.getOrNull()

        if (res != null && res.ok) {
            gate.markReported(now)
        }
    }
}
