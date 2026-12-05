# Android Agent — Technical Specification

## 1. Overview & Scope
The Android Device Agent (`android-agent/`, application ID `com.company.deviceagent`) is a native Kotlin Android client that integrates with the existing Device Monitoring Laravel 12 backend using the same `/api/v1/devices/*` REST contract as the Windows agent (`agent-node/`).

**Scope (Phase A — Implemented + In-Progress):**
- Enrollment (manual one-time `ENROLL-*` token; zero-touch QR provisioning code exists but is hidden behind `ANDROID_SHOW_PROVISIONING_QR=false`).
- Device telemetry heartbeat (`30s` minimum interval), battery/RAM/storage/OS/lock state reporting.
- App inventory sync (`every 6h`) and app foreground usage / screen idle tracking (`UsageEvents`).
- Remote admin lock / unlock via full-screen `WindowManager` overlay (`TYPE_APPLICATION_OVERLAY`), `DevicePolicyManager.lockNow()`, and Device Owner `startLockTask()` / `LockActivity` fallback.
- Remote restart command: **TBD (pending Task A)**.
- Keepalive resilience (`startForeground`, `START_STICKY`, `onTaskRemoved`, `AlarmManager`, `WorkManager`, `BOOT_COMPLETED` / `MY_PACKAGE_REPLACED`).

**Out of Scope (Phase B: planned):**
- **Screen viewing (`MediaProjection`)** is **Phase B: planned**. On Android devices, the `"Request Screen View"` button is disabled on the admin dashboard (`Not supported on Android yet (Phase B)`) and rejected server-side.
- Firebase Cloud Messaging (`FCM` push wakeups; `devices.fcm_token` column exists as nullable placeholder).
- Remote wipe, silent APK install, geofencing/location, and custom policy payloads (`device_commands.payload` column exists as nullable placeholder).

## 2. Supported Platforms & Tech Stack
- **Minimum Android Version:** Android 8.0 (`minSdk = 26`)
- **Target / Compile SDK:** Android 14 (`compileSdk = 34`, `targetSdk = 34`)
- **Tested Hardware:** Honor tablet (`HEY2_W09`, `HNHEY2-Q`) running Android 14 (SDK 34) in Device Admin (`force-lock`) mode
- **Language & Toolchain:**
  - Kotlin (`org.jetbrains.kotlin.android` `1.9.24`), Java 17 bytecode target
  - Android Gradle Plugin `8.5.2`, Gradle `9.6.0`
  - Cleartext HTTP enabled only in `debug` builds (`cleartext=true` manifest placeholder); `release` enforces HTTPS (`cleartext=false`)
- **Libraries (`app/build.gradle.kts`):**
  - `androidx.core:core-ktx:1.13.1`
  - `androidx.security:security-crypto:1.1.0`
  - `androidx.work:work-runtime-ktx:2.9.1`
  - `com.squareup.okhttp3:okhttp:4.12.0`
  - `org.jetbrains.kotlinx:kotlinx-coroutines-android:1.8.1`
- **Backend Additions:** Laravel 12, `simplesoftwareio/simple-qrcode:^4.2` (SVG QR output)

