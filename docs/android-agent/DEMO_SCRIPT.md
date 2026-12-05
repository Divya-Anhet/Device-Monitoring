# Android Agent — Live Demo Script

**Setup Assumptions:** Manual APK installation in **Device Admin** mode on the Honor tablet (`HEY2_W09`, Android 14). Provisioning QR is hidden (`ANDROID_SHOW_PROVISIONING_QR=false`). All checklist permissions (**Device Admin**, **Display over other apps**, **Usage Access**, **Battery unrestricted**, **Notifications**) and Honor **Battery > App launch > Manage manually** (all 3 toggles ON) are enabled beforehand.

---

## Step 1: Provision & Enroll Tablet
- **Action:** On the Admin Dashboard (**Devices > Enroll Device**), select the employee, enter device name (e.g., `HONOR Pad 9`), select **Android**, and submit. Open **Device Agent** on the tablet, enter the server URL and one-time `ENROLL-*` code, accept the consent notice, and tap **Enroll device**.
- **Expected Result:** Tablet displays `Enrolled: DEV-...`; Admin Dashboard updates device status to **Enrolled**.
- **What to say:** *"Here an administrator creates an Android device record and issues a temporary one-time enrollment token. The employee reviews our transparency notice, enters the code once, and the tablet securely stores its device credential without needing a factory reset."*

## Step 2: Verify Online Status & Telemetry
- **Action:** Open the device details page on the Admin Dashboard (`admin/devices/{id}`) and wait up to 30 seconds.
- **Expected Result:** Connectivity shows **Online** (green indicator) alongside tablet battery level, RAM usage, storage usage, and Android OS version.
- **What to say:** *"Every 30 seconds the foreground service checks in with battery, memory, storage, and OS health. Because mobile networks save battery, the server keeps Android online for up to 120 seconds between heartbeats."*

## Step 3: Live Activity Tracking ("Current Activity")
- **Action:** Minimize **Device Agent**, open **Google Chrome** on the tablet for ~10–15 seconds, then check the dashboard after the next 30-second heartbeat.
- **Expected Result:** The **Current Activity** card shows Chrome (`Active`), without capturing webpage titles or keystrokes.
- **What to say:** *"With Usage Access enabled, the agent reports only which app is in the foreground and for how long—never passwords, messages, or page contents—so managers see live Current Activity on the dashboard."*

## Step 4: Remote Lock
- **Action:** Click **Lock** on the Admin Dashboard and confirm.
- **Expected Result:** Within ~30 seconds, the tablet displays the full-screen `"Device locked by administrator"` overlay and turns off the screen; dashboard shows **Locked by [Admin]** and `Lock Device: Success`.
- **What to say:** *"When an administrator issues a Lock command, the tablet picks it up on the next check-in, locks the display, and raises a full-screen security overlay."*

## Step 5: Attempt Lock Bypass
- **Action:** Press the tablet's **Power button**, tap anywhere on the lock notice, and attempt **swipe-up**, **Home**, **Recents**, and **notification shade pull-down**.
- **Expected Result:** Touch and navigation gestures are blocked by the overlay; after pressing power, the overlay stays in front and the screen locks again after ~1 second.
- **What to say:** *"Even without factory-reset Device Owner mode, the full-screen window blocks navigation gestures and apps, and automatically re-locks the display if someone tries pressing the power button."*

## Step 6: Remote Unlock
- **Action:** Click **Unlock** on the Admin Dashboard and wait up to 30 seconds (wake screen if asleep).
- **Expected Result:** The lock overlay disappears cleanly, normal tablet navigation returns, and the dashboard updates `Unlock Device: Success`. *(Note: On-device verification of the Connectivity `Locked` badge clearing after APK reinstall is pending final verification.)*
- **What to say:** *"As soon as the administrator clicks Unlock, the agent removes the overlay and restores normal access on the next check-in."*

## Step 7: Remote Restart — **TBD (pending Task A)**
- **Action:** Click **Restart** on the Admin Dashboard and check Command History.
- **Expected Result:** **TBD (pending Task A)** — silently rebooting Android requires full Device Owner mode; graceful error reporting (`restart_not_supported_without_device_owner`) without any tablet UI popup is being finalized in Task A.
- **What to say:** *"Silent remote reboot requires full company-owned Device Owner provisioning. On a manually enrolled tablet, we surface that policy limitation cleanly back to Command History. [Exact UI result TBD pending Task A]."*

## Step 8: Background Survival & Offline Detection
- **Action:** *(Part A)* Minimize the app / swipe it from Recents on the Honor tablet and observe heartbeats continuing via the background service/keepalive. *(Part B)* Turn tablet Wi-Fi OFF and wait ~120+ seconds.
- **Expected Result:** While connected and minimized, heartbeats keep the tablet **Online**; once Wi-Fi stays off past 120 seconds (with scheduler active / live view), status transitions to **Offline** (`Last seen ...`).
- **What to say:** *"If someone closes the app window, the foreground service and keepalive watchdog maintain monitoring. Only when the tablet genuinely loses connectivity past 120 seconds does the dashboard flag it Offline."*

---

> *Reminder during Q&A: **Screen Viewing** (`MediaProjection`) is marked **Phase B: planned**—the button is intentionally disabled for Android devices in Phase A.*
