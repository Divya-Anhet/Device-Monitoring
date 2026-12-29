package com.company.deviceagent

import okhttp3.HttpUrl
import okhttp3.HttpUrl.Companion.toHttpUrlOrNull
import okhttp3.OkHttpClient
import okhttp3.Request
import org.json.JSONObject
import java.util.concurrent.TimeUnit

internal data class WebsiteRule(val host: String, val subdomains: Boolean, val port: Int?, val path: String?) {
    fun matches(url: HttpUrl): Boolean =
        (url.host == host || (subdomains && url.host.endsWith(".$host"))) &&
            (port == null || url.port == port) && (path == null || url.encodedPath == path)
}

internal object WebsitePolicy {
    private val browser = OkHttpClient.Builder().followRedirects(false).followSslRedirects(false)
        .callTimeout(10, TimeUnit.SECONDS).build()
    private val hostPattern = Regex("[a-z0-9-]+(?:[.][a-z0-9-]+)+")
    private val pathPattern = Regex("/[a-zA-Z0-9/_~.\\-]*")
    @Volatile var onChanged: (() -> Unit)? = null
    private var status: JSONObject? = null
    private data class Observation(val reportKey: String, val uid: String, val server: String, val data: JSONObject)
    private val observations = java.util.concurrent.ConcurrentLinkedQueue<Observation>()

    private fun observe(url: HttpUrl, policy: Snapshot, decision: String) {
        val key = Store.browserToken
        if (key.isBlank() || !hostPattern.matches(url.host)) return
        observations.add(Observation(key, Store.deviceUid, Store.serverUrl, JSONObject()
            .put("id", java.util.UUID.randomUUID().toString()).put("revision", policy.revision)
            .put("host", url.host).put("decision", decision).put("time", System.currentTimeMillis() / 1000)))
        while (observations.size > 50) observations.poll()
    }
    private var nextPoll = 0L

    data class Snapshot(val revision: Long, val mode: String, val rules: List<WebsiteRule>) {
        fun permits(url: HttpUrl): Boolean {
            if (!url.isHttps || url.username.isNotEmpty() || url.password.isNotEmpty()) return false
            if (url.host.endsWith(".") || '%' in url.encodedPath) return false
            val matches = rules.any { it.matches(url) }
            return when (mode) {
                "allowlist" -> matches
                "blocklist" -> !matches
                else -> true
            }
        }
    }

    private fun decode(policy: JSONObject): Snapshot {
        val revision = policy.getLong("revision")
        val mode = policy.getString("mode")
        val rules = policy.getJSONArray("rules")
        require(revision > 0 && mode in listOf("unrestricted", "allowlist", "blocklist") && rules.length() <= 250)
        return Snapshot(revision, mode, List(rules.length()) { index ->
            val item = rules.getJSONObject(index)
            val host = item.getString("host")
            val port = if (item.isNull("port")) null else item.getInt("port")
            val path = if (item.isNull("path")) null else item.getString("path")
            require(hostPattern.matches(host) && (port == null || port in 1..65535))
            require(path == null || pathPattern.matches(path))
            WebsiteRule(host, item.getBoolean("subdomains"), port, path)
        })
    }

    fun current(): Snapshot? {
        val raw = Store.websitePolicy
        if (raw.isBlank()) return null
        return runCatching { decode(JSONObject(raw)) }.getOrElse { Snapshot(0, "allowlist", emptyList()) }
    }

    @Synchronized fun sync() {
        val now = android.os.SystemClock.elapsedRealtime()
        if (now < nextPoll || !Api.isHttps(Store.serverUrl)) return
        nextPoll = now + 60_000
        val uid = Store.deviceUid
        val token = Store.deviceToken
        val server = Store.serverUrl
        val reportKey = Store.browserToken
        observations.removeIf { it.reportKey != reportKey || it.uid != uid || it.server != server }
        val batch = org.json.JSONArray(observations.map { it.data })
        val body = JSONObject((status ?: JSONObject()).toString()).put("events", batch)
        val response = Api.syncWebsitePolicy(body, reportKey)
        val accepted = response.json?.optJSONArray("accepted_events")
        if (response.ok && accepted != null) {
            val ids = (0 until accepted.length()).map { accepted.getString(it) }.toSet()
            observations.removeIf { it.data.getString("id") in ids }
        }
        if (!response.ok || uid != Store.deviceUid || token != Store.deviceToken || server != Store.serverUrl) return
        val payload = response.json?.optJSONObject("website_policy") ?: return
        val revision = payload.optLong("revision")
        val previous = current()
        if (revision < (previous?.revision ?: 0L) || revision < 1) return
        val candidate = runCatching { decode(payload) }.getOrNull()
        var result = "applied"
        var reason: String? = null
        if (candidate == null) {
            result = "unsupported"
            reason = "unsupported_rule"
        } else if (revision != previous?.revision && !Store.saveWebsitePolicy(payload.toString())) {
            result = "failed"
            reason = "storage_error"
        } else if (revision != previous?.revision) {
            onChanged?.invoke()
        }
        status = JSONObject().put("revision", revision).put("status", result)
            .put("scope", "android_work_browser").put("reason", reason)
    }

    fun fetch(raw: String, policy: Snapshot): Pair<HttpUrl, String> {
        var url = raw.toHttpUrlOrNull() ?: throw SecurityException()
        repeat(8) {
            if (current()?.revision != policy.revision) throw SecurityException()
            if (!policy.permits(url)) {
                observe(url, policy, "blocked")
                throw SecurityException()
            }
            val redirect = browser.newCall(Request.Builder().url(url).build()).execute().use { response ->
                if (response.code in listOf(301, 302, 303, 307, 308)) {
                    return@use response.header("Location") ?: throw SecurityException()
                }
                val body = response.body ?: throw IllegalStateException()
                if (!response.isSuccessful || body.contentType()?.subtype != "html") throw IllegalStateException()
                val source = body.source()
                if (source.request(1_048_577L)) throw IllegalStateException()
                observe(url, policy, "allowed")
                return url to source.readString(body.contentType()?.charset(Charsets.UTF_8) ?: Charsets.UTF_8)
            }
            url = url.resolve(redirect) ?: throw SecurityException()
        }
        throw IllegalStateException()
    }
}