## 3. Package Structure (`android-agent/app/src/main/java/com/company/deviceagent/`)
| File | Role |
| :--- | :--- |
| `ActivityQueue.kt` | Persistent JSONL offline activity queue (`activity_queue.jsonl`) with 200-event batching and HTTP flush. |
| `AdminReceiver.kt` | `DeviceAdminReceiver` subclass handling `PROFILE_PROVISIONING_COMPLETE` extras for Device Owner setup. |
| `AgentApp.kt` | `Application` entry point initializing `Store` and `ActivityQueue`. |
| `AgentService.kt` | Persistent foreground service running the 30s+ heartbeat loop, command polling, and dynamic lock screen receiver. |
| `Api.kt` | OkHttp JSON REST client for `/api/v1/devices/*` with `Bearer dvt_` auth and `401` revocation handling. |
| `AppInventory.kt` | Collects non-hidden installed packages (name, version, package ID, install date, APK size) for `/applications`. |
| `BootReceiver.kt` | `BroadcastReceiver` restoring lock enforcement and starting `AgentService` on boot or package update. |
| `CommandHandler.kt` | Deduplicates command IDs, dispatches `lock` / `unlock` / `restart`, and posts `/commands/{id}/result`. |
| `DeviceOwnerSetup.kt` | `DevicePolicyManager` helper for Device Owner / Device Admin checks, `lockNow()`, and Device Owner policies. |
| `Enroller.kt` | Performs `/enroll` handshake using `ANDROID_ID` (`android-<id>`), saves token/UID, and starts `AgentService`. |
| `Events.kt` | Builds and enqueues telemetry event JSON objects (`login`, `logout`, `lock`, `unlock`, `app_focus`, `idle_start`, `idle_end`). |
| `Fmt.kt` | Formatting helpers (`gb`, ISO-8601 timestamps, `yyyy-MM-dd`) and `Consent.TEXT` notice constant. |
| `Keepalive.kt` | Watchdog scheduler combining `AlarmManager` (`setExactAndAllowWhileIdle` fallback) and `WorkManager` (`KeepaliveWorker`). |
| `LockActivity.kt` | Full-screen fallback Activity (`activity_only`) and LockTask host (`device_owner`). |
| `LockController.kt` | Coordinates overlay vs `LockActivity` vs `lockNow()` across lock/unlock and state re-enforcement. |
| `MainActivity.kt` | Launch UI with enrollment form, 5-item permission/battery checklist, and Honor background setup hint. |
| `OverlayLockManager.kt` | `WindowManager` `TYPE_APPLICATION_OVERLAY` full-screen view blocking touch/keys and system bars without a close button. |
| `PolicyComplianceActivity.kt` | Android 9+ Device Owner provisioning consent handler (`ADMIN_POLICY_COMPLIANCE`). |
| `ProvisioningModeActivity.kt` | Android 10+ Device Owner mode selector (`GET_PROVISIONING_MODE` -> `PROVISIONING_MODE_FULLY_MANAGED_DEVICE`). |
| `Store.kt` | `EncryptedSharedPreferences` wrapper (AES256_SIV keys, AES256_GCM values) storing URL, token, UID, lock state, and executed IDs. |
| `SysInfo.kt` | Builds the `/heartbeat` JSON payload (model, battery, RAM, storage, OS, lock state, username). |
| `Ui.kt` | Lightweight programmatic `LinearLayout`, `TextView`, `Button`, and `EditText` helpers. |
| `UsageCollector.kt` | Queries `UsageStatsManager.queryEvents()` for foreground app focus slices and queues `app_focus` events. |

