package com.company.deviceagent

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
    private val JSON = "application/json; charset=utf-8".toMediaType()

    class Res(val code: Int, val json: JSONObject?) {
        val ok get() = code in 200..299
        val message get() = json?.optString("message").takeUnless { it.isNullOrEmpty() } ?: "HTTP $code"
    }

    private fun base(server: String = Store.serverUrl) = server.trimEnd('/') + "/api/v1/devices"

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
                    Log.e(TAG, "HTTP 401 on $pathLabel -> clearing enrollment")
                    Store.clearEnrollment()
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
}
