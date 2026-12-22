# Windows Device Recovery Guide

Use this procedure if a Windows endpoint is locked out or needs emergency removal of `DeviceMonitoringAgent`, its watchdog, or Chrome/Edge enterprise policies.

## Option A: From an Administrator Account (Normal Boot)
1. Open an **elevated PowerShell** (`Run as Administrator`).
2. Run the standalone recovery script:
   ```powershell
   powershell.exe -NoProfile -ExecutionPolicy Bypass -File "C:\Program Files\DeviceAgent\recover-windows-device.ps1"
   ```
   (Or run a copy from USB / IT share if `Program Files\DeviceAgent` is unavailable.)
3. Pass `-KeepData` if you want to preserve `C:\ProgramData\DeviceAgent` logs for forensics.

## Option B: From Windows Safe Mode
If `session_helper_agent.js` / `lock_overlay.ps1` / `WTSDisconnectSession` prevents normal desktop access:
1. Hold **Shift** while clicking **Restart** (or interrupt boot 3 times to enter **WinRE**), then choose **Troubleshoot → Advanced options → Startup Settings → Restart** and press **4** (Safe Mode) or **6** (Safe Mode with Command Prompt).
2. Log in with a local **Administrator** account (`LocalSystem` services like `DeviceMonitoringAgent` do not auto-start in Minimal Safe Mode).
3. Run `recover-windows-device.ps1` as Administrator (or run manually):
   ```cmd
   schtasks /Delete /F /TN "DeviceMonitoringAgentWatchdog"
   sc stop DeviceMonitoringAgent
   sc delete DeviceMonitoringAgent
   reg delete "HKLM\SOFTWARE\Policies\Google\Chrome\URLBlocklist" /f
   reg delete "HKLM\SOFTWARE\Policies\Google\Chrome" /v IncognitoModeAvailability /f
   reg delete "HKLM\SOFTWARE\Policies\Microsoft\Edge\URLBlocklist" /f
   reg delete "HKLM\SOFTWARE\Policies\Microsoft\Edge" /v InPrivateModeAvailability /f
   ```
4. Reboot normally.

## Remote Wipe Behavior Note
- `ALLOW_WINDOWS_WIPE` is `false` by default; the Windows agent reports `"unsupported"` for `wipe` commands unless `ALLOW_WINDOWS_WIPE=true` is explicitly configured.
- When enabled on MDM-enrolled Windows Pro/Enterprise/Education, `MDM_RemoteWipe::doWipeMethod` triggers a **real OS-level device reset** (not just agent cleanup).
