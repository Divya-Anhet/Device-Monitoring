package com.company.deviceagent

import android.content.Context
import android.util.Log
import org.json.JSONArray
import org.json.JSONObject
import java.io.File

/** Persistent offline queue. client_event_id makes re-sending idempotent on the server. */
object ActivityQueue {
    private const val TAG = "DeviceAgent"
    private lateinit var file: File

    fun init(c: Context) {
        file = File(c.filesDir, "activity_queue.jsonl")
    }

    @Synchronized
    fun add(o: JSONObject) {
        file.appendText(o.toString() + "\n")
    }

    @Synchronized
    fun size(): Int = readAll().size

    @Synchronized
    private fun readAll(): List<String> =
        if (file.exists()) file.readLines().filter { it.isNotBlank() } else emptyList()

    @Synchronized
    private fun dropFirst(n: Int) {
        val rest = readAll().drop(n)
        file.writeText(if (rest.isEmpty()) "" else rest.joinToString("\n") + "\n")
    }

    fun flush() {
        val total = size()
        if (total == 0) return
        Log.i(TAG, "ActivityQueue.flush: queued=$total")
        while (true) {
            val batch = readAll().take(200)
            if (batch.isEmpty()) return
            val arr = JSONArray().also { a -> batch.forEach { a.put(JSONObject(it)) } }
            val r = Api.activities(arr)
            Log.i(TAG, "ActivityQueue POST batch=${batch.size} status=${r.code} msg=${r.message}")
            // success, or a permanent client error (don't let one bad batch block the queue forever)
            val drop = r.ok || (r.code in 400..499 && r.code != 401 && r.code != 429)
            if (!drop) {
                Log.e(TAG, "ActivityQueue.flush paused on HTTP ${r.code}")
                return
            }
            dropFirst(batch.size)
        }
    }
}
