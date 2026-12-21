package com.company.deviceagent

import android.util.Log
import org.json.JSONArray
import org.json.JSONObject
import java.util.UUID

/**
 * Persistent queue for mobile Chrome visit and download events,
 * posting batches of up to 50 to /api/v1/devices/{uid}/browser-activity.
 */
object BrowserEventQueue {
    private const val TAG = "DeviceAgent"
    private const val MAX_ITEMS = 200
    private const val BATCH_SIZE = 50
    private val lock = Any()

    fun enqueueVisit(url: String, occurredAtMs: Long = System.currentTimeMillis()) {
        val obj = JSONObject()
            .put("event_id", UUID.randomUUID().toString())
            .put("type", "visit")
            .put("occurred_at", Fmt.utcIsoMs(occurredAtMs))
            .put("url", url)
        enqueue(obj)
    }

    fun enqueueDownload(fileName: String, occurredAtMs: Long = System.currentTimeMillis()) {
        val cleanName = fileName.replace("/", "_").replace("\\", "_").trim().take(255)
        if (cleanName.isEmpty()) return

        val obj = JSONObject()
            .put("event_id", UUID.randomUUID().toString())
            .put("type", "download")
            .put("occurred_at", Fmt.utcIsoMs(occurredAtMs))
            .put("file_name", cleanName)
        enqueue(obj)
    }

    private fun enqueue(event: JSONObject) {
        synchronized(lock) {
            val arr = load()
            arr.put(event)
            while (arr.length() > MAX_ITEMS) {
                arr.remove(0)
            }
            Store.browserQueueJson = arr.toString()
        }
    }

    fun flush() {
        val uid = Store.deviceUid
        if (!Store.enrolled || uid.isBlank()) return

        if (Store.browserToken.isBlank()) {
            val tokRes = runCatching { Api.issueBrowserToken() }.getOrNull()
            val issued = tokRes?.takeIf { it.ok }?.json?.optString("browser_token").orEmpty()
            if (issued.isNotBlank()) {
                Store.browserToken = issued
            } else {
                return
            }
        }

        while (true) {
            val batch = synchronized(lock) {
                val arr = load()
                if (arr.length() == 0) return
                val sub = JSONArray()
                val n = minOf(BATCH_SIZE, arr.length())
                for (i in 0 until n) sub.put(arr.getJSONObject(i))
                sub
            }

            val res = try {
                Api.browserActivity(uid, Store.browserToken, batch)
            } catch (e: Exception) {
                Log.w(TAG, "browser-activity flush failed: ${e.message}")
                return
            }

            if (res.code == 401) {
                Log.w(TAG, "browser-activity returned 401; clearing browser token to re-issue")
                Store.browserToken = ""
                return
            }

            if (!res.ok) {
                Log.w(TAG, "browser-activity flush HTTP ${res.code}: ${res.message}")
                return
            }

            synchronized(lock) {
                val arr = load()
                val rem = JSONArray()
                for (i in batch.length() until arr.length()) rem.put(arr.getJSONObject(i))
                Store.browserQueueJson = rem.toString()
            }
            Log.i(TAG, "browser-activity synced ${batch.length()} event(s)")
        }
    }

    private fun load(): JSONArray {
        val raw = Store.browserQueueJson
        if (raw.isBlank()) return JSONArray()
        return runCatching { JSONArray(raw) }.getOrElse { JSONArray() }
    }
}
