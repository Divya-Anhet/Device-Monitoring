# Safety Risks

> **Status note:** Items verified only via unit/feature mocks without live OS/device execution are marked **untested**.

## 1. Accidental Lock & Recovery Risks
- **[Critical] No documented/scripted Windows Safe Mode recovery tool:** If `DeviceMonitoringAgent` (`LocalSystem` service + `DeviceMonitoringAgentWatchdog` task + `lock_overlay.ps1` + `WTSDisconnectSession`) locks a Windows device in a broken/unrecoverable state, IT has no standalone recovery script or `docs/WINDOWS_RECOVERY.md` for Safe Mode / admin cleanup.
- **[Critical] Debug Android builds lock out Factory Reset / Safe Boot with no UI to clear Device Owner:** `DeviceOwnerSetup.kt` applies `DISALLOW_FACTORY_RESET` and `DISALLOW_SAFE_BOOT` in debug builds and has no debug-only `clearDeviceOwnerApp()` action, creating a high risk of stranding test devices.
- **[High] `WTSDisconnectSession` on helper death/suspend while locked (`untested`):** Disconnecting a locked Windows user session prevents lock-overlay bypass by killing `session_helper_agent.js`, but if the helper repeatedly crashes on startup while locked, the user is locked out of their interactive session until an admin unlocks or removes the service.
- **[Medium] Offline grace lock:** Disabled by default (`MONITORING_OFFLINE_GRACE_LOCK_ENABLED=false`); when enabled, `LockManager` engages local lock after `offline_grace_seconds` without server connectivity.

## 2. Data Loss & Remote Wipe Risks
- **[High] Remote Wipe is destructive (`untested`):**
  - On Android (Device Owner), `dpm.wipeDevice(0)` / `dpm.wipeData(0)` performs a full factory reset.
  - On Windows, `ALLOW_WINDOWS_WIPE=false` by default (reports `unsupported`). When enabled on MDM-enrolled Pro/Enterprise/Education, `MDM_RemoteWipe::doWipeMethod` performs a **real OS-level device reset** (not just agent cleanup).
  - Mitigations in place: super-admin only, exact device name + password confirmation, configurable TTL (`WIPE_COMMAND_TTL_SECONDS=3600`), audit logging, and `Success` reported before execution.

## 3. Secrets, IPC, Re-Enrollment, Migration & Uninstall
- **[High] Inconsistent DPAPI filename (`device_secret.dpapi` vs `secrets.dpapi`):** Code, installer, service, and tests currently reference `device_secret.dpapi`, which risks orphaned secret files or failed cleanup during migration/re-enrollment if docs or scripts expect `secrets.dpapi`.
- **[Medium] Named Pipe IPC (`untested` on live SCM):** `DeviceAgentService.cs` sets `FILE_FLAG_FIRST_PIPE_INSTANCE` and `GetNamedPipeClientProcessId` allowlisting, plus `ipc_bridge.js` schema/size/rate limits. Live cross-session pipe communication is **untested**.
- **[Medium] Re-enrollment & Migration (`untested` on live multi-profile Windows):** `DeviceAgentService.exe --re-enroll` clears `ProgramData\DeviceAgent` and restarts the service under `SYSTEM`; `migrate-legacy-agent.ps1` purges legacy `%LocalAppData%\DeviceAgent` across `ProfileList` without reusing old `api_token` or `lock_state.json`.
- **[Low] Employee Consent & Covert Collection:** Screen view requires consent (or super-admin skip-consent on Windows with visible indicator); tray icon (`tray_icon.ps1`) + `MONITORING_POLICY.txt` + server `DeviceConsent` records are implemented; no keystroke/password/camera/mic capture exists.
