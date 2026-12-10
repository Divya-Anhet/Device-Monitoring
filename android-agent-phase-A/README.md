# Android agent (Kotlin) - Phase A1 + A2 + A3

Folder is fully separate from `agent-node/` and Laravel code. Nothing here touches Windows.

## Included
- A1: Device Owner (DPC) skeleton, QR provisioning entry points, consent screen, enroll, encrypted token, foreground-service heartbeat (>=30s)
- A2: installed apps (every 6h), app_focus (UsageEvents), idle_start/end, lock/unlock, login(boot)/logout(shutdown), offline queue with client_event_id
- A3: lock (lock-task full-screen), unlock, restart (result first, then reboot), executed-command ids
- Not yet: A4 FCM, A5 screen view (MediaProjection), A6 wipe/install/policies/location/alerts

## Build
Open `android-agent/` in Android Studio (Gradle sync creates the wrapper). Debug build allows http (local server); release is https-only.

## PoC on a real device (do this first)
1. Factory-reset phone, skip Google account.
2. Install debug APK: `adb install app-debug.apk`
3. `adb shell dpm set-device-owner com.company.deviceagent/.AdminReceiver`
4. Open app -> enter server URL + ENROLL token -> consent -> Enroll.
5. Check dashboard: online, battery/RAM/storage, apps, then Lock / Unlock / Restart.
6. Verify: usage-access auto-grant, lock activity appears from background, Xiaomi/Oppo/Vivo battery kill.

## Not verified yet
Code was written without a compiler or device in this environment: expect small compile fixes on first sync.
