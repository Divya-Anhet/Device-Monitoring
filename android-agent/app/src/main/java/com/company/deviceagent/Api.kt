package com.company.deviceagent

import android.content.Context
import android.net.ConnectivityManager
import android.net.NetworkCapabilities
import android.util.Log
import okhttp3.MediaType.Companion.toMediaType
import okhttp3.OkHttpClient
import okhttp3.Request
import okhttp3.RequestBody
import okhttp3.HttpUrl.Companion.toHttpUrl
import okhttp3.RequestBody.Companion.toRequestBody
import org.json.JSONArray
import org.json.JSONObject
import java.io.File
import java.security.MessageDigest
import java.util.concurrent.TimeUnit

/** Same REST contract as the Windows agent: /api/v1/devices/... with Bearer dvt_ token. */
object Api {
    private const val TAG = "DeviceAgent"
    private val http = OkHttpClient.Builder()
        .followSslRedirects(false)
        .connectTimeout(15, TimeUnit.SECONDS).readTimeout(30, TimeUnit.SECONDS).build()
    private val managementHttp = http.newBuilder().followRedirects(false).build()
    private val screenHttp = http.newBuilder().callTimeout(8, TimeUnit.SECONDS).build()
    private val probeHttp = OkHttpClient.Builder()
        .followSslRedirects(false)
        .connectTimeout(3, TimeUnit.SECONDS).readTimeout(3, TimeUnit.SECONDS).build()
    private val JSON = "application/json; charset=utf-8".toMediaType()

    class Res(val code: Int, val json: JSONObject?, val browserScope: String? = null) {
        val ok get() = code in 200..299
        val message get() = json?.optString("message").takeUnless { it.isNullOrEmpty() } ?: "HTTP $code"
    }

    fun isHttps(server: String): Boolean = runCatching { server.toHttpUrl().isHttps }.getOrDefault(false)

    private fun base(server: String = Store.serverUrl): String {
        check(BuildConfig.DEBUG || isHttps(server)) { "Android release enrollment and monitoring require an HTTPS server." }
        return server.trim().trimEnd('/') + "/api/v1/devices"
    }

    private fun agentBase(server: String = Store.serverUrl): String {
        check(BuildConfig.DEBUG || isHttps(server)) { "Android release enrollment and monitoring require an HTTPS server." }
        return server.trim().trimEnd('/') + "/api/agent"
    }

    private fun post(url: String, pathLabel: String, body: JSONObject, auth: Boolean): Res =
        send(url, pathLabel, body.toString().toRequestBody(JSON), if (auth) Store.deviceToken else null, http)

    private fun send(
        url: String, pathLabel: String, body: RequestBody?, token: String?, client: OkHttpClient,
        browserScope: String? = null,
        websiteReportingKey: String? = null
    ): Res {
        val b = Request.Builder().url(url).header("Accept", "application/json")
        if (body != null) b.post(body)
        if (token != null) b.header("Authorization", "Bearer $token")
        if (browserScope != null) b.header("X-Browser-Queue-Scope", browserScope)
        if (!websiteReportingKey.isNullOrBlank()) b.header("X-Website-Reporting-Key", websiteReportingKey)
        return try {
            client.newCall(b.build()).execute().use { r ->
                val txt = r.body?.string().orEmpty()
                val j = try { JSONObject(txt) } catch (e: Exception) { null }
                if (pathLabel != "/frame" || !r.isSuccessful) Log.i(TAG, "HTTP POST $pathLabel -> ${r.code}")
                if (r.code == 401 && token?.startsWith("dvt_") == true && Enroller.clearUnauthorizedEnrollment(token)) {
                    Log.e(TAG, "HTTP 401 on $pathLabel -> clearing enrollment and releasing lock UI")
                    OverlayLockManager.hideIfShowing()
                    LockActivity.instance?.let { act -> act.runOnUiThread { act.release() } }
                }
                Res(r.code, j, r.header("X-Browser-Queue-Scope"))
            }
        } catch (e: Exception) {
            Log.e(TAG, "HTTP POST $pathLabel error: ${e.message}")
            throw e
        }
    }

