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

### Test Android restart, work browsing, and removal on the live server

Use a spare company-owned Android phone or tablet. Deploy the matching Laravel changes to the live dashboard through your normal release process, then install Device Agent **1.0.7** as a signed release APK built for that dashboard's **HTTPS** URL. Use the same signing key as the installed APK for an in-place update. Open Device Agent, verify the displayed server, and confirm the dashboard shows the test device **Online**. Keep enrollment codes and browser keys out of screenshots and logs.

**Remote restart**

1. On a manually enrolled Device Admin device, check that the dashboard's **Restart** button is disabled after a fresh heartbeat.
2. For the positive test, use a spare device already provisioned as **Device Owner**, or provision a factory-new test device through your approved QR setup using the live server. Check that Device Agent shows **Device Owner: true**.
3. Save open work. From the live dashboard, open that device, choose **Restart**, and confirm.
4. Verify Android actually reboots. Unlock the device normally, then wait for its next check-in. Under **Command History**, verify **Success** with **Android restarted and checked in**. If the system rejects the restart, verify the command reports **Failed** instead.

**Work Browser visits and downloads**

1. On the live dashboard, open the test device's **Chrome Activity** page and generate a browser key. Generating a key replaces any existing extension key for that device.
2. In Device Agent, tap **Work Browser**, then **Enable reporting**. Review the notice, enter that device's browser key, and verify the page shows **Reporting is on for this browser**.
3. Open a benign HTTPS test page in Work Browser. If available, include a harmless query string in the URL. Download a small public HTTPS file from the page and wait for Android's download-completed notification.
4. Wait for the next heartbeat, then check the dashboard's **Browser History** for the page without the query string, and **Download History** for the completed file name. Start a download and cancel it before completion to verify no completion entry appears.
5. Tap **Stop reporting** and repeat with a different page and file. Verify neither is added after another check-in. Visits in standalone Chrome are outside this flow.
6. To test remote revocation, enable reporting with a valid key again, revoke the key in the dashboard, and visit a new page. Verify it is rejected on upload. Reopen Work Browser and verify that reporting is off.

Use direct HTTPS downloads for this test. Work Browser transfers public files through Android Download Manager. Browser-session cookies and blob downloads are outside this flow.

**Removal alert** (run last on the manually enrolled test device)

1. With the device online and unlocked, open Device Agent and tap **Notify IT and remove Device Agent**. Review the notice and tap **Notify IT and continue**.
2. Verify the live dashboard immediately shows an **Agent Uninstall Alert** for the device and shows it offline. Then tap **Continue** on the device and confirm **Uninstall** in Android.
3. Verify Device Agent is gone from the device. Dismiss the alert in the dashboard. If you cancel the Android uninstall prompt, the app remains installed with enrollment already ended and requires a fresh enrollment token.
4. To check error handling, temporarily disconnect a separate test device, start the in-app removal flow, and verify Android's uninstall prompt only appears after the server acknowledges the removal request.

Android delivers its own uninstall confirmation after the app alerts the dashboard. A direct removal from Android Settings bypasses that in-app reporting flow. Device Owner removal remains an IT-managed offboarding operation.

## Custom DPC Phase 2 pilot

The existing `com.company.deviceagent/.AdminReceiver` is the Device Owner component. The scoped Phase 2 enrollment path requires Android 12 or later. Start physical acceptance on the spare Honor Pad 9 running Android 14. Manual enrollment and the existing unscoped monitoring path remain available for devices outside the pilot. Device Owner reports in Laravel are authenticated agent observations, rather than remote platform attestation. Phase 2 adds enrollment and status only.

### Prepare an isolated local environment

1. Use a local Laravel environment and an isolated SQLite database. Confirm the database path before running migrations. Use an HTTPS origin reachable from the emulator or tablet with a certificate it trusts. For the new endpoints, Laravel must see the request as HTTPS.
2. In that environment set `ANDROID_MANAGEMENT_ENABLED=true`, `APP_URL=https://your-dpc-test-host`, `ANDROID_AGENT_APK_URL=https://your-approved-host/device-agent.apk`, and `ANDROID_AGENT_SIGNATURE_CHECKSUM` to the URL-safe Base64 SHA-256 checksum of the APK signing certificate, without padding. Keep `ANDROID_SHOW_PROVISIONING_QR=false` for this pilot. The scoped page issues its own QR. Keep wipe disabled.
3. Run `php artisan migrate` against the local database. Create or use an existing local Super Admin and create an Android device record from **Devices**. Use a fresh pending record for the first managed enrollment. On an existing record with a hardware binding, first managed enrollment must match that binding.
4. Run `php artisan android-management:authorize "Pilot Organization" admin@example.test DEV-XXXXXXXX` locally with the real local account and device UID. This explicitly gives that Super Admin access to the organization and binds the record to it. Each further organization member requires an explicit operator authorization. A device cannot be reassigned to another organization through this command.
5. Build with `.\gradlew.bat testDebugUnitTest assembleRelease "-PSERVER_URL_RELEASE=https://your-dpc-test-host"` from `android-agent`. Sign the APK using the existing authorized Device Agent release identity for an in-place update. For a clean emulator-only test, a debug build can use its debug certificate with a matching dedicated test configuration. Host the signed file before generating the QR. Certificates and signing keys are different. Leave the private key in the approved signing system.

### Verify development provisioning

1. Use a disposable, account-free emulator with Android 12+ and no existing Device Owner. For an emulator that supports the documented development provisioning route, install the test APK and run `adb shell dpm set-device-owner com.company.deviceagent/.AdminReceiver` on that emulator only. This exercises Device Owner behavior and does not establish production QR eligibility.
2. Open the enrolled record's **Android management enrollment** page as a Super Admin who belongs to the configured organization. Choose **Issue 15-minute enrollment ticket**. The page shows the QR and a single-use ticket. Keep both out of screenshots, logs, and messages.
3. Enter the ticket into Device Agent and accept the notice. Check that the server goes from **Awaiting check in** to **Enrolled** after the agent heartbeat. Check the displayed API level, Device Owner status, and last management check-in. Verify the tablet still appears under the same device UID in the monitoring dashboard.
4. To test a lost or expired ticket, issue a replacement for the same record. If the account is locally unenrolled but the app is already Device Owner, use the recovery ticket in Device Agent. If the Setup Wizard is still open, use its replacement-ticket field. Successful recovery rotates access credentials and preserves the record and history. Revocation ends the pilot enrollment and invalidates outstanding tickets.

### Verify signed QR provisioning on an authorized tablet

1. Confirm [Google's custom DPC approval requirements](https://support.google.com/work/android/answer/16694822) and the signing identity's enrollment eligibility. Use a new or separately authorized factory-reset spare device with its backup and recovery details confirmed. If Google or the OEM blocks enrollment, stop and follow the official approval process.
2. Connect the tablet to a network that can reach the APK and Laravel HTTPS endpoints. On a supported Setup Wizard, tap the welcome screen six times to open the QR scanner. Scan a fresh ticket and complete Android Setup Wizard and Device Agent's consent screen. [Android dedicated-device provisioning](https://developer.android.com/work/dpc/dedicated-devices)
3. Verify Device Owner locally, then verify the same device UID, last check-in, and owner report in Laravel. Test an expired ticket, interrupted enrollment, reboot, sleep/wake, and continued monitoring with the signed build. ManageEngine, Miradore, Managed Google Play, and external EMM credentials are unnecessary for this path. Production approval and physical OEM behavior are separate from automated or emulator tests.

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
