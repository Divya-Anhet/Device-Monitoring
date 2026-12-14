# Device Monitoring: Demo Checklist

Server URL: `https://15.252.184.240`
Demo scope: Laravel admin portal, Windows agent, Android agent (Device Admin mode).
Out of scope for the demo: remote wipe, managed app install, policies, location tracking, Android screen view, security alert feed.

---

## 1. One Day Before

### Server
- [ ] Open `https://15.252.184.240/admin/login` in a browser and confirm there is no certificate warning.
- [ ] Check certificate expiry (current certificate expires **14-12-2026**). If the demo is after this date, confirm renewal worked or renew manually.
  ```powershell
  $tcp = New-Object Net.Sockets.TcpClient("15.252.184.240",443)
  $ssl = New-Object Net.Security.SslStream($tcp.GetStream())
  $ssl.AuthenticateAsClient("15.252.184.240")
  [Security.Cryptography.X509Certificates.X509Certificate2]$ssl.RemoteCertificate | Format-List Issuer, NotAfter
  ```
- [ ] Confirm the scheduler is running on the server (cron `schedule:run` or `schedule:work`). Without it, offline detection, command timeouts and screen session expiry will not work.
- [ ] Log in as Super Admin and confirm the dashboard KPI cards load.
- [ ] Create demo employees (at least 2) under **Employees**.
- [ ] Take a database backup before the demo.

### Windows laptop
- [ ] Node.js installed, `npm install` done in `agent-node/`.
- [ ] `npm test` passes in `agent-node/`.
- [ ] Node HTTPS test passes:
  ```powershell
  node -e "require('https').get('https://15.252.184.240/',r=>console.log('OK',r.statusCode)).on('error',e=>console.log('FAIL',e.code))"
  ```
- [ ] Remove any old agent state from earlier local tests (`config.json`, `device_secret.dpapi`, `lock_state.json`, `offline_queue.json`, `executed_commands.json`) so enrollment starts clean.
- [ ] Know where `stop-agent.bat` is (safety recovery).

### Android tablet
- [ ] Latest APK installed and charged to at least 60%.
- [ ] Tablet Chrome opens `https://15.252.184.240/` with no warning.
- [ ] Permissions granted: overlay, usage access, notifications, battery optimization exemption.
- [ ] OEM battery settings set (Honor/Xiaomi/Oppo): Auto-launch, Secondary launch, Run in background all ON.
- [ ] All 5 items in the app checklist show `[OK]`.
- [ ] Tablet is on stable Wi-Fi or mobile data that can reach the server.

### Tokens
- [ ] Generate enrollment tokens on the **live** dashboard (tokens from local servers will not work).
- [ ] One token per device, one for Windows and one for Android. Tokens are one-time use, so generate fresh ones on demo day if unsure.

---

## 2. Demo Day Setup (30 minutes before)

- [ ] Laptop and tablet charged, chargers available.
- [ ] Internet stable. Keep a phone hotspot ready as backup.
- [ ] Browser logged in to the admin portal.
- [ ] Close unrelated apps and notifications on the laptop and tablet.
- [ ] Have a second device or browser tab ready to show the admin view while the agent device is locked.
- [ ] Keep this checklist, the offline unlock steps and `stop-agent.bat` handy.

---

## 3. Demo Flow (recommended order)

### Part 1: Admin portal (5 min)
- [ ] Login, show dashboard KPIs: Total Devices, Online, Offline, Locked, Total Employees.
- [ ] Show Employees list and add one employee.
- [ ] Show Devices list and the **Enroll Device** flow.

### Part 2: Windows enrollment and monitoring (8 min)
- [ ] Devices > Enroll Device, select employee, platform Windows, copy the `ENROLL-XXXX-XXXX-XXXX` token.
- [ ] Start the agent (`npm start`). Setup page opens at `http://127.0.0.1:7878/setup`.
- [ ] Enter Server URL `https://15.252.184.240` and the token, accept the transparency notice, enroll.
- [ ] Verify the device shows **Enrolled** and **Online** within about 10 seconds, with battery, RAM, storage and OS populated.
- [ ] Switch between Chrome, Explorer and an editor for 15 to 30 seconds. Show **Current Activity** updating on the device page.
- [ ] Show **Installed Applications** inventory.
- [ ] Mention privacy: transparency notice, no keystrokes, passwords, camera or microphone data.

