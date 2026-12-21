package com.company.deviceagent

import android.content.Context
import android.os.Build
import android.os.Environment
import android.provider.MediaStore
import android.util.Log
import java.io.File

/**
 * Collects newly downloaded files from Android's shared Downloads store / folder
 * and enqueues them for /api/v1/devices/{uid}/browser-activity.
 */
object DownloadWatcher {
    private const val TAG = "DeviceAgent"

    fun collect(ctx: Context) {
        if (!Store.enrolled) return

        val now = System.currentTimeMillis()
        if (Store.downloadCursorMs == 0L) {
            // On first run, look back 24 hours
            Store.downloadCursorMs = now - 24 * 60 * 60 * 1000L
        }

        val sinceMs = Store.downloadCursorMs
        var maxSeenMs = sinceMs
        val seenNames = HashSet<String>()

        // 1. Query MediaStore.Downloads on Android 10+ (API 29+)
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.Q) {
            try {
                val projection = arrayOf(
                    MediaStore.Downloads.DISPLAY_NAME,
                    MediaStore.Downloads.DATE_ADDED,
                    MediaStore.Downloads.DATE_MODIFIED
                )
                val sinceSec = sinceMs / 1000L
                val selection = "${MediaStore.Downloads.DATE_MODIFIED} > ?"
                val args = arrayOf(sinceSec.toString())
                ctx.contentResolver.query(
                    MediaStore.Downloads.EXTERNAL_CONTENT_URI,
                    projection,
                    selection,
                    args,
                    "${MediaStore.Downloads.DATE_MODIFIED} ASC"
                )?.use { cursor ->
                    val nameIdx = cursor.getColumnIndex(MediaStore.Downloads.DISPLAY_NAME)
                    val modIdx = cursor.getColumnIndex(MediaStore.Downloads.DATE_MODIFIED)
                    val addIdx = cursor.getColumnIndex(MediaStore.Downloads.DATE_ADDED)
                    while (cursor.moveToNext()) {
                        val name = if (nameIdx >= 0) cursor.getString(nameIdx) else null
                        if (name.isNullOrBlank() || name.startsWith(".")) continue
                        val sec = when {
                            modIdx >= 0 -> cursor.getLong(modIdx)
                            addIdx >= 0 -> cursor.getLong(addIdx)
                            else -> now / 1000L
                        }
                        val ms = sec * 1000L
                        if (ms <= sinceMs) continue
                        if (ms > maxSeenMs) maxSeenMs = ms
                        if (seenNames.add(name)) {
                            BrowserEventQueue.enqueueDownload(name, ms)
                        }
                    }
                }
            } catch (se: SecurityException) {
                Log.d(TAG, "MediaStore.Downloads permission not granted: ${se.message}")
            } catch (e: Exception) {
                Log.w(TAG, "MediaStore.Downloads query error: ${e.message}")
            }
        }

        // 2. Fallback scan of public Download directory
        try {
            @Suppress("DEPRECATION")
            val dlDir = Environment.getExternalStoragePublicDirectory(Environment.DIRECTORY_DOWNLOADS)
            if (dlDir != null && dlDir.exists() && dlDir.isDirectory) {
                dlDir.listFiles()?.forEach { file: File ->
                    if (!file.isFile || file.name.startsWith(".")) return@forEach
                    val lm = file.lastModified()
                    if (lm > sinceMs && seenNames.add(file.name)) {
                        if (lm > maxSeenMs) maxSeenMs = lm
                        BrowserEventQueue.enqueueDownload(file.name, lm)
                    }
                }
            }
        } catch (se: SecurityException) {
            Log.d(TAG, "Downloads dir read permission not granted: ${se.message}")
        } catch (e: Exception) {
            Log.w(TAG, "Downloads dir scan error: ${e.message}")
        }

        if (maxSeenMs > sinceMs) {
            Store.downloadCursorMs = maxSeenMs
        }
    }
}
