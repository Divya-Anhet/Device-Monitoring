package com.company.deviceagent

import android.Manifest
import android.content.Context
import android.content.pm.PackageManager
import android.os.Build
import android.os.Environment
import android.provider.MediaStore
import android.util.Log
import androidx.core.content.ContextCompat
import java.io.File
import java.util.UUID

/**
 * Collects completed files from Android's public shared Downloads folder
 * when storage permission is granted, and enqueues metadata-only events
 * under source = "shared_downloads". Does not claim Chrome-specific attribution.
 */
object DownloadWatcher {
    private const val TAG = "DeviceAgent"

    fun hasStoragePermission(ctx: Context): Boolean {
        return if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.R) {
            Environment.isExternalStorageManager()
        } else {
            ContextCompat.checkSelfPermission(ctx, Manifest.permission.READ_EXTERNAL_STORAGE) ==
                PackageManager.PERMISSION_GRANTED
        }
    }

    fun sharedDownloadEventId(deviceUid: String, fileName: String, occurredAtMs: Long): String {
        val key = "shared-download:$deviceUid:$fileName:$occurredAtMs"
        return UUID.nameUUIDFromBytes(key.toByteArray()).toString()
    }

    fun collect(ctx: Context) {
        if (!Store.enrolled || Store.browserToken.isBlank()) return
        if (!hasStoragePermission(ctx)) {
            Log.d(TAG, "Shared Downloads permission not granted; skipping shared Downloads scan")
            return
        }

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
                    MediaStore.Downloads.SIZE,
                    MediaStore.Downloads.MIME_TYPE,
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
                    val sizeIdx = cursor.getColumnIndex(MediaStore.Downloads.SIZE)
                    val mimeIdx = cursor.getColumnIndex(MediaStore.Downloads.MIME_TYPE)
                    val modIdx = cursor.getColumnIndex(MediaStore.Downloads.DATE_MODIFIED)
                    val addIdx = cursor.getColumnIndex(MediaStore.Downloads.DATE_ADDED)
                    while (cursor.moveToNext()) {
                        val rawName = if (nameIdx >= 0) cursor.getString(nameIdx) else null
                        val name = rawName?.substringAfterLast('/')?.substringAfterLast('\\')?.trim()
                        if (name.isNullOrBlank() || name.startsWith(".")) continue
                        val sec = when {
                            modIdx >= 0 -> cursor.getLong(modIdx)
                            addIdx >= 0 -> cursor.getLong(addIdx)
                            else -> now / 1000L
                        }
                        val ms = sec * 1000L
                        if (ms <= sinceMs) continue
                        val size = if (sizeIdx >= 0 && !cursor.isNull(sizeIdx)) cursor.getLong(sizeIdx).takeIf { it >= 0L } else null
                        val mime = if (mimeIdx >= 0 && !cursor.isNull(mimeIdx)) cursor.getString(mimeIdx)?.trim()?.takeIf { it.isNotEmpty() } else null
                        if (ms > maxSeenMs) maxSeenMs = ms
                        if (seenNames.add(name)) {
                            BrowserEventQueue.enqueueSharedDownload(
                                eventId = sharedDownloadEventId(Store.deviceUid, name, ms),
                                fileName = name,
                                fileSize = size,
                                mimeType = mime,
                                occurredAtMs = ms
                            )
                        }
                    }
                }
            } catch (se: SecurityException) {
                Log.d(TAG, "MediaStore.Downloads permission not granted: ${se.message}")
            } catch (e: Exception) {
                Log.w(TAG, "MediaStore.Downloads query error: ${e.message}")
            }
        }

        // 2. Fallback scan of public Download directory (completed files only; never invent MIME types)
        try {
            @Suppress("DEPRECATION")
            val dlDir = Environment.getExternalStoragePublicDirectory(Environment.DIRECTORY_DOWNLOADS)
            if (dlDir != null && dlDir.exists() && dlDir.isDirectory) {
                dlDir.listFiles()?.forEach { file: File ->
                    if (!file.isFile || file.name.startsWith(".")) return@forEach
                    val lm = file.lastModified()
                    if (lm > sinceMs && seenNames.add(file.name)) {
                        if (lm > maxSeenMs) maxSeenMs = lm
                        BrowserEventQueue.enqueueSharedDownload(
                            eventId = sharedDownloadEventId(Store.deviceUid, file.name, lm),
                            fileName = file.name,
                            fileSize = file.length().takeIf { it >= 0L },
                            mimeType = null,
                            occurredAtMs = lm
                        )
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