## 4. Component Architecture
- **`AgentService`**: Runs `START_STICKY` as a foreground service (`specialUse`), maintains a single `Dispatchers.IO` coroutine loop (`>= 30s`), sends heartbeats, runs `UsageCollector.collect()`, flushes `ActivityQueue`, syncs `AppInventory` every 6 hours, registers `screenReceiver` (`ACTION_SCREEN_OFF`, `ACTION_SCREEN_ON`, `ACTION_USER_PRESENT`, `ACTION_SHUTDOWN`) for idle tracking, and dynamically registers `lockScreenReceiver` only while `Store.adminLocked` is `true` to re-attach the overlay and re-trigger `lockNow()` after ~1s on screen wake.
- **`OverlayLockManager`**: Adds/updates/removes a focusable full-screen `View` on `WindowManager` via main-thread synchronous latch (`2s` timeout). Uses `TYPE_APPLICATION_OVERLAY`, `FLAG_LAYOUT_IN_SCREEN`, `FLAG_LAYOUT_NO_LIMITS`, `FLAG_KEEP_SCREEN_ON`, immersive navigation/status bar hiding, and consumes all touch/key events (`{ _, _ -> true }`).
- **`LockController`**: Evaluates `DeviceOwnerSetup.isOwner()`, `DeviceOwnerSetup.isAdminActive()`, and `OverlayLockManager.canDraw()`, applies the appropriate lock mechanism, persists `Store.adminLocked` synchronously via `SharedPreferences.Editor.commit()`, enqueues `"lock"` / `"unlock"` audit events, and returns the exact lock mode string.
- **`LockActivity`**: Used as LockTask host in `device_owner` mode and fallback UI in `activity_only` mode (`singleTask`, `excludeFromRecents="true"`, `showWhenLocked="true"`, `turnScreenOn="true"`). Blocks `onBackPressed()`.
- **`CommandHandler`**: Prevents replay via `Store.wasExecuted(id)` (last 500 IDs), executes `lock` / `unlock` / `restart`, posts status and message to `/commands/{id}/result`, and marks IDs executed. *(Restart failure handling on non-Device-Owner devices: TBD pending Task A.)*
- **`UsageCollector`**: Checks `OPSTR_GET_USAGE_STATS` via `AppOpsManager`. Scans `UsageEvents` from `Store.usageCursor` (default lookback 5 minutes) and also flushes open foreground app slices (`>= 2s`) so the dashboard `Current Activity` updates on the next heartbeat without requiring app exit. Deterministic `client_event_id = UUID.nameUUIDFromBytes("$pkg|$start")` prevents duplicates.
- **`ActivityQueue`**: Appends event JSON lines to `filesDir/activity_queue.jsonl`, posts batches of up to 200 events to `/activities`, drops on HTTP `2xx` or permanent `4xx` (excluding `401`/`429`), and retains events on network/server failure.
- **`Keepalive`**: Schedules a 60-second `AlarmManager` alarm (`setExactAndAllowWhileIdle` if permitted, else `setAndAllowWhileIdle`) refreshed on each heartbeat cycle (plus 1.5s on `onTaskRemoved()` and 3s on `onDestroy()`) alongside a 15-minute `WorkManager` `PeriodicWorkRequest` (`KeepaliveWorker`).
- **`BootReceiver` / `AdminReceiver`**: `BootReceiver` triggers on `BOOT_COMPLETED`, `QUICKBOOT_POWERON`, and `MY_PACKAGE_REPLACED` to re-enforce any persisted lock state and start `AgentService`. `AdminReceiver` handles Device Admin lifecycle and `onProfileProvisioningComplete` extras.
- **`Store`, `Api`, `Enroller`, `SysInfo`**: `Store` secures credentials and state in `EncryptedSharedPreferences`; `Api` manages HTTPS/HTTP JSON calls and clears credentials on `401`; `Enroller` binds `android-<ANDROID_ID>` as `hardware_uuid`; `SysInfo` gathers hardware metrics and formats capacities as `"X.Y GB"` strings matching Windows telemetry.

## 5. Android Manifest (`AndroidManifest.xml`)
### Permissions
| Permission | Purpose |
| :--- | :--- |
| `INTERNET` | Communicating with Laravel `/api/v1/devices/*` endpoints. |
| `ACCESS_NETWORK_STATE` | Allowing network libraries/checks to inspect connectivity. |
| `FOREGROUND_SERVICE` | Running `AgentService` persistently in the background. |
| `FOREGROUND_SERVICE_SPECIAL_USE` | Required on Android 14 (`targetSdk = 34`) for long-running enterprise management FGS. |
| `RECEIVE_BOOT_COMPLETED` | Launching `BootReceiver` after device reboot. |
| `POST_NOTIFICATIONS` | Displaying the persistent foreground management notification on Android 13+. |
| `SYSTEM_ALERT_WINDOW` | Rendering `OverlayLockManager` (`TYPE_APPLICATION_OVERLAY`) over all apps when locked. |
| `REQUEST_IGNORE_BATTERY_OPTIMIZATIONS` | Prompting the user to exempt the agent from battery throttling. |
| `SCHEDULE_EXACT_ALARM` | Scheduling 60s/recovery `Keepalive` alarms while idle/Doze. |
| `WAKE_LOCK` | Allowing `WorkManager` / `AlarmManager` wake transitions during keepalive ticks. |
| `QUERY_ALL_PACKAGES` | Collecting installed non-system launchable app inventory (`AppInventory`). |
| `PACKAGE_USAGE_STATS` | Querying `UsageStatsManager.queryEvents()` for `app_focus` telemetry (`tools:ignore="ProtectedPermissions"`). |

