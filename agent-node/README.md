# Device Monitoring Windows Endpoint Agent (Node.js)

Lightweight Windows endpoint agent for the Device Monitoring System demo.
Runs in the logged-in user's interactive session to record telemetry, track active window focus duration, monitor session logon/logoff/lock states, and execute administrative Lock commands.

---

## 🔒 Privacy & Transparency Guarantee

This agent enforces corporate compliance with strict non-invasive boundaries:
- **NO keylogging** or password collection
- **NO screen capture**, recording, or video recording
- **NO microphone or camera** access
- **NO clipboard** reading or private communication intercept
- Notifies the user with a desktop notification and banner upon start

---

## 🛠️ Prerequisites

- Windows 10 / Windows 11 (64-bit)
- Node.js 18+ LTS (Tested on Node.js v24.13.1)
- PowerShell 5.1+ (Built into Windows)

---

## 🚀 Setup & Installation

1. Open PowerShell / Command Prompt and navigate to `agent-node`:
   ```cmd
   cd D:\workspace\device-monitoring\agent-node
   ```
2. Install dependencies:
   ```cmd
   npm install
   ```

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

### Step 2: Remote Workstation Lock ("Demo Wow Moment")
1. In Admin Portal, open the enrolled device detail page: `http://127.0.0.1:8000/admin/devices/{id}`.
2. Click the amber **"Remote Lock"** button and confirm.
3. On the next heartbeat ping (within 10s), the laptop executes Windows `LockWorkStation` immediately.
4. Refresh the Admin page; the command status displays **Success** and `locked_state` shows locked.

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

## ⚠️ Known Limitations & Notes

1. **User Interactive Session Required**:
   - The agent **must** run in the interactive user desktop session (not as a Windows background Service / SCM), because Windows session isolation (Session 0) restricts active window discovery and `user32.dll!LockWorkStation` execution.
2. **Offline Resilience**:
   - If the network drops or the Laravel server restarts, events are safely buffered in `offline_queue.json` and retried automatically.
3. **Log Rotation**:
   - Logs are appended to `agent.log` and automatically rotated when exceeding 5 MB.
