# Device Monitoring Windows Endpoint Agent (Node.js)

Lightweight Windows endpoint agent for the Device Monitoring System demo.
Runs in the logged-in user's interactive session to record telemetry, track active window focus duration, monitor session logon/logoff/lock states, handle consent-based screen viewing, and execute administrative Lock, Unlock, and Restart commands.

---

## 🔒 Privacy & Transparency Guarantee

This agent enforces corporate compliance with strict non-invasive boundaries:
- **NO keylogging** or password collection
- **NO screenshots without your explicit approval**, NO screen recording or saved screen images
- **NO microphone or camera** access
- **NO clipboard** reading or private communication intercept
- **Remote Lock, Unlock and Restart commands** triggered by IT administrators
- **Authorized Screen Viewing (`view-only`, screenshot-based)**:
  - No screenshot is ever captured unless the employee explicitly clicks **Allow** on the topmost consent dialog (`screen_consent.ps1`, defaults to **Deny** on timeout or close).
  - An always-on-top indicator bar with a live red dot (`screen_indicator.ps1`) stays visible whenever viewing is active. Right-click the bar and select **Stop sharing** to end the session.
  - **Retention = None:** Only a single latest JPEG frame per active session (`max 1280px width`, `quality 60`, overwritten in place on the server) exists in temporary server memory/storage while active, temp capture files are deleted immediately after upload, and the latest frame file is deleted as soon as the session ends or expires.
  - All screen view requests, approvals, denials, and stops are audit-logged with the admin's name.
- Notifies the user with a desktop notification and banner upon start

---

## 🛠️ Prerequisites

- Windows 10 / Windows 11 (64-bit)
- Node.js 18+ LTS (Tested on Node.js v24.13.1)
- PowerShell 5.1+ (Built into Windows)

---

## 🚀 Setup & Installation

### Option A: Windows Installer (`DeviceAgent-Setup-<version>.exe`) — Recommended for Employee Laptops
1. **Build the installer** on a dev machine with Node.js 18+ LTS and Inno Setup 6 (`ISCC.exe`):
   ```powershell
   powershell -NoProfile -ExecutionPolicy Bypass -File .\agent-node\installer\build-installer.ps1 -ServerUrl "https://deicemonitoring.duckdns.org"
   ```
   Output: `dist\DeviceAgent-Setup-<version>.exe` (bundles portable `node.exe`, production `node_modules`, build-time `build_config.json` defaulting to `https://deicemonitoring.duckdns.org`, and hidden launcher `run-agent.vbs`).
2. **Install (Interactive):** Double-click `DeviceAgent-Setup-<version>.exe`, review and accept the Transparency Notice (`I understand`), and finish. Installs per-user to `%LOCALAPPDATA%\DeviceAgent` (no admin rights required), registers per-user autostart, starts the agent hidden, and opens `http://127.0.0.1:7878/setup` if not yet enrolled. The Server URL is pre-configured (read-only), so employees only enter their `ENROLL-XXXX-XXXX-XXXX` token.
3. **Install (Silent):**
   ```cmd
   DeviceAgent-Setup-1.0.0.exe /VERYSILENT /SUPPRESSMSGBOXES
   ```
   Installs, creates/refreshes the scheduled task, and starts the agent without prompts or browser popups.
4. **Upgrade:** Run a newer `DeviceAgent-Setup-<version>.exe` over an existing installation. Existing `config.json` and runtime state files are preserved.
5. **Uninstall:** Remove **Device Monitoring Agent** via Windows **Installed apps / Add or Remove Programs** (or run `%LOCALAPPDATA%\DeviceAgent\unins000.exe`). You will be asked whether to delete `config.json` and state files (default: Yes).

### Option B: Developer / Portable Source Folder (`agent-node`)
1. Open PowerShell / Command Prompt and navigate to `agent-node`:
   ```cmd
   cd D:\workspace\device-monitoring\agent-node
   ```
2. Install dependencies:
   ```cmd
   npm install
   ```
   *(To build the portable ZIP without bundled `node.exe`, `.\agent-node\make-package.ps1` continues to work.)*

---

## 💻 Running the Agent

### A. Live Windows Monitoring Mode
```cmd
npm start
# OR double-click start-agent.bat
```
- **Local Browser Setup Page (Option 1)**:
  - If `config.json` has no `api_token`, the agent starts a local HTTP server at `http://127.0.0.1:7878/setup` and opens your default browser automatically.
  - The setup page displays the complete Transparency Notice, pre-fills the Server URL, and validates the `ENROLL-XXXX-XXXX-XXXX` token format.
  - The employee must check *"I understand this device is monitored by company IT"* before the Enroll button activates.
  - Once submitted and verified against the backend API, `config.json` is saved, the setup server shuts down, and background telemetry begins.
  - **Console Fallback**: If the browser cannot be opened, the terminal displays the setup link and offers a direct terminal prompt fallback.

