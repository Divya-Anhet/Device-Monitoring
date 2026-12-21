package com.company.deviceagent

import android.app.DownloadManager
import android.content.Context
import okhttp3.HttpUrl.Companion.toHttpUrlOrNull
import org.json.JSONArray
import org.json.JSONObject
import java.util.UUID

/** Opt-in Work Browser reporting. Only download IDs issued by Work Browser are queried. */
object BrowserEventQueue {
    private const val MAX_ITEMS = 200
    private const val BATCH_SIZE = 50
    private val lock = Any()
    private data class Batch(val server: String, val uid: String, val key: String, val events: JSONArray)

    fun enable(key: String, deviceToken: String): Boolean = synchronized(lock) {
        if (deviceToken.isBlank() || Store.deviceToken != deviceToken) return false
        clear()
        Store.browserToken = key
        true
    }

    fun clear() = synchronized(lock) {
        Store.browserToken = ""
        Store.browserQueueJson = ""
        Store.workDownloadsJson = ""
    }

    fun enqueueVisit(url: String, occurredAtMs: Long = System.currentTimeMillis()) {
        val page = url.toHttpUrlOrNull()?.newBuilder()
            ?.username("")?.password("")?.query(null)?.fragment(null)?.build()?.toString() ?: return
        if (page.length > 4096) return
        synchronized(lock) {
            enqueue(event("visit", occurredAtMs).put("url", page))
        }
    }

    fun enqueueDownload(fileName: String, occurredAtMs: Long = System.currentTimeMillis()) {
        synchronized(lock) {
            enqueue(event("download", occurredAtMs).put("file_name", fileName))
        }
    }

    fun trackDownload(downloadId: Long, fileName: String, key: String) = synchronized(lock) {
        if (!Store.enrolled || key.isBlank() || key != Store.browserToken) return
        val pending = objectFrom(Store.workDownloadsJson)
        if (pending.length() >= MAX_ITEMS) return
        pending.put(downloadId.toString(), fileName)
        Store.workDownloadsJson = pending.toString()
    }

    fun flush(context: Context) {
        val snapshot = synchronized(lock) {
            if (!Store.enrolled || Store.browserToken.isBlank()) return
            collectDownloads(context.getSystemService(DownloadManager::class.java))
            val queue = queue()
            if (queue.length() == 0) return
            val batch = JSONArray()
            for (i in 0 until minOf(BATCH_SIZE, queue.length())) batch.put(queue.getJSONObject(i))
            Batch(Store.serverUrl, Store.deviceUid, Store.browserToken, batch)
        }
        val (server, uid, key, batch) = snapshot
        val result = Api.browserActivity(server, uid, key, batch)
        synchronized(lock) {
            if (uid != Store.deviceUid || key != Store.browserToken) return
            if (result.code == 401) {
                clear()
            } else if (result.ok) {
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
            val status = manager.query(DownloadManager.Query().setFilterById(id.toLong()))?.use { cursor ->
                if (cursor.moveToFirst()) cursor.getInt(cursor.getColumnIndexOrThrow(DownloadManager.COLUMN_STATUS))
                else 0
            } ?: continue
            when (status) {
                DownloadManager.STATUS_SUCCESSFUL -> {
                    val eventId = UUID.nameUUIDFromBytes("work-download:${Store.deviceUid}:$id".toByteArray()).toString()
                    enqueue(event("download", System.currentTimeMillis(), eventId).put("file_name", pending.getString(id)))
                    pending.remove(id)
                }
                DownloadManager.STATUS_FAILED, 0 -> pending.remove(id)
            }
        }
        Store.workDownloadsJson = pending.toString()
    }

    private fun event(type: String, at: Long, id: String = UUID.randomUUID().toString()) =
        JSONObject().put("event_id", id).put("type", type).put("occurred_at", Fmt.utcIsoMs(at))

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