    fun syncWebsitePolicy(body: JSONObject, reportingKey: String): Res =
        send(base() + "/website-policy/sync", "/website-policy/sync",
            body.toString().toRequestBody(JSON), Store.deviceToken, managementHttp, websiteReportingKey = reportingKey)

    fun enroll(server: String, body: JSONObject) =
        post(base(server) + "/enroll", "/enroll", body, false)

    fun prepareManagedEnrollment(server: String, token: String) =
        managementPost(server, "/android-management/prepare", JSONObject().put("enrollment_token", token))

    fun enrollManaged(server: String, body: JSONObject) = managementPost(server, "/enroll", body)

    private fun managementPost(server: String, endpoint: String, body: JSONObject): Res {
        check(ManagedProvisioning.isTrustedServer(server, BuildConfig.SERVER_URL))
        return send(base(server) + endpoint, endpoint, body.toString().toRequestBody(JSON), null, managementHttp)
    }

    fun syncAndroidPolicy() = managedPolicyPost("/android-policy/sync", JSONObject().put("protocol", 3).put("installed_kiosk", true).put("kiosk_continuity", true))

    fun reportKioskExit(version: Long, reason: String) =
        managedPolicyPost("/android-policy/kiosk-exit", JSONObject().put("version_id", version).put("reason", reason))

    fun reportAndroidPolicy(command: Long, result: JSONObject) =
        managedPolicyPost("/android-policy/commands/$command/result", result)

    private fun managedPolicyPost(endpoint: String, body: JSONObject): Res {
        val server = Store.serverUrl
        check(ManagedProvisioning.isTrustedServer(server, BuildConfig.SERVER_URL))
        return send(base(server) + endpoint, "/android-policy", body.toString().toRequestBody(JSON), Store.deviceToken, managementHttp)
    }

    fun pollEnterpriseApp() = managedPolicyPost("/android-apps/sync", JSONObject())

    fun reportEnterpriseApp(id: Long, result: JSONObject) = managedPolicyPost("/android-apps/$id/result", result)

    fun downloadEnterpriseApp(id: Long, target: File, expected: String): Boolean {
        val server = Store.serverUrl
        check(ManagedProvisioning.isTrustedServer(server, BuildConfig.SERVER_URL))
        val request = Request.Builder().url(base(server) + "/android-apps/$id/download")
            .header("Authorization", "Bearer "+Store.deviceToken).get().build()
        val max = 100L * 1024 * 1024
        val digest = MessageDigest.getInstance("SHA-256")
        managementHttp.newCall(request).execute().use { response ->
            val body = response.body ?: return false
            if (!response.isSuccessful || body.contentLength() > max) return false
            var count = 0L
            body.byteStream().use { input ->
                target.outputStream().use { output ->
                    val buffer = ByteArray(32 * 1024)
                    while (true) {
                        val size = input.read(buffer)
                        if (size == -1) break
                        count += size
                        if (count > max) return false
                        digest.update(buffer, 0, size)
                        output.write(buffer, 0, size)
                    }
                }
            }
        }
        return digest.digest().joinToString("") { "%02x".format(it) } == expected
    }

    fun supportStatus() = send(base() + "/status", "/status", null, Store.deviceToken, http)

    fun acceptSupportConsent() = post(
        base() + "/support-consent", "/support-consent", JSONObject().put("version", Consent.VERSION), true
    )

    fun acceptConsents(version: Int = Consent.VERSION) = post(
        base() + "/consents", "/consents", JSONObject().put("version", version), true
    )

    fun reportPolicyStatus(policyId: Long, version: Int, status: String, settingResults: JSONObject) = post(
        base() + "/policy-status",
        "/policy-status",
        JSONObject()
            .put("policy_profile_id", policyId)
            .put("version", version)
            .put("status", status)
            .put("setting_results", settingResults),
        true
    )

