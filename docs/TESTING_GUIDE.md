# Device Monitoring — Complete Testing Guide

End-to-end automated and manual testing guide for the **Device Monitoring** platform (**Laravel 12 Backend**, **Windows Node.js Agent**, and **Android Kotlin Agent**).

---

## 1. Local Environment Startup

Start the backend web server and background scheduler before running live agent tests:

```powershell
# Terminal 1: Laravel development server
php artisan migrate
php artisan serve --host=0.0.0.0 --port=8000

# Terminal 2: Scheduler (required for offline detection, command timeouts, and 30s screen session expiration)
php artisan schedule:work

# Terminal 3 (if frontend assets are not pre-built)
npm run build
```

> Without `php artisan schedule:work`, `monitoring:detect-offline-devices`, `monitoring:timeout-commands`, and `monitoring:maintain-screen-sessions` will not run automatically in local development.

---

## 2. Automated Test Suites

### A. Laravel Backend (`php artisan test`)
Run the full PHPUnit suite (`Unit` + `Feature`):
```powershell
php artisan config:clear
php artisan test
```

Run timezone-independence check (verifying lock badge timestamps match `APP_TIMEZONE`):
```powershell
$env:APP_TIMEZONE="UTC"; php artisan test --filter=AdminLockUnlockRestartTest
$env:APP_TIMEZONE="Asia/Kolkata"; php artisan test --filter=AdminLockUnlockRestartTest
```

Run targeted test files:
```powershell
php artisan test tests/Feature/AndroidSupportTest.php
php artisan test tests/Feature/ScreenViewingTest.php
php artisan test tests/Feature/DeviceEnrollmentTest.php
php artisan test tests/Feature/AdminLockUnlockRestartTest.php
php artisan test tests/Unit/CsvExportServiceTest.php
```

**Test Coverage Breakdown:**
- `AdminAuthTest` — Super-admin login, redirect guards, logout, throttling, `make:super-admin`.
- `EmployeeManagementTest` — Employee CRUD, duplicate checks, status toggle, search/filter, delete blocked when a device is assigned (`employee.delete` audit log).
- `DeviceEnrollmentTest` / `DeviceManagementTest` — Token provisioning (`ENROLL-*`), enrollment handshake, hardware UUID conflict/revocation recovery, reassignment, connectivity thresholds.
- `Phase1FeaturesTest` / `Phase3FeaturesTest` — Activity ingestion & deduplication (`client_event_id`), app usage filtering & `.exe` normalization, login/logout duration calculation, `/live` endpoint.
- `AdminLockUnlockRestartTest` — Remote lock/unlock/restart authorization, audit logs, timezone formatting, dashboard locked counts.
- `ScreenViewingTest` — Consent request, allow/deny/stop, frame overwrite & cleanup, lock-auto-stops-session, timeout expiration, CSV export.
- `AndroidSupportTest` — `30s` heartbeat / `120s` offline / `300s` command timeout, conditional `payload`, `ANDROID_SHOW_PROVISIONING_QR` flag, Android Screen View disabled UI + `422` rejection, unlock `Locked` badge clearance.
- `CsvExportServiceTest` — Formula injection neutralization (`=`, `+`, `-`, `@`, `\t`, `\r` prefixed with `'`).

### B. Windows Agent (`agent-node/`)
```powershell
cd agent-node
npm test
```
Runs:
- `test_setup_server.js`
- `test_activity_resilience.js`
- `test_lock_manager.js`
- `test_screen_manager.js`
- `test_single_instance.js`

### C. Android Agent (`android-agent/`)
Verify Kotlin compilation, unit tests (`BuildConfig.SERVER_URL`, URL normalization, HMAC, lockout, grace), and APK packaging:
```powershell
cd android-agent
# Debug defaults to http://10.0.2.2:8000 (emulator); release defaults to http://52.66.178.114
.\gradlew.bat :app:testDebugUnitTest :app:assembleDebug
# Override build-time debug URL for adb reverse (127.0.0.1) or Wi-Fi LAN:
# .\gradlew.bat :app:assembleDebug -PSERVER_URL_DEBUG=http://127.0.0.1:8000
```
Output APK: `android-agent/app/build/outputs/apk/debug/app-debug.apk`.

---

## 3. Manual End-to-End Tests — Admin Dashboard

1. **Login & Dashboard**: Open `http://127.0.0.1:8000/admin/login` and sign in as Super Admin. Verify KPI cards (`Total Devices`, `Online`, `Offline`, `Locked Devices`, `Total Employees`).
2. **Employee Delete Guard**:
   - Assign a device to Employee A -> attempt to delete Employee A -> confirm deletion is blocked (`"Reassign or revoke devices first"`).
   - Delete an unassigned employee -> confirm deletion succeeds and `employee.delete` appears in **Audit Logs**.
