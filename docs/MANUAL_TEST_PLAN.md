# Manual Device Test Plan

## 1. Windows Agent (Standard User vs Administrator)
1. **Installer UAC & Directory ACLs**
   - Log in as a **Standard User** and double-click `DeviceAgent-Setup-1.0.5.exe`.
   - **Expected:** Windows UAC prompts for Administrator credentials; standard user cannot install or run `unins000.exe`.
   - Log in as **Administrator** and complete the install.
   - **Expected:** Files install to `C:\Program Files\DeviceAgent` (including `node.exe`, `DeviceAgentService.exe`, `MONITORING_POLICY.txt`); `C:\ProgramData\DeviceAgent` is readable/writable only by `SYSTEM` and `Administrators` (standard user gets `Access Denied`).
2. **Enrollment & Setup Server Shutdown**
   - Open `http://127.0.0.1:7878/setup` as Admin, enter a one-time enrollment token (`ENROLL-...`), and submit.
   - **Expected:** `config.json` in `C:\ProgramData\DeviceAgent` contains no `api_token`; `api_token` and `device_secret` are stored in `device_secret.dpapi` encrypted with `SYSTEM` DPAPI `CurrentUser` scope; port `7878` stops listening immediately.
3. **Standard User Isolation & Service Protection**
   - Log in as a **Standard User**.
   - **Expected:** System tray shows `"Monitored by Company IT"` icon with `"View Monitoring Policy"` opening `MONITORING_POLICY.txt`. Running `sc stop DeviceMonitoringAgent` fails with `Access is denied`.
4. **Active Window, Idle, Screen View, Lock & Session Disconnect**
   - Switch between apps and leave idle > 60s → verify events appear in **Device-Wise Activity** and **Screen Time** reports.
   - Issue **Request Screen View** → verify consent dialog appears, indicator shows while streaming, and Stop ends the session.
   - Issue **Lock** → verify `lock_overlay.ps1` locks the screen. Kill `session_helper_agent.js` in Task Manager → verify `WTSDisconnectSession` disconnects the locked session until the service respawns the helper.
   - Reboot while locked → verify lock overlay re-engages immediately upon user logon.
   - Enter an admin-generated 8-digit HMAC offline unlock code (with network disconnected) → verify 5 wrong codes trigger a 60s lockout and a valid code unlocks.
5. **Policy Profiles & Website Blocking**
   - Create a Windows policy blocking `example.com` with Incognito disabled and assign it to the device.
   - **Expected:** Chrome and Edge block `example.com` with `"ERR_BLOCKED_BY_ADMINISTRATOR"`, and Incognito/InPrivate is unavailable.
6. **Upgrade from Per-User Install & Admin Uninstall**
   - On a machine with legacy `%LocalAppData%\DeviceAgent` in two user profiles, run the new installer as Admin.
   - **Expected:** Legacy tasks, `Run` keys, and folders are removed; old tokens/secrets are not reused; fresh enrollment token is required.
   - Run `unins000.exe` as Admin → **Expected:** `DeviceMonitoringAgentWatchdog` and `DeviceMonitoringAgent` service are stopped and deleted.

## 2. Android Agent (Device Owner)
1. **Provisioning, Usage Access & First-Run Notice**
   - Provision as Device Owner (see `docs/android-agent/INSTRUMENTED_TEST_CHECKLIST.md`).
   - **Expected:** First-run notice lists screen-on time and opt-in location; enrollment records `DeviceConsent` on the server. If `PACKAGE_USAGE_STATS` is revoked, `MainActivity` shows the guided Usage Access prompt and dashboard raises `usage_access_missing` alert.
2. **Screen-On Time, Telemetry, Location & Policies**
   - Cycle screen on/unlock/off → verify `"Screen On"` duration appears in **Screen Time** report labeled `"Screen-on time (Android has no true idle time)"`.
   - Verify battery, RAM, and storage match device values.
   - Enable `location_tracking_enabled` in an assigned Android policy → verify coordinates appear on the device page.
   - Assign a Chrome `URLBlocklist` policy → verify blocked URLs show admin block page and other browsers are hidden.
3. **Managed App Deployment, Restart & Wipe**
   - Deploy a signed HTTPS APK via **Managed Apps** → verify silent `PackageInstaller` install and uninstall. Attempting to target `com.company.deviceagent` is rejected.
   - Issue **Restart** → verify `dpm.reboot` reboots the device.
   - On a disposable test device, issue **Wipe** (typing device name + admin password) → verify `Success` is reported before `wipeDevice(0)` / `wipeData(0)` executes.