### Services & Receivers
- **`AgentService`**: `exported="false"`, `foregroundServiceType="specialUse"`, with `<property android:name="android.app.PROPERTY_SPECIAL_USE_FGS_SUBTYPE" android:value="Enterprise device management agent (heartbeat, commands, usage reporting)" />`.
- **`AdminReceiver`**: `exported="true"`, `permission="android.permission.BIND_DEVICE_ADMIN"`, metadata `@xml/device_admin` (`<force-lock />`, `<wipe-data />`), actions `DEVICE_ADMIN_ENABLED`, `PROFILE_PROVISIONING_COMPLETE`.
- **`BootReceiver`**: `exported="true"`, actions `BOOT_COMPLETED`, `QUICKBOOT_POWERON`, `MY_PACKAGE_REPLACED`.
- **`KeepaliveReceiver`**: `exported="false"`, target of `Keepalive` `AlarmManager` intents.

## 6. Backend API Contract Used by the Android Agent
All authenticated requests use header `Authorization: Bearer <device_token>` (masked token issued at enrollment) and `Accept: application/json`. Endpoints live under `/api/v1/devices`:

| Endpoint | Method | Auth | Request Fields | Response Fields |
| :--- | :--- | :--- | :--- | :--- |
| `/enroll` | `POST` | None (one-time `ENROLL-*` token) | `enrollment_token`, `hardware_uuid`, `platform` (`"android"`), `os_name`, `os_version`, `device_name`, `serial_number` (optional) | `message`, `device_uid`, `name`, `platform`, `status`, `device_token`, `enrolled_at` |
| `/status` | `GET` | Bearer token | *(none)* | `device_uid`, `name`, `platform`, `status`, `last_seen_at` |
| `/heartbeat` | `POST` | Bearer token | `model`, `battery_level`, `battery_status`, `ram_total`, `ram_used`, `storage_total`, `storage_used`, `os_name`, `os_version`, `locked_state`, `current_username` | `status`, `device_uid`, `timestamp`, `server_time`, `heartbeat_interval` (`30` for Android), `admin_locked`, `lock_message`, `screen_session` (`null` / Phase B), `pending_commands` (`[{id, type, payload?}]`) |
| `/activities` | `POST` | Bearer token | `activities`: array (1–200 items) of `{client_event_id, type, windows_username, app_name?, process_name?, window_title?, started_at, ended_at?, duration_seconds?}` | `accepted`, `duplicates` |
| `/applications` | `POST` | Bearer token | `applications`: array of `{name, version, publisher, installed_at, size}` | `message`, `device_uid`, `total_installed` |
| `/commands/{command}/result` | `POST` | Bearer token | `status` (`"success"` \| `"failed"`), `message` (mode/notes) | `message`, `command_id`, `status` |

*Screen session endpoints (`/screen-sessions/{session}/respond`, `/frame`, `/end`) are unused by the Android agent and reserved for **Phase B: planned**.*

### Platform Timings (`config/monitoring.php`)
| Setting | Windows | Android | Purpose |
| :--- | :--- | :--- | :--- |
| `heartbeat_interval` | `10` s | `30` s | Heartbeat polling cadence (`AgentService` enforces `>= 30s`). |
| `offline_after_seconds` | `60` s | `120` s | Threshold before `Device::isOnline()` / `monitoring:detect-offline-devices` marks device offline. |
| `command_timeout_seconds` | `120` s | `300` s | Age after which `monitoring:timeout-commands` marks `pending`/`sent` commands `failed` (`timeout`). |

## 7. Database Changes & Configuration Keys
- **Migration (`2026_12_06_000001_add_android_support_columns.php`)**:
  - `devices.fcm_token`: `VARCHAR(255) NULL` after `api_token_hash` (reserved for Phase A4 push notifications).
  - `device_commands.payload`: `JSON NULL` after `type` (reserved for Phase A6 structured commands; omitted from heartbeat `pending_commands` JSON when `null`).
