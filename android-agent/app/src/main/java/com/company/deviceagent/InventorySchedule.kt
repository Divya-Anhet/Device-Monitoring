package com.company.deviceagent

internal class InventorySchedule {
    private var nextPeriodicSync = 0L
    private var retryAfter = 0L
    private var completedRefreshId: String? = null

    fun isDue(now: Long, packageChanged: Boolean, refreshId: String?): Boolean =
        now >= retryAfter && (packageChanged || now >= nextPeriodicSync ||
            (refreshId != null && refreshId != completedRefreshId))

    fun recordAttempt(now: Long, managed: Boolean, refreshId: String?, succeeded: Boolean) {
        if (succeeded) {
            retryAfter = 0L
            nextPeriodicSync = now + if (managed) 15 * 60_000L else 6 * 3600_000L
            if (refreshId != null) completedRefreshId = refreshId
        } else {
            retryAfter = now + 30_000L
        }
    }
}