### B. Mock Mode (Testing Server without Windows APIs)
```cmd
npm run mock
# Equivalent to: node agent.js --mock
```
Simulates hardware metrics, mock application switches, and mock installed application sync without reading Windows registry or running Win32 APIs.

---

## 🧪 Testing Each Step Manually

### Step 1: Enrollment & Telemetry
1. In the Laravel Admin (`http://127.0.0.1:8000/admin`), go to **Devices > Provision New Device**.
2. Select an active employee, name the device (e.g. "CEO Laptop"), select **Windows**, and click Provision.
3. Copy the one-time token `ENROLL-XXXX-XXXX-XXXX`.
4. Run `npm start` in `agent-node` and paste the URL and token.
5. In the Admin dashboard, verify the device is now **Enrolled**, marked **Online**, and shows battery/RAM/storage metrics.

### Step 2: Remote Admin Lock Overlay, Unlock & Restart
1. In Admin Portal, open the enrolled online device detail page: `http://127.0.0.1:8000/admin/devices/{id}`.
2. Click **"Lock"** and confirm. Within ~10s heartbeat, `lock_overlay.ps1` launches a fullscreen borderless WinForms overlay across all monitors displaying `"Device Locked"`, the admin message, and live clock (`admin_locked` is persisted in `lock_state.json`).
3. Click **"Unlock"** in Admin Portal to dismiss the overlay cleanly and record an `unlock` activity.
4. Click **"Restart"** and confirm (`Device will restart in 30 seconds. Unsaved work may be lost.`). The agent reports command success **before** invoking `shutdown.exe /r /t 30`.

### Step 3: Active Window Tracking
1. Switch between different applications (e.g., Chrome, VS Code, File Explorer).
2. Every 15 seconds, closed activities are batched and uploaded to `/api/v1/devices/activities`.
3. In the Admin Portal, open **Reports > Application Usage** to see live accumulated time per application.

### Step 4: Session Events & Idle
1. When Windows locks (or after 60 seconds of zero keyboard/mouse input), `session_helper.ps1` emits lock/idle events.
2. Review **Reports > Login / Logout** in Admin Portal to verify session transition events.

### Step 5: Installed Applications
1. At startup (and every 30 mins), the agent queries 64-bit and 32-bit uninstall registry entries.
2. In Admin Portal, open the device's detail page and scroll to **Installed Applications Inventory** to view the full inventory.

---

## 🛡️ Developer Safety & Support Recovery Options

- **Stop Agent & Overlay Script (`stop-agent.bat`):**
  Run `stop-agent.bat` in the install folder (`%LOCALAPPDATA%\DeviceAgent` or `agent-node\`) to terminate the Node agent and any running overlay/screen PowerShell scripts.
- **Disable Auto-Start Task Scheduler Task:**
  To prevent Windows from auto-restarting the agent at logon:
  ```cmd
  schtasks /End /TN "DeviceMonitoringAgent"
  schtasks /Change /TN "DeviceMonitoringAgent" /DISABLE
  ```
- **Keep Overlay on Exit (Optional):**
  On `SIGINT`/`SIGTERM`, the agent stops the overlay automatically for developer safety unless `KEEP_OVERLAY_ON_EXIT=true` is set in the environment.
- **Emergency Unlock File (Support-Only Recovery):**
  `config.json` supports `"emergency_unlock_file": "emergency_unlock.txt"` (customizable filename inside the agent folder).
  If an endpoint is locked offline or needs local IT recovery, creating a file with that configured filename inside `%LOCALAPPDATA%\DeviceAgent` (or `agent-node/`) forces the agent watchdog (`3s` interval) and startup routine to dismiss the lock overlay immediately until the recovery file is removed.

---

## 🧪 Unit Tests

Run all Node agent tests:
```cmd
npm test
```
This runs `test_setup_server.js`, `test_activity_resilience.js`, `test_lock_manager.js`, `test_screen_manager.js`, and `test_single_instance.js`.

---

## ⚠️ Known Limitations & Notes

1. **User Interactive Session Required**:
   - The agent **must** run in the interactive user desktop session (not as a Windows background Service / SCM), because Windows session isolation (Session 0) restricts active window discovery and `user32.dll!LockWorkStation` execution.
2. **Unsigned Installer / SmartScreen Notice**:
   - `DeviceAgent-Setup-<version>.exe` is unsigned; Windows SmartScreen or Endpoint AV may display an "Unknown publisher" warning on clean laptops until signed with an organization certificate.
3. **Offline Resilience**:
   - If the network drops or the Laravel server restarts, events are safely buffered in `offline_queue.json` and retried automatically.
4. **Logs & Rotation**:
   - Runtime and uninstall logs are written to `agent.log` in the install directory (`%LOCALAPPDATA%\DeviceAgent\agent.log` for installer builds) and automatically rotated to `agent.log.1` when exceeding 5 MB.
