package com.company.deviceagent

import android.app.Application

class AgentApp : Application() {
    override fun onCreate() {
        super.onCreate()
        Store.init(this)
        ActivityQueue.init(this)
        OfflineUnlockQueue.init(this)
    }
}