    fun reportLocation(lat: Double, lon: Double, accuracy: Double, recordedAtIso: String) = post(
        base() + "/location",
        "/location",
        JSONObject()
            .put("latitude", lat)
            .put("longitude", lon)
            .put("accuracy_meters", accuracy)
            .put("recorded_at", recordedAtIso),
        true
    )

    fun respondToRemoteSupport(id: Long, allow: Boolean): Res {
        check(isHttps(Store.serverUrl)) { "Remote support requires HTTPS." }
        return post(base() + "/remote-support/$id/respond", "/remote-support/respond", JSONObject().put("allow", allow), true)
    }

    fun heartbeat(body: JSONObject) =
        post(base() + "/heartbeat", "/heartbeat", body, true)

    fun activities(arr: JSONArray) =
        post(base() + "/activities", "/activities (${arr.length()})", JSONObject().put("activities", arr), true)

    fun applications(arr: JSONArray, refreshId: String? = null) =
        post(base() + "/applications", "/applications (${arr.length()})", JSONObject().put("applications", arr).apply {
            if (refreshId != null) put("inventory_refresh_id", refreshId)
        }, true)

    fun notifyRemoval() = send(
        base() + "/uninstall", "/uninstall", "{}".toRequestBody(JSON), Store.deviceToken, screenHttp
    )

    fun browserActivity(server: String, uid: String, browserToken: String, events: JSONArray, scope: String? = null): Res =
        send(
            base(server) + "/$uid/browser-activity",
            "/browser-activity (${events.length()})",
            JSONObject().put("events", events).toString().toRequestBody(JSON),
            browserToken,
            http,
            scope
        )

    fun commandResult(id: Long, status: String, msg: String) =
        post(
            base() + "/commands/$id/result",
            "/commands/$id/result",
            JSONObject().put("status", status).put("message", msg),
            true
        )

    fun offlineUnlockEvent(body: JSONObject) =
        post(base() + "/offline-unlock-event", "/offline-unlock-event", body, true)

    private fun screenPost(id: Long, action: String, body: RequestBody): Res {
        val server = Store.serverUrl
        val token = Store.deviceToken
        check(isHttps(server) && token.isNotBlank()) { "Screen sharing requires active enrollment over HTTPS." }
        return send(base(server) + "/screen-sessions/$id/$action", "/$action", body, token, screenHttp)
    }

    fun acknowledgeScreenShare(id: Long) =
        screenPost(id, "acknowledge", "{}".toRequestBody(JSON))

    fun respondToScreenShare(id: Long, approved: Boolean) = screenPost(
        id, "respond", JSONObject().put("allow", approved).put("consent_mode", "interactive")
            .toString().toRequestBody(JSON)
    )

    fun sendScreenFrame(id: Long, jpeg: ByteArray) =
        screenPost(id, "frame", jpeg.toRequestBody("image/jpeg".toMediaType()))

    fun endScreenShare(id: Long, reason: String) = screenPost(
        id, "end", JSONObject().put("reason", reason).toString().toRequestBody(JSON)
    )

    fun respondRemoteSession(sessionId: Long, decision: String, reason: String? = null): Res {
        val body = JSONObject().put("decision", decision)
        if (!reason.isNullOrBlank()) body.put("reason", reason)
        return post(
            agentBase() + "/remote-session/$sessionId/respond",
            "/agent/remote-session/$sessionId/respond",
            body,
            true
        )
    }

    fun sendRemoteSessionCredentials(sessionId: Long, rustdeskId: String, rustdeskPassword: String?): Res {
        val body = JSONObject().put("rustdesk_id", rustdeskId)
        if (!rustdeskPassword.isNullOrBlank()) body.put("rustdesk_password", rustdeskPassword)
        return post(
            agentBase() + "/remote-session/$sessionId/credentials",
            "/agent/remote-session/$sessionId/credentials",
            body,
            true
        )
    }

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
        if (!BuildConfig.DEBUG && !isHttps(Store.serverUrl)) return false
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