### Part 3: Remote lock, unlock, restart (5 min)
- [ ] Click **Lock**. Overlay covers all monitors and the badge shows locked by admin with time.
- [ ] Click **Unlock**. Overlay closes and the command shows **Success**.
- [ ] Show command statuses: Pending, Sent, Success, Failed.
- [ ] Restart: show the confirmation message only. **Do not run it** unless on a safe test machine.

### Part 4: Consent-based screen viewing, Windows (5 min)
- [ ] Device online and unlocked, click **Request Screen View**.
- [ ] Employee consent prompt appears on Windows. Show **Deny** first (viewer shows Denied).
- [ ] Request again, click **Allow**. Show the top sharing indicator and frames updating about every 2 seconds.
- [ ] Right-click the sharing indicator, choose **Stop sharing**, and verify the session closes.
- [ ] Mention: frames are deleted when the session ends, max 15 minutes.

### Part 5: Android enrollment and monitoring (8 min)
- [ ] Enroll Device, platform Android, copy token.
- [ ] Enter Server URL and token in the Device Agent app. Verify **Enrolled** and **Online** within about 30 seconds.
- [ ] Open Chrome on the tablet for about 15 seconds. Show **Current Activity** updating.
- [ ] Show that **Request Screen View** is disabled for Android (planned for a later phase).
- [ ] Click **Lock** on the dashboard. Tablet shows the lock overlay within about 30 seconds.
- [ ] Click **Unlock**. Overlay clears and the Locked badge clears.

### Part 6: Offline unlock (optional, 8 min, rehearse first)
- [ ] Lock the device, then take it offline (turn off Wi-Fi or pause the server connection).
- [ ] Device shows the 6-digit challenge.
- [ ] In the admin portal, open **Offline Unlock Code**, enter the challenge, get the 8-digit code.
- [ ] Enter the code on the device. Device unlocks locally.
- [ ] Reconnect. Show the **Audit Logs** entry `device.offline_unlock`.
- [ ] Note: while the device can reach the server, an offline code is rejected ("Device is online").
- [ ] Optional: show the 5 wrong attempts then 60 second lockout.

### Part 7: Reports and audit logs (4 min)
- [ ] Open Login/Logout, Application Usage, Online/Offline, Command History, Screen Sessions.
- [ ] Export one CSV.
- [ ] Open **Audit Logs** and show admin actions recorded.

---

## 4. Talking Points

- Authorized and transparent monitoring: consent prompt, visible indicator, transparency notice.
- No covert collection of passwords, keystrokes, private messages, camera or microphone.
- Every admin action is audit logged.
- Commands support Pending, Sent, Success and Failed statuses.
- Offline protection: grace lock after 120 seconds without heartbeat, challenge-response unlock.
- Encrypted device communication over HTTPS, device secret stored encrypted (DPAPI on Windows, Keystore on Android).

### Known limitations (be upfront)
- Windows lock is a user-space overlay. A local administrator can stop the agent. Stronger protection needs a Windows Service (C#/.NET).
- Android remote unlock cannot clear a user PIN or biometric lock without Device Owner.
- Android restart, wipe and silent app install need Device Owner (Android Enterprise).
- Android screen viewing needs user approval for every session (MediaProjection), planned for a later phase.
- Demo uses HTTP polling and Blade UI. Production plan can add WebSockets, Redis and a different stack if the client requires it.
- Demo certificate is an IP-based Let's Encrypt certificate. Production will use a domain name.

---

## 5. If Something Goes Wrong

| Problem | Quick fix |
|---|---|
| Device not showing Online | Check internet, check server reachable from device, wait one heartbeat (10s Windows, 30s Android) |
| Certificate warning | Check expiry date, check you used `https://15.252.184.240` exactly |
| Enrollment token rejected | Token already used or from a different server. Generate a new token on the live dashboard |
| Windows overlay stuck | Run `agent-node\stop-agent.bat` |
| Android lock not applying | Wait up to 30 seconds, confirm app is running and permissions are OK |
| Offline code rejected | Confirm the device is truly offline, enter the current 6-digit challenge, wait out any 60 second lockout |
| Commands stuck Pending | Confirm scheduler is running and device is online |
| Screen view not starting | Device must be online, unlocked and Windows. Check the consent prompt is not hidden behind other windows |
| Server down | Fall back to recorded screenshots or video of the flow |

---

## 6. After the Demo

- [ ] Unlock all test devices so they remain usable.
- [ ] Stop the agent with `stop-agent.bat` or disable `DeviceMonitoringAgent` on your own laptop.
- [ ] Revoke or delete test devices and unused tokens if needed.
- [ ] Note client feedback and questions.
- [ ] Move on to `POST_DEMO_CHECKLIST.md`.