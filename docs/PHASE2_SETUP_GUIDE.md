# Phase 2 Setup Guide: HTTPS, RustDesk, Windows Hardening & Android Device Owner

## 1. RustDesk Server on EC2 (`deicemonitoring.duckdns.org`)

See [RUSTDESK_EC2_SETUP.md](RUSTDESK_EC2_SETUP.md) for full `hbbs` / `hbbr` systemd unit files.
Summary:
- **Inbound Security Group Ports:** `21115/tcp`, `21116/tcp`, `21116/udp`, `21117/tcp`, `21118/tcp`, `21119/tcp`.
- **Public Key Distribution:** Copy `/opt/rustdesk/id_ed25519.pub` from the EC2 instance into admin RustDesk clients and endpoint RustDesk configurations (ID/Relay server: `deicemonitoring.duckdns.org`).

---

## 2. Windows Tamper Protection & Enterprise Browser Policy

Run [harden-windows-agent.ps1](../agent-node/installer/harden-windows-agent.ps1) **once as Administrator** during laptop provisioning:

```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File .\agent-node\installer\harden-windows-agent.ps1 `
  -InstallDir "C:\Program Files\DeviceAgent" `
  -ServerUrl "https://deicemonitoring.duckdns.org" `
  -DeviceUid "DEV-XXXXXXXX" `
  -BrowserKey "browser_..." `
  -ChromeExtensionId "<YOUR_EXTENSION_ID>" `
  -ExtensionUpdateUrl "https://deicemonitoring.duckdns.org/downloads/extension-update.xml"
```

What it configures:
1. Folder & `config.json` ACLs (read-only for standard `Users`, full control for `SYSTEM` and `Administrators`).
2. `DeviceMonitoringAgent` Windows service under `LocalSystem` with auto-restart recovery and restricted service ACL (`sc.exe sdset`) preventing standard users from stopping/pausing/deleting it.
3. `DeviceMonitoringAgentWatchdog` `SYSTEM` scheduled task (every 5 minutes) to re-register/start the service if missing.
4. Chrome & Edge `ExtensionInstallForcelist`, `DeveloperToolsAvailability = 2`, and `3rdparty\extensions\<ID>\policy` managed storage (`server_url`, `device_uid`, `browser_key`).

---

## 3. Android Device Owner Provisioning (Admin Setup)

For full tamper protection (`tamper_protection: full`):
1. Factory-reset the Android device (or ensure no Google/work accounts exist).
2. Enable USB Debugging temporarily for ADB provisioning (or use QR provisioning):
   ```bash
   adb install -r android-agent-release.apk
   adb shell dpm set-device-owner com.company.deviceagent/.AdminReceiver
   ```
3. Install RustDesk (`com.carriez.flutter_hbb`) and configure ID/Relay Server = `deicemonitoring.duckdns.org`.
4. **One-Time Accessibility Setup (Admin):** Open **Settings > Accessibility > RustDesk** and enable it once. (Android OS blocks silent programmatic enablement of AccessibilityService.)
5. Enroll the device in the Device Agent app; `DeviceOwnerSetup.apply()` automatically blocks uninstall of both the agent and RustDesk and applies `DISALLOW_APPS_CONTROL`, `DISALLOW_UNINSTALL_APPS`, `DISALLOW_FACTORY_RESET`, `DISALLOW_SAFE_BOOT`, and `DISALLOW_DEBUGGING_FEATURES` (release builds).

---

## 4. Employee One-Time Consent Text Template

> **Company Device Monitoring & Remote Support Notice**
>
> This device is owned and managed by your organization. By tapping **Accept & Enroll**, you acknowledge and consent to:
> 1. **Device Monitoring:** Collection of device health, session lock/unlock events, active application focus duration, and work-profile browser activity.
> 2. **Screen Viewing:** Authorized IT administrators may request view-only screen access. No keystrokes, passwords, camera, or microphone audio are captured.
> 3. **Remote Control (RustDesk):** Authorized IT administrators may initiate remote support sessions. A visible indicator banner or persistent notification will always remain on screen while a remote session is active.
>
> Administrators can revoke this one-time consent at any time, which restores per-session Allow/Deny approval prompts.


## Production Hardening & Infrastructure Status
- Set `APP_DEBUG=false`, `FORCE_HTTPS=true`, and `HSTS_MAX_AGE=31536000` in `.env` (see `.env.example`).
- WebSockets are **not** in use (`BROADCAST_CONNECTION=log`; live updates use 5-second HTTP polling on `/admin/devices/{device}/live` and device heartbeat polling).
- Redis queue is **not** in use (`QUEUE_CONNECTION=database` in `.env.example` and `config/queue.php`).
