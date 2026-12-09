package com.company.deviceagent

import android.content.Context
import android.net.ConnectivityManager
import android.net.NetworkCapabilities
import android.util.Log
import okhttp3.MediaType.Companion.toMediaType
import okhttp3.OkHttpClient
import okhttp3.Request
import okhttp3.RequestBody.Companion.toRequestBody
import org.json.JSONArray
import org.json.JSONObject
import java.util.concurrent.TimeUnit

/** Same REST contract as the Windows agent: /api/v1/devices/... with Bearer dvt_ token. */
object Api {
    private const val TAG = "DeviceAgent"
    private val http = OkHttpClient.Builder()
        .connectTimeout(15, TimeUnit.SECONDS).readTimeout(30, TimeUnit.SECONDS).build()
    private val probeHttp = OkHttpClient.Builder()
        .connectTimeout(3, TimeUnit.SECONDS).readTimeout(3, TimeUnit.SECONDS).build()
    private val JSON = "application/json; charset=utf-8".toMediaType()

    class Res(val code: Int, val json: JSONObject?) {
        val ok get() = code in 200..299
        val message get() = json?.optString("message").takeUnless { it.isNullOrEmpty() } ?: "HTTP $code"
    }

    private fun base(server: String = Store.serverUrl) = server.trim().trimEnd('/') + "/api/v1/devices"

    private fun post(url: String, pathLabel: String, body: JSONObject, auth: Boolean): Res {
        val b = Request.Builder().url(url).header("Accept", "application/json")
            .post(body.toString().toRequestBody(JSON))
        if (auth) b.header("Authorization", "Bearer ${Store.deviceToken}")
        return try {
            http.newCall(b.build()).execute().use { r ->
                val txt = r.body?.string().orEmpty()
                val j = try { JSONObject(txt) } catch (e: Exception) { null }
                Log.i(TAG, "HTTP POST $pathLabel -> ${r.code}")
                if (auth && r.code == 401) {
                    Log.e(TAG, "HTTP 401 on $pathLabel -> clearing enrollment and releasing lock UI")
                    Store.clearEnrollment()
                    OverlayLockManager.hideIfShowing()
                    LockActivity.instance?.let { act -> act.runOnUiThread { act.release() } }
                }
                Res(r.code, j)
            }
        } catch (e: Exception) {
            Log.e(TAG, "HTTP POST $pathLabel error: ${e.message}")
            throw e
        }
    }

    fun enroll(server: String, body: JSONObject) =
        post(base(server) + "/enroll", "/enroll", body, false)

    fun heartbeat(body: JSONObject) =
        post(base() + "/heartbeat", "/heartbeat", body, true)

    fun activities(arr: JSONArray) =
        post(base() + "/activities", "/activities (${arr.length()})", JSONObject().put("activities", arr), true)

    fun applications(arr: JSONArray) =
        post(base() + "/applications", "/applications (${arr.length()})", JSONObject().put("applications", arr), true)

    fun commandResult(id: Long, status: String, msg: String) =
        post(
            base() + "/commands/$id/result",
            "/commands/$id/result",
            JSONObject().put("status", status).put("message", msg),
            true
        )

    fun offlineUnlockEvent(body: JSONObject) =
        post(base() + "/offline-unlock-event", "/offline-unlock-event", body, true)

    fun hasNetworkTransport(context: Context): Boolean {
        val cm = context.getSystemService(ConnectivityManager::class.java)
        val caps = cm?.activeNetwork?.let { cm.getNetworkCapabilities(it) } ?: return false
        return caps.hasTransport(NetworkCapabilities.TRANSPORT_WIFI) ||
            caps.hasTransport(NetworkCapabilities.TRANSPORT_CELLULAR) ||
            caps.hasTransport(NetworkCapabilities.TRANSPORT_ETHERNET) ||
            caps.hasTransport(NetworkCapabilities.TRANSPORT_VPN)
    }

    /**
     * Quick reachability probe used to enforce the rule that offline unlock codes
     * cannot override an admin lock while the device can still talk to the server.
     */
    fun canReachServer(context: Context): Boolean {
        if (Store.serverUrl.isBlank() || Store.deviceToken.isBlank()) return false
        if (!hasNetworkTransport(context)) return false

        val req = Request.Builder()
            .url(base() + "/status")
            .header("Accept", "application/json")
            .header("Authorization", "Bearer ${Store.deviceToken}")
            .get()
            .build()
        return try {
            probeHttp.newCall(req).execute().use { r ->
                r.code in 200..499
            }
        } catch (_: Exception) {
            false
        }
    }
}
