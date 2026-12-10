# Android Agent — Troubleshooting Guide

## 1. `adb devices` Returns Empty / Device Not Detected
- Ensure the USB cable supports data transfer (not charge-only) and plug directly into the PC.
- On the tablet, open **Settings > System & updates > Developer options** and confirm **USB debugging** is enabled.
- Pull down the notification shade while plugged in and change USB mode from *Charge only* to **File Transfer (MTP)**.
- Unlock the tablet screen and accept **"Allow USB debugging?"** (check *Always allow from this computer*).

## 2. Running `adb` in Windows PowerShell (`adb : The term 'adb' is not recognized`)
- PowerShell does not search the current directory without `.\` and Android SDK `platform-tools` is often omitted from `PATH`.
- Either run with the full path:
  ```powershell
  & "$env:LOCALAPPDATA\Android\Sdk\platform-tools\adb.exe" devices
  ```
  or `cd "$env:LOCALAPPDATA\Android\Sdk\platform-tools"` and run `.\adb.exe devices`.

## 3. `dpm set-device-owner` Fails (`Not allowed to set the device owner because there are already some accounts on the device`)
- Android forbids setting Device Owner via `adb shell dpm set-device-owner` whenever **any** account (Google, Honor ID, work email, etc.) exists on the device.
- **Options:**
  - **For lab/production Device Owner:** Use a factory-reset device with no accounts added during initial setup (QR zero-touch provisioning when `ANDROID_SHOW_PROVISIONING_QR=true`, or `dpm set-device-owner` right after wiping before signing into accounts).
  - **For demo without wiping:** Activate **Device Admin (`force-lock`)** from the in-app **Device Permissions Checklist** and grant **Display over other apps** + **Usage Access**.

## 4. Device Shows Offline Right After Minimizing App (Honor / MagicOS)
- Honor MagicOS aggressively stops background apps when using *Manage automatically*.
- Open **Settings > Battery > App launch > Device Agent**, switch to **Manage manually**, and turn ON all three switches: **Auto-launch**, **Secondary launch**, and **Run in background**.
- Also verify **Battery unrestricted** shows `[OK]` in the app checklist, and confirm via ADB:
  ```powershell
  & "$env:LOCALAPPDATA\Android\Sdk\platform-tools\adb.exe" shell dumpsys activity services com.company.deviceagent
  ```
  Look for `isForeground=true` and check logs with `adb logcat -d -s DeviceAgent`.

## 5. Dashboard "Current Activity" Shows `"No activity yet"`
- **Cause:** Android blocks `UsageStatsManager.queryEvents()` unless **Usage Access** (`GET_USAGE_STATS`) is explicitly granted, and earlier versions only reported apps after they moved to the background.
- **Fix:** Tap **Enable Usage Access** in `MainActivity` (or run `adb shell appops set com.company.deviceagent GET_USAGE_STATS allow`), open an app such as Chrome for a few seconds, and check `adb logcat -d -s DeviceAgent` for:
  `UsageCollector: scanned=... enqueued=...` followed by `HTTP POST /activities (...) -> 200`.

## 6. Lock Screen Bypassed by Swiping Up to Launcher
- **Cause:** Starting only a lock `Activity` (`LockActivity`) allows the system home gesture / Recents swipe on non-Device-Owner devices.
- **Fix (Implemented):** `OverlayLockManager` renders a full-screen `WindowManager` `TYPE_APPLICATION_OVERLAY` view directly from `AgentService`, consuming all touch/key input and covering the status and navigation bars, paired with `DevicePolicyManager.lockNow()` and dynamic `lockScreenReceiver` re-lock on screen wake. Verify **Display over other apps** shows `[OK]` in `MainActivity`.

## 7. Restart Command Shows Blurred Popup on Tablet
- **Cause & Status:** **TBD (pending Task A).** `DevicePolicyManager.reboot()` requires Device Owner mode; capturing `logcat`, `screencap`, and `dumpsys window` while reproducing on the Honor tablet and implementing the graceful non-Device-Owner failure message is in progress under **Task A**.

## 8. Screen View Button Stuck Disabled at `"Waiting for employee approval"`
- **Cause:** Screen View (`MediaProjection`) is **Phase B: planned** and not implemented on Android. If a request was created earlier, `monitoring:maintain-screen-sessions` normally expires `requested` sessions after `30s`, **but only when Laravel's scheduler (`php artisan schedule:work` or cron) is running**.
- **Fix:**
  - Android now disables the **Request Screen View** button (`Not supported on Android yet (Phase B)`) and rejects direct requests server-side.
  - Ensure `php artisan schedule:work` is running in dev if using Screen View on Windows devices. Any stuck `requested` row in `screen_sessions` can be safely closed with `closeSession('expired', 'timeout')`.

## 9. `"Locked"` Badge Stays Visible After Unlock Reports Success
- **Cause:** `Lock` triggers `DevicePolicyManager.lockNow()`, putting the tablet on Android's native keyguard (`KeyguardManager.isKeyguardLocked == true`). On the next 30-second heartbeat, `SysInfo.kt` previously sent `locked_state = Store.adminLocked || km.isKeyguardLocked`, flipping `devices.locked_state` back to `true` (and `ACTION_SCREEN_OFF` queued `"lock"` activity events).
- **Fix (Code Applied — Reinstall APK Verification Pending):** Updated `SysInfo.kt` to report `Store.adminLocked` for `locked_state`, and updated `AgentService.kt` `screenReceiver` to emit only `idle_start` / `idle_end` for normal display sleep/wake. Rebuild and reinstall the APK onto the tablet to test live.
