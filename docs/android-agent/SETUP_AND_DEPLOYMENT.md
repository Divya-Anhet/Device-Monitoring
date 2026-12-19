# Android Agent — Setup and Deployment Guide

## 1. Building the Android APK
1. Open `android-agent/` in Android Studio (or run via Gradle CLI with the included wrapper).
2. **Debug APK** (allows `http://` local dev servers):
   ```powershell
   cd android-agent
   .\gradlew.bat assembleDebug
   ```
   Output: `android-agent/app/build/outputs/apk/debug/app-debug.apk`.
3. **Signed Release APK** (enforces HTTPS only, `cleartext=false`):
   - Set `ANDROID_SERVER_URL_RELEASE` or pass `-PSERVER_URL_RELEASE=https://your-dashboard.example.com` to Gradle. Use the same HTTPS dashboard that issues the Android enrollment token.
   - Configure a release signing keystore in Android Studio (**Build > Generate Signed Bundle / APK**) or Gradle signing config (`secrets` must never be committed).
   - Host the signed APK at an HTTPS URL reachable by target devices (for QR provisioning only).
   - Compute the URL-safe Base64 SHA-256 checksum of the signing certificate for `.env`:
     ```bash
     keytool -exportcert -alias <alias> -keystore <keystore.jks> | openssl dgst -binary -sha256 | openssl base64 | tr '+/' '-_' | tr -d '='
     ```

### Verify screen sharing on a phone or tablet

1. Deploy the matching Laravel dashboard and install the signed APK. For an existing HTTP enrollment, have the administrator re-enroll the device with a fresh token over HTTPS.
2. Enable Device Agent notifications, enroll, and wait for the dashboard to show the device online.
3. Click **Request Screen View** on the device detail page. On the device, tap the notification, continue to Android approval, and select what to share.
4. Confirm the viewer shows the approved capture. Tap **Stop sharing** in the device notification and confirm the viewer ends and the session appears in the **Screen Sessions** report.
5. Repeat once with **Deny** and once by stopping from the dashboard. Confirm the denied request displays no frames.

## 2. Backend Environment Keys (`.env`)
| Key | Default | Purpose |
| :--- | :--- | :--- |
| `ANDROID_SHOW_PROVISIONING_QR` | `false` | Controls whether the Android Enterprise provisioning QR code renders on the one-time token banner. Currently `false` (hidden). |
| `ANDROID_AGENT_APK_URL` | *(empty)* | Public HTTPS download URL of the signed release APK (used when QR provisioning is enabled). |
| `ANDROID_AGENT_SIGNATURE_CHECKSUM` | *(empty)* | URL-safe Base64 SHA-256 signing certificate checksum for QR provisioning verification. |
| `MONITORING_ANDROID_HEARTBEAT_INTERVAL` | `30` | Server-instructed heartbeat interval in seconds for Android devices. |
| `MONITORING_ANDROID_OFFLINE_AFTER_SECONDS` | `120` | Seconds without heartbeat before an Android device is marked Offline. |
| `MONITORING_ANDROID_COMMAND_TIMEOUT_SECONDS` | `300` | Seconds before pending/sent commands on Android time out. |

> Always run `php artisan config:clear` after modifying `.env`.

## 3. Provisioning Modes Comparison

| Feature / Aspect | Mode 1: Device Owner via QR Factory Reset | Mode 2: Device Admin via Manual APK Install *(Current Demo)* | Mode 3: `adb shell dpm set-device-owner` |
| :--- | :--- | :--- | :--- |
| **Status / Role** | **Recommended for production** | **Supported for demo/testing (limited features)** | **Test only (lab devices)** |
| **Prerequisite** | Factory-reset device (tap welcome screen 6x) + HTTPS hosted APK | Sideload APK onto existing tablet; no wipe required | Clean device with **zero user accounts** logged in |
| **Capabilities** | Full LockTask kiosk mode, uninstall protection, auto-granted permissions, silent reboot | Overlay + `lockNow()` lock, usage tracking, inventory; **no silent restart, manual permissions, no kiosk lock** | Same runtime privileges as Mode 1 without hosting an APK |
| **Current Demo Setup** | Hidden behind `ANDROID_SHOW_PROVISIONING_QR=false` | **Used on Honor tablet (`HEY2_W09`, Android 14)** | Not usable on tablets with existing accounts |

### How to Re-Enable QR Display (Mode 1)
When ready to use factory-reset zero-touch QR provisioning in production:
1. Host a signed release APK over HTTPS and compute its certificate checksum.
2. Set in `.env`:
   ```dotenv
   ANDROID_SHOW_PROVISIONING_QR=true
   ANDROID_AGENT_APK_URL=https://your-server.example.com/downloads/device-agent.apk
   ANDROID_AGENT_SIGNATURE_CHECKSUM=<checksum>
   ```
3. Clear config cache (`php artisan config:clear`) and provision a new `android` device; the QR code will appear inside the one-time enrollment banner.

## 4. Manual Permissions Required Per Device (Mode 2)
When using manual APK installation (without Device Owner), grant these permissions via the in-app **Device Permissions Checklist** in `MainActivity`:

1. **Device Admin (`force-lock`)**: Enables `DevicePolicyManager.lockNow()` so the screen locks/turns off during admin Lock.
2. **Display over other apps (`SYSTEM_ALERT_WINDOW`)**: Required so `OverlayLockManager` covers Home, Recents, status bar, and all apps.
3. **Usage Access (`PACKAGE_USAGE_STATS`)**: Required for `UsageCollector` to track active apps and populate **Current Activity**.
4. **Battery Unrestricted**: Exempts the app from standard Android Doze throttling.
5. **Notifications (`POST_NOTIFICATIONS`)**: Keeps the persistent foreground management notification visible on Android 13+.

### Honor / MagicOS Specific Background Requirement
Honor tablets aggressively terminate background services even when standard Android battery exemption is enabled. On Honor devices, you **must** also configure manually:
- **Settings > Battery > App launch > Device Agent > Manage manually**
- Turn ON all three toggles:
  1. **Auto-launch**
  2. **Secondary launch**
  3. **Run in background**

### Optional ADB Grant Commands (USB Debugging Demo Prep)
```powershell
$adb = "$env:LOCALAPPDATA\Android\Sdk\platform-tools\adb.exe"
& $adb install -r android-agent\app\build\outputs\apk\debug\app-debug.apk
& $adb shell appops set com.company.deviceagent SYSTEM_ALERT_WINDOW allow
& $adb shell appops set com.company.deviceagent GET_USAGE_STATS allow
& $adb shell appops set com.company.deviceagent RUN_IN_BACKGROUND allow
& $adb shell appops set com.company.deviceagent RUN_ANY_IN_BACKGROUND allow
& $adb shell dumpsys deviceidle whitelist +com.company.deviceagent
& $adb shell am set-standby-bucket com.company.deviceagent active
& $adb shell pm grant com.company.deviceagent android.permission.POST_NOTIFICATIONS
```