3. **Reports & CSV Formula Safety**:
   - Export CSV from **Login / Logout**, **Application Usage**, **Online / Offline**, **Command History**, **Screen Sessions**, and **Audit Logs**.
   - Confirm values starting with `=`, `+`, `-`, `@` are prefixed with `'` when exported.

---

## 4. Manual End-to-End Tests — Windows Agent (`agent-node/`)

### Setup & Enrollment
1. In Admin Portal: **Devices > Enroll Device** -> select employee, platform **Windows**, submit, and copy `ENROLL-XXXX-XXXX-XXXX`.
2. Start the agent in `agent-node\`:
   ```powershell
   # Production fallback is http://52.66.178.114 (or baked build_config.json).
   # Set SERVER_URL override for local dev testing:
   $env:SERVER_URL="http://127.0.0.1:8000"; npm start
   ```
   *(Or use `npm run mock` to simulate telemetry without Win32 APIs.)*
3. In the auto-opened browser setup UI (`http://127.0.0.1:7878/setup`), confirm the read-only **Monitoring Server URL**, enter only your `ENROLL-XXXX-XXXX-XXXX` token, accept the transparency notice, and enroll.
4. **Verify**: Device becomes **Enrolled** and **Online** within `10s`; hardware metrics (battery, RAM, storage, OS) populate.

### Activity & Applications
1. Switch between Chrome, Explorer, and an editor for 15–30 seconds.
2. **Verify**: `admin/devices/{id}` updates **Current Activity** via `/live` polling; **Reports > Application Usage** lists accumulated focus time excluding Windows system processes (`LockApp.exe`, `LogonUI.exe`, etc.); **Installed Applications Inventory** populates.

### Lock / Unlock / Restart & Safety Recovery
1. Click **Lock** on `admin/devices/{id}` and confirm.
   - **Verify**: `lock_overlay.ps1` covers all monitors; badge shows `Locked by <Admin> on <App Timezone>`; `lock_state.json` persists lock across restart.
2. Click **Unlock** and confirm.
   - **Verify**: Overlay closes cleanly and `Unlock Device` records `Success`.
3. Click **Restart** -> verify confirmation (`"Device will restart in 30 seconds. Unsaved work may be lost."`). *(Cancel or test on a safe VM/test laptop only.)*
4. **Safety recovery**: Run `agent-node\stop-agent.bat` to stop the agent/overlays, or create `emergency_unlock.txt` in the agent directory to dismiss a stuck overlay offline.

### Consent-Based Screen Viewing (Windows Only)
1. Ensure device is Online and unlocked, then click **Request Screen View**.
   - **Verify**: Topmost `screen_consent.ps1` dialog pops to the foreground on Windows.
2. Test **Deny / Timeout (30s)**: Click **Deny** (or wait 30s) -> viewer shows `Denied` / `Expired`.
3. Test standing approval by selecting **Allow this admin's future requests without prompting**, then clicking **Allow**. Stop the session from the dashboard and request it again using the same admin account. The viewer should start without another approval popup. Right-clicking the Windows sharing bar and choosing **Stop sharing** clears standing approval.
4. Test **Allow & Live Frames**: Request again -> click **Allow** -> `screen_indicator.ps1` sharing bar stays visible; admin viewer updates frames every ~2s.
5. Test **Admin Stop** / **Employee Stop** / **Admin Lock Interrupt**: Trigger each and verify session closes and `storage/app/private/screen-frames/{id}.jpg` is deleted.

### Windows Packaging & Installer Check
- Portable ZIP: run `powershell.exe -NoProfile -ExecutionPolicy Bypass -File .\agent-node\make-package.ps1` (defaults to `http://52.66.178.114`; pass `-ServerUrl "http://127.0.0.1:8000"` for local dev) -> verify output in `dist/device-agent-<timestamp>.zip` bakes `build_config.json` and excludes `config.json`, `device_secret.dpapi`, `node_modules/`, runtime state JSONs, and logs.
- Installer (`Setup.exe`): run `.\agent-node\installer\build-installer.ps1` (defaults to `http://52.66.178.114`; requires Inno Setup 6) -> test silent or interactive install to `%LOCALAPPDATA%\DeviceAgent` with fixed `build_config.json` and autostart (`HKCU\...\Run` + optional `DeviceMonitoringAgent` task).
- **TLS validation:** Neither Windows nor Android disables certificate validation. If using HTTPS with a self-signed certificate without SAN IP / trusted CA, configure a domain + trusted CA cert, an IP-capable CA / internal root cert, or certificate/SPKI pinning. When targeting `http://52.66.178.114`, Android permits cleartext only for `52.66.178.114` via `network_security_config.xml`.

