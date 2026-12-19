# Android Agent — System Workflows

This guide explains how the Android monitoring system works in simple terms for a live demonstration.

---

## 1. Device Enrollment

```mermaid
flowchart LR
    Admin[Admin Dashboard] -->|Creates Android device & generates one-time code| Code[One-Time Enrollment Code]
    Code -->|Admin shares code| Employee[Employee opens Device Agent app]
    Employee -->|Enters server address, code & accepts consent| Server[Monitoring Server]
    Server -->|Verifies code & saves device record| Enrolled[Device Enrolled & Monitoring Starts]
```

**How it works:**
An administrator adds a new Android device on the dashboard, which generates a temporary one-time enrollment code (valid for 48 hours). On the tablet, the user enters the server address and code, reviews the privacy consent notice, and taps **Enroll device**. Once verified, the tablet receives a private access credential and begins background reporting.

> *Note: Automated factory-reset QR code provisioning is built into the backend (`available but currently hidden` behind a configuration toggle) and is not part of the current manual-install demo.*

---

## 2. Heartbeat & Pending Commands Loop

```mermaid
flowchart TD
    Start[Agent Background Service Running] --> Send[Send Health & Status Heartbeat every 30s]
    Send --> Server[Monitoring Server Updates Online Status]
    Server --> Reply{Any Pending Admin Commands?}
    Reply -->|Yes| Exec[Execute Command on Tablet]
    Exec --> Ack[Send Result Back to Server]
    Reply -->|No| Wait[Wait 30 Seconds]
    Ack --> Wait
    Wait --> Send
```

**How it works:**
Every 30 seconds, the Android agent sends a lightweight check-in ("heartbeat") containing battery level, memory, storage, OS version, and lock status. The server marks the tablet as **Online** and replies with any queued commands (such as Lock or Unlock). After executing a command, the agent immediately sends a confirmation status back to the dashboard.

---

## 3. Remote Lock & Unlock Sequence

```mermaid
sequenceDiagram
    participant Admin as Admin Dashboard
    participant Server as Monitoring Server
    participant Agent as Tablet Agent
    participant Screen as Tablet Display

    Admin->>Server: Click "Lock"
    Server->>Server: Mark device admin-locked & queue Lock command
    Agent->>Server: Periodic Heartbeat
    Server-->>Agent: Lock command + admin-locked flag
    Agent->>Screen: Show full-screen lock screen & turn display off
    Agent->>Server: Report Lock command Success
    Note over Screen: Touch & navigation blocked; screen sleep enforced on wake

    Admin->>Server: Click "Unlock"
    Server->>Server: Clear admin-locked flag & queue Unlock command
    Agent->>Server: Periodic Heartbeat
    Server-->>Agent: Unlock command
    Agent->>Screen: Remove full-screen lock screen
    Agent->>Server: Report Unlock command Success
```

**How it works:**
When the administrator clicks **Lock**, the tablet receives the command on its next heartbeat, covers the entire screen with a full-screen lock notice (blocking touch, Home, Recents, and notifications), and turns off the display. If someone presses the power button while locked, the lock cover stays active and turns the screen back off after roughly one second. Clicking **Unlock** reverses this on the next check-in and removes the lock screen.

---

## 4. Remote Restart Sequence

```mermaid
flowchart LR
    Admin[Admin Clicks Restart] --> Server[Server Queues Restart Command]
    Server --> Agent[Tablet Receives Command]
    Agent --> Check{Full Device Owner?}
    Check -->|Yes| Reboot[Wait 3s & Reboot Tablet]
    Check -->|No| TBD[TBD pending Task A]
```

**How it works:**
**TBD (pending Task A).** On fully provisioned company-owned devices (Device Owner mode), the tablet reports success and reboots itself. For standard Device Admin demo tablets without Device Owner, silent reboot error handling and UI behavior are currently under investigation in **Task A**.

---

## 5. Activity Tracking ("Current Activity" on Dashboard)

```mermaid
flowchart LR
    Use[Employee Uses an App e.g. Chrome] --> Usage[Tablet Collects App Foreground Usage]
    Usage --> Queue[Store Events in Offline-Safe Queue]
    Queue --> Upload[Upload Batch to Server after Heartbeat]
    Upload --> Dash[Dashboard Displays Current Activity & App Usage Report]
```

**How it works:**
With **Usage Access** permission enabled, the agent reads Android's foreground app usage history and screen idle/active transitions (it never reads typed text or webpage content/window titles). Events are saved in a local queue so nothing is lost if Wi-Fi drops, then uploaded in batches so the dashboard's **Current Activity** card and **App Usage Report** stay up to date.

---

## 6. Offline Detection & Keepalive Recovery

```mermaid
flowchart TD
    Running[Agent Heartbeat Every 30s] -->|Network lost or app stopped > 120s| Offline[Server Marks Tablet Offline]
    Closed[App Swiped from Recents / Memory Cleared] --> Watchdog[Background Alarm & Periodic Watchdog]
    Watchdog -->|Wakes Service| Running
    Running -->|Heartbeat Resumes| Online[Server Marks Tablet Online]
```

**How it works:**
Because Android devices poll every 30 seconds to conserve battery, the server waits **120 seconds** without a heartbeat before flagging an Android tablet as **Offline** (compared to 60 seconds on Windows). If the tablet app is swiped away from recent apps, built-in wake alarms and periodic background checks restart the monitoring service automatically (provided tablet battery settings allow background launch).

---

## 7. Boot & Restart Recovery of Locked State

```mermaid
flowchart LR
    Reboot[Tablet Reboots or App Restarts] --> Check{Was Device Locked?}
    Check -->|Yes| ReLock[Immediately Re-display Lock Overlay]
    ReLock --> Start[Start Background Monitoring Service]
    Check -->|No| Start
```

**How it works:**
The tablet securely saves whether it is locked inside encrypted storage on the device. If an employee restarts the tablet or kills the app while locked, the boot listener and service startup immediately re-apply the full-screen lock overlay before normal usage can resume.

---

The employee opens the screen sharing notification and approves the Android prompt. The ongoing notification and the dashboard viewer both provide a stop action.
