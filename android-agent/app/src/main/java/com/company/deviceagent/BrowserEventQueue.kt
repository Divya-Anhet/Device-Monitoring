package com.company.deviceagent

import android.app.DownloadManager
import android.content.Context
import okhttp3.HttpUrl.Companion.toHttpUrlOrNull
import org.json.JSONArray
import org.json.JSONObject
import java.util.UUID

/** Opt-in Work Browser & Shared Downloads reporting queue. */
object BrowserEventQueue {
    private const val MAX_ITEMS = 200
    private const val BATCH_SIZE = 50
    private val lock = Any()
    private data class Batch(val server: String, val uid: String, val key: String, val events: JSONArray, val scope: String?)

    fun enable(key: String, deviceToken: String, server: String, uid: String, scope: String?): Boolean = synchronized(lock) {
        if (deviceToken.isBlank() || Store.deviceToken != deviceToken || server != Store.serverUrl || uid != Store.deviceUid) return false
        val binding = BrowserQueueRecovery.binding(server, uid, scope)
        if (!BrowserQueueRecovery.canEnable(hasReports(), Store.browserQueueBinding, binding)) {
            if (Store.browserHeldReportsJson.isNotBlank()) return false
            Store.browserHeldReportsJson = JSONObject()
                .put("binding", Store.browserQueueBinding)
                .put("events", queue())
                .put("downloads", objectFrom(Store.workDownloadsJson))
                .toString()
            Store.browserQueueJson = ""
            Store.workDownloadsJson = ""
        }
        Store.browserQueueBinding = binding.orEmpty()
        Store.browserToken = key
        true
    }

    fun hasHeldReports(): Boolean = synchronized(lock) { Store.browserToken.isBlank() && hasReports() }

    fun hasQuarantinedReports(): Boolean = synchronized(lock) { Store.browserHeldReportsJson.isNotBlank() }

    fun suspendReporting() = synchronized(lock) {
        Store.browserToken = ""
    }

    fun clear() = synchronized(lock) {
        Store.browserToken = ""
        Store.browserQueueJson = ""
        Store.workDownloadsJson = ""
        Store.browserQueueBinding = ""
        Store.browserHeldReportsJson = ""
    }

    private fun hasReports() = queue().length() > 0 || objectFrom(Store.workDownloadsJson).length() > 0

    fun sanitizeUrl(url: String?): String? {
        if (url.isNullOrBlank()) return null
        val page = url.toHttpUrlOrNull()?.newBuilder()
            ?.username("")?.password("")?.query(null)?.fragment(null)?.build()?.toString() ?: return null
        return page.takeIf { it.length <= 4096 }
    }

    fun enqueueVisit(
        url: String,
        pageTitle: String? = null,
        occurredAtMs: Long = System.currentTimeMillis(),
        source: String = "work_browser"
    ) {
        val page = sanitizeUrl(url) ?: return
        val cleanTitle = pageTitle?.trim()?.takeIf { it.isNotEmpty() }?.take(255)
        synchronized(lock) {
            val item = event("visit", occurredAtMs, source = source).put("url", page)
            if (cleanTitle != null) item.put("page_title", cleanTitle)
            enqueue(item)
        }
    }

    fun enqueueSharedDownload(
        eventId: String,
        fileName: String,
        fileSize: Long?,
        mimeType: String?,
        occurredAtMs: Long
    ) {
        val cleanName = fileName.substringAfterLast('/').substringAfterLast('\\').trim().take(255)
        if (cleanName.isEmpty()) return
        synchronized(lock) {
            val item = event("download", occurredAtMs, eventId, "shared_downloads")
                .put("file_name", cleanName)
                .put("download_status", "completed")
            if (fileSize != null && fileSize >= 0L) item.put("file_size", fileSize)
            mimeType?.trim()?.takeIf { it.isNotEmpty() }?.take(127)?.let { item.put("mime_type", it) }
            enqueue(item)
        }
    }

    fun trackDownload(
        downloadId: Long,
        fileName: String,
        downloadUrl: String?,
        mimeType: String?,
        key: String
    ) = synchronized(lock) {
        if (!Store.enrolled || key.isBlank() || key != Store.browserToken) return
        val pending = objectFrom(Store.workDownloadsJson)
        if (pending.length() >= MAX_ITEMS) return
        val meta = JSONObject()
            .put("file_name", fileName)
        sanitizeUrl(downloadUrl)?.let { meta.put("download_url", it) }
        mimeType?.trim()?.takeIf { it.isNotEmpty() }?.take(127)?.let { meta.put("mime_type", it) }
        pending.put(downloadId.toString(), meta)
        Store.workDownloadsJson = pending.toString()
    }

