package com.company.deviceagent

import android.content.Context
import android.util.Log
import org.json.JSONObject
import java.io.File

/**
 * Persistent queue for verified offline unlock events.
 * Flushed before processing heartbeat admin_locked state so conflict resolution
 * (should_relock=true) decides lock posture without being overwritten by stale heartbeats.
 */
object OfflineUnlockQueue {
    private const val TAG = "DeviceAgent"
    private lateinit var file: File

    fun init(c: Context) {
        file = File(c.applicationContext.filesDir, "offline_unlock_queue.jsonl")
    }

    @Synchronized
    fun enqueue(unlockedAtMs: Long, method: String = "hmac_challenge") {
        val obj = JSONObject()
            .put("unlocked_at", Fmt.utcIso(unlockedAtMs))
            .put("method", method)
        file.appendText(obj.toString() + "\n")
    }

    @Synchronized
    fun size(): Int = readAll().size

    @Synchronized
    fun isEmpty(): Boolean = readAll().isEmpty()

    @Synchronized
    private fun readAll(): List<String> =
        if (::file.isInitialized && file.exists()) {
            file.readLines().filter { it.isNotBlank() }
        } else {
            emptyList()
        }

    @Synchronized
    private fun dropFirst(n: Int) {
        val rest = readAll().drop(n)
        file.writeText(if (rest.isEmpty()) "" else rest.joinToString("\n") + "\n")
    }

    /**
     * Upload all queued offline unlock events in FIFO order.
     * Returns true when every queued event has been acknowledged (or permanently rejected as malformed),
     * false when any upload failed transiently and must be retried before processing admin_locked.
     */
    fun flush(context: Context): Boolean {
        val app = context.applicationContext
        val total = size()
        if (total == 0) return true
        Log.i(TAG, "OfflineUnlockQueue.flush: queued=$total")

        while (true) {
            val head = readAll().firstOrNull() ?: return true
            val payload = try {
                JSONObject(head)
            } catch (e: Exception) {
                Log.e(TAG, "OfflineUnlockQueue dropping corrupt entry: ${e.message}")
                dropFirst(1)
                continue
            }

            val r = try {
                Api.offlineUnlockEvent(payload)
            } catch (e: Exception) {
                Log.e(TAG, "OfflineUnlockQueue upload error, will retry: ${e.message}")
                return false
            }

            if (r.ok) {
                dropFirst(1)
                val shouldRelock = r.json?.optBoolean("should_relock", false) == true
                if (shouldRelock) {
                    val msg = r.json?.optString("lock_message")
                    Log.i(TAG, "OfflineUnlockQueue: server returned should_relock=true -> re-locking")
                    LockController.apply(app, true, msg, fromCommand = true)
                } else {
                    Log.i(TAG, "OfflineUnlockQueue: offline unlock acknowledged by server")
                }
                continue
            }

            // Keep unacknowledged events on 401, 429, or 5xx; drop only permanent client validation errors
            val permanentClientError = r.code in 400..499 && r.code != 401 && r.code != 429
            if (permanentClientError) {
                Log.e(TAG, "OfflineUnlockQueue dropping invalid event HTTP ${r.code}: ${r.message}")
                dropFirst(1)
                continue
            }

            Log.e(TAG, "OfflineUnlockQueue paused on HTTP ${r.code}, keeping queued event for retry")
            return false
        }
    }
}
