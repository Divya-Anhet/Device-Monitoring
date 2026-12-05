package com.company.deviceagent

import android.content.Context
import org.json.JSONArray
import org.json.JSONObject
import java.io.File

/** Persistent offline queue. client_event_id makes re-sending idempotent on the server. */
object ActivityQueue {
    private lateinit var file: File
    fun init(c: Context) { file = File(c.filesDir, "activity_queue.jsonl") }

    @Synchronized fun add(o: JSONObject) { file.appendText(o.toString() + "\n") }

    @Synchronized private fun readAll(): List<String> =
        if (file.exists()) file.readLines().filter { it.isNotBlank() } else emptyList()

    @Synchronized private fun dropFirst(n: Int) {
        val rest = readAll().drop(n)
        file.writeText(if (rest.isEmpty()) "" else rest.joinToString("\n") + "\n")
    }

    fun flush() {
        while (true) {
            val batch = readAll().take(200)
            if (batch.isEmpty()) return
            val arr = JSONArray().also { a -> batch.forEach { a.put(JSONObject(it)) } }
            val r = Api.activities(arr)
            // success, or a permanent client error (don't let one bad batch block the queue forever)
            val drop = r.ok || (r.code in 400..499 && r.code != 401 && r.code != 429)
            if (!drop) return
            dropFirst(batch.size)
        }
    }
}