    fun flush(context: Context) {
        val snapshot = synchronized(lock) {
            if (!Store.enrolled || Store.browserToken.isBlank()) return
            val stored = Store.browserQueueBinding
            val scope = BrowserQueueRecovery.scopeFor(Store.serverUrl, Store.deviceUid, stored)
            if (stored.isNotBlank() && scope == null) {
                suspendReporting()
                return
            }
            collectDownloads(context.getSystemService(DownloadManager::class.java))
            val queue = queue()
            if (queue.length() == 0) return
            val batch = JSONArray()
            for (i in 0 until minOf(BATCH_SIZE, queue.length())) batch.put(queue.getJSONObject(i))
            Batch(Store.serverUrl, Store.deviceUid, Store.browserToken, batch, scope)
        }
        val (server, uid, key, batch, scope) = snapshot
        val result = Api.browserActivity(server, uid, key, batch, scope)
        synchronized(lock) {
            if (server != Store.serverUrl || uid != Store.deviceUid || key != Store.browserToken) return
            if (result.code == 401 || result.code == 409) {
                suspendReporting()
            } else if (result.ok) {
                BrowserQueueRecovery.binding(server, uid, result.browserScope)?.let { Store.browserQueueBinding = it }
                val delivered = (0 until batch.length()).map { batch.getJSONObject(it).getString("event_id") }.toSet()
                val queue = queue()
                val remaining = JSONArray()
                for (index in 0 until queue.length()) {
                    val item = queue.getJSONObject(index)
                    if (item.getString("event_id") !in delivered) remaining.put(item)
                }
                Store.browserQueueJson = remaining.toString()
            }
        }
    }

    private fun collectDownloads(manager: DownloadManager) {
        val pending = objectFrom(Store.workDownloadsJson)
        if (pending.length() == 0) return
        for (id in pending.keys().asSequence().toList()) {
            var status = 0
            var totalSize: Long? = null
            var dmMime: String? = null
            manager.query(DownloadManager.Query().setFilterById(id.toLong()))?.use { cursor ->
                if (cursor.moveToFirst()) {
                    status = cursor.getInt(cursor.getColumnIndexOrThrow(DownloadManager.COLUMN_STATUS))
                    val sizeIdx = cursor.getColumnIndex(DownloadManager.COLUMN_TOTAL_SIZE_BYTES)
                    if (sizeIdx >= 0) totalSize = cursor.getLong(sizeIdx).takeIf { it >= 0L }
                    val mimeIdx = cursor.getColumnIndex(DownloadManager.COLUMN_MEDIA_TYPE)
                    if (mimeIdx >= 0) dmMime = cursor.getString(mimeIdx)?.trim()?.takeIf { it.isNotEmpty() }
                }
            } ?: continue

            val rawEntry = pending.opt(id)
            val fileName = when (rawEntry) {
                is JSONObject -> rawEntry.optString("file_name", "download")
                is String -> rawEntry
                else -> "download"
            }
            val downloadUrl = (rawEntry as? JSONObject)?.optString("download_url")?.takeIf { it.isNotBlank() }
            val fallbackMime = (rawEntry as? JSONObject)?.optString("mime_type")?.takeIf { it.isNotBlank() }
            val resolvedMime = dmMime ?: fallbackMime

            when (status) {
                DownloadManager.STATUS_SUCCESSFUL, DownloadManager.STATUS_FAILED -> {
                    val dlStatus = if (status == DownloadManager.STATUS_SUCCESSFUL) "completed" else "failed"
                    val eventId = UUID.nameUUIDFromBytes("work-download:${Store.deviceUid}:$id".toByteArray()).toString()
                    val item = event("download", System.currentTimeMillis(), eventId, "work_browser")
                        .put("file_name", fileName)
                        .put("download_status", dlStatus)
                    downloadUrl?.let { item.put("download_url", it) }
                    resolvedMime?.take(127)?.let { item.put("mime_type", it) }
                    if (status == DownloadManager.STATUS_SUCCESSFUL && totalSize != null) {
                        item.put("file_size", totalSize)
                    }
                    enqueue(item)
                    pending.remove(id)
                }
                0 -> pending.remove(id)
            }
        }
        Store.workDownloadsJson = pending.toString()
    }

    private fun event(
        type: String,
        at: Long,
        id: String = UUID.randomUUID().toString(),
        source: String = "work_browser"
    ) = JSONObject()
        .put("event_id", id)
        .put("type", type)
        .put("source", source)
        .put("occurred_at", Fmt.utcIsoMs(at))

    private fun enqueue(item: JSONObject) {
        if (!Store.enrolled || Store.browserToken.isBlank()) return
        val queue = queue()
        val id = item.getString("event_id")
        if ((0 until queue.length()).any { queue.getJSONObject(it).getString("event_id") == id }) return
        queue.put(item)
        while (queue.length() > MAX_ITEMS) queue.remove(0)
        Store.browserQueueJson = queue.toString()
    }

    private fun queue() = runCatching { JSONArray(Store.browserQueueJson) }.getOrElse { JSONArray() }
    private fun objectFrom(value: String) = runCatching { JSONObject(value) }.getOrElse { JSONObject() }
}

internal object BrowserQueueRecovery {
    private val scopeFormat = Regex("[a-f0-9]{64}")

    fun binding(server: String, uid: String, scope: String?): String? {
        if (server.isBlank() || uid.isBlank() || scope == null || !scopeFormat.matches(scope)) return null
        return "${server.trimEnd('/')}\n$uid\n$scope"
    }

    fun scopeFor(server: String, uid: String, stored: String): String? {
        val scope = stored.substringAfterLast('\n')
        return scope.takeIf { binding(server, uid, scope) == stored }
    }

    fun canEnable(hasReports: Boolean, stored: String, verified: String?): Boolean =
        !hasReports || (verified != null && stored == verified)
}