---

## 5. Manual End-to-End Tests — Android Agent (`android-agent/`)

*(Tested against Honor Tablet `HEY2_W09`, Android 14, Device Admin `force-lock` mode; detailed status tracked in [docs/android-agent/TEST_REPORT.md](android-agent/TEST_REPORT.md).)*

### Prep & ADB Install
```powershell
$adb = "$env:LOCALAPPDATA\Android\Sdk\platform-tools\adb.exe"
& $adb devices -l
& $adb install -r android-agent\app\build\outputs\apk\debug\app-debug.apk
& $adb shell appops set com.company.deviceagent SYSTEM_ALERT_WINDOW allow
& $adb shell appops set com.company.deviceagent GET_USAGE_STATS allow
& $adb shell appops set com.company.deviceagent RUN_IN_BACKGROUND allow
& $adb shell appops set com.company.deviceagent RUN_ANY_IN_BACKGROUND allow
& $adb shell dumpsys deviceidle whitelist +com.company.deviceagent
& $adb shell am set-standby-bucket com.company.deviceagent active
& $adb shell pm grant com.company.deviceagent android.permission.POST_NOTIFICATIONS
```
Open **Device Agent** on the tablet and ensure all 5 checklist items are `[OK]`. On Honor/MagicOS tablets, manually verify **Settings > Battery > App launch > Device Agent > Manage manually** with **Auto-launch**, **Secondary launch**, and **Run in background** all ON.

### Test Steps & Expected Results
1. **QR Toggle & Provisioning**:
   - Keep `ANDROID_SHOW_PROVISIONING_QR=false` -> provision an Android device -> confirm token banner shows `ENROLL-*` **without** QR SVG.
   - Enroll manually in the app (Server URL is pre-configured from `BuildConfig.SERVER_URL`; enter only `ENROLL-*` — or tap **Dev: override server URL** in debug builds when testing over LAN without rebuilding) -> confirm status switches to **Enrolled** and **Online**.
2. **Foreground Heartbeat & Logs**:
   ```powershell
   & $adb shell dumpsys activity services com.company.deviceagent | Select-String "isForeground"
   & $adb logcat -d -s DeviceAgent
   ```
   - Confirm `isForeground=true` and `HTTP POST /heartbeat -> 200` every 30s (offline threshold: `120s`).
3. **Current Activity**:
   - Minimize **Device Agent**, open Chrome on the tablet for ~15s, and check **Current Activity** on `admin/devices/{id}` + `UsageCollector:` / `HTTP POST /activities` lines in `logcat`.
4. **Lock & Bypass Resistance**:
   - Click **Lock** on the dashboard -> wait <= 30s -> verify `"Device locked by administrator"` overlay covers the screen and display sleeps (`mode: overlay+lockNow`).
   - Test **swipe-up**, **Home**, **Recents**, **status bar pull-down**, and **Power button** (overlay blocks navigation; waking screen re-locks after ~1s).
5. **Force-Close & Reboot Persistence**:
   - While unlocked/locked, test swiping the app from Recents and waiting 1 minute -> verify `KeepaliveReceiver` / `KeepaliveWorker` restarts heartbeats (and overlay if locked).
   - Reboot the tablet while locked -> verify `BootReceiver` restores the lock overlay automatically.
6. **Unlock & Badge Clearance**:
   - Click **Unlock** on the dashboard -> wait <= 30s -> verify overlay disappears, `Unlock Device` is `Success`, and the Connectivity orange `Locked` badge clears even if the tablet screen stays off.
7. **Screen View Guard (Phase B: planned)**:
   - On `admin/devices/{id}` for an Android device, confirm `"Request Screen View"` is disabled with tooltip `"Not supported on Android yet (Phase B)"`.
8. **Restart**:
   - *(Pending **Task A** fix verification for non-Device-Owner Android tablets; full Device Owner tablets invoke `DevicePolicyManager.reboot()`.)*

---

## 6. Post-Test Cleanup Checklist
- Unlock any test devices locked during verification so tablets/laptops remain usable.
- Stop `stop-agent.bat` / disable `DeviceMonitoringAgent` if running temporary tests on your own dev PC.
- Never commit `.env`, `agent-node/config.json`, `agent-node/agent.log`, runtime state files (`lock_state.json`, `offline_queue.json`, `executed_commands.json`), `android-agent/app/build/`, or `*.apk` / `*.keystore` files.