- **Environment / Config Keys (`config/monitoring.php`, `.env.example`)**:
  - `ANDROID_AGENT_APK_URL` -> `monitoring.android.apk_url` (APK download URL for Device Owner QR provisioning).
  - `ANDROID_AGENT_SIGNATURE_CHECKSUM` -> `monitoring.android.signature_checksum` (URL-safe base64 SHA-256 of APK signing certificate).
  - `ANDROID_SHOW_PROVISIONING_QR` -> `monitoring.android.show_provisioning_qr` (defaults to `false`; hides QR UI while preserving token banner and `AndroidProvisioningService`).
  - `MONITORING_ANDROID_HEARTBEAT_INTERVAL` (`30`), `MONITORING_ANDROID_OFFLINE_AFTER_SECONDS` (`120`), `MONITORING_ANDROID_COMMAND_TIMEOUT_SECONDS` (`300`).

## 8. Security & Privacy
- **Credential Storage**: Enrollment and server configuration (`server_url`, `device_token`, `device_uid`, `admin_locked`, executed command IDs) are stored in Android Keystore-backed `EncryptedSharedPreferences` (`AES256_SIV` keys, `AES256_GCM` values). `allowBackup="false"` disables cloud/ADB app backups.
- **Transport Security**: Debug builds permit local HTTP (`cleartext=true`); release builds disable cleartext (`cleartext=false`, HTTPS mandatory). Tokens are never written to `Logcat` logs.
- **Token Revocation**: Any `HTTP 401` on authenticated endpoints immediately invokes `Store.clearEnrollment()`, halting telemetry and stopping `AgentService`.
- **Data Collection**:
  - **Collected**: Hardware/OS summary, battery, RAM, storage, installed package names/labels/versions/sizes, foreground app package/label duration (`app_focus`), screen idle periods (`idle_start`/`idle_end`), boot/shutdown (`login`/`logout`), and admin lock events.
  - **Never Collected**: `window_title` (never collected on Android), passwords, keystrokes, SMS/chat messages, browser history, camera, microphone, or screen frames (Phase B: planned).

## 9. Lock Modes (`LockController.kt`)
Command execution reports the active mode inside the `/commands/{id}/result` `message` field:

| Mode | Condition | Mechanism |
| :--- | :--- | :--- |
| `device_owner` | `isDeviceOwnerApp == true` | Attaches overlay (if allowed), enables LockTask packages + `LockActivity.startLockTask()`, disables status bar/keyguard (API 28+), and calls `dpm.lockNow()`. |
| `overlay+lockNow` | Not Device Owner, `SYSTEM_ALERT_WINDOW` granted, Device Admin active *(current Honor demo mode)* | Displays full-screen `OverlayLockManager` view over all apps/system bars + calls `dpm.lockNow()`; re-enforces overlay and calls `lockNow()` ~1s after screen wake via dynamic `lockScreenReceiver`. |
| `overlay_only` | `SYSTEM_ALERT_WINDOW` granted, Device Admin inactive | Displays full-screen `OverlayLockManager` view without `dpm.lockNow()`. |
| `activity_only` | `SYSTEM_ALERT_WINDOW` not granted | Falls back to `LockActivity` (plus `dpm.lockNow()` if Device Admin active) and reports missing overlay permission. |

## 10. Known Limitations
- **Power Button / Hardware Keyguard**: Android apps without Device Owner cannot disable the physical power button or reboot silently. When `lockNow()` turns off the screen, pressing power wakes to the lock screen/overlay and `lockScreenReceiver` re-locks after ~1 second.
- **Force Stop (`Settings -> Force Stop`) & OEM Task Killers**: On consumer Android (especially Honor MagicOS), if a user or OEM power manager triggers `force-stop`, Android cancels `AlarmManager` and `WorkManager` until manual launch unless Honor **Battery > App launch > Manage manually** is enabled. Swiping from Recents triggers `onTaskRemoved()` -> `1.5s` alarm recovery when allowed by OEM settings.
- **Silent Restart**: Requires Device Owner (`DevicePolicyManager.reboot()`). Without Device Owner, behavior is **TBD (pending Task A)**.
- **Screen View (`MediaProjection`)**: **Phase B: planned** — disabled in UI and rejected by backend for Android devices.
