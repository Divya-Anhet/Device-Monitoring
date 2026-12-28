# `Yash-dm` Branch Analysis, Code Review & Workflow (Dec 22 – Dec 26, 2026)

> **Scope:** Read-only analysis of `origin/Yash-dm` commits over the past 4 days (`2026-12-22` to `2026-12-26`).  
> **Git Status Note:** Local `Yash-dm` is at `f78db08b`, while `origin/Yash-dm` is at `cbd366b7`. All three `Yash-dm` commits below have already been merged into `main` via PRs #21, #23, and #24 (`7a90429e`).

---

## 1. Commits Analyzed (`origin/Yash-dm`)

| Commit | Date | Author | Summary |
|---|---|---|---|
| `98f7e86a` | 2026-12-23 10:59 | Yashaswini | **Fixed the Screen View issue** (Windows helper/service consent & active-heartbeat sync + offline Android alert partial) |
| `9ba62209` | 2026-12-23 18:01 | Yashaswini | **Implemented the Custom DPC** (Organization-scoped Android Management enrollment, QR ticket issuance, `ManagedProvisioning.kt`, `OrganizationDeviceScope`) |
| `cbd366b7` | 2026-12-24 17:59 | Yashaswini | **Implement Android enterprise management, kiosk policies, compliance reporting, and device liveness fixes** (Versioned Android policies, Kiosk + recovery leases, enterprise APK deploy, runtime permissions, compliance/kiosk CSV reports, security alert incident state, Windows 401 exit-78 + command journal fix) |

*(Note: `origin/Yash-dm` also contains merge commits pulling `main`, including `f6ddfac6` and `d3ee87a3`.)*

---

## 2. What Was Implemented

### A. Windows Agent & Screen View Fixes (`98f7e86a`, `cbd366b7`)
1. **Screen View Consent Synchronization (`agent-node/agent.js`, `screen_manager.js`, `session_helper_agent.js`, `ipc_bridge.js`):**
   - Added `waitForActiveHeartbeat: true` in `SessionHelperAgent` so the helper does **not** start screen capture immediately after the user clicks Allow; it waits for the server heartbeat to confirm `status === 'active'`.
   - Added `consent_mode` (`interactive` | `standing` | `admin_bypass`) validation in `ipc_bridge.js` and cached `screenConsentResponse` in `session_helper_agent.js` so duplicate `requested` heartbeats retry the consent reply without re-prompting the user.
   - Added regression tests in `agent-node/test_screen_manager.js`.
2. **Windows Service HTTP 401 & Command Journal Hardening (`agent-node/agent.js`, `DeviceAgentService.cs`):**
   - On HTTP `401` in service mode, `handleUnauthorizedReset()` clears credentials, sets `config.requires_reenrollment = true`, and exits with code **`78`** (`REENROLL_REQUIRED_EXIT`). `DeviceAgentService.cs` recognizes exit code `78` and stops restarting `agent.js` in a tight loop until an admin runs `--re-enroll`.
   - Migrates legacy `executed_commands.json` into `ProgramData\DeviceAgent` so commands are not re-executed after upgrading.
   - Added tests: `agent-node/test_401_reset.js`, `agent-node/test_401_service_runtime.js`.

### B. Custom DPC & Multi-Organization Isolation (`9ba62209`)
1. **Organization-Scoped Enrollment (`AndroidManagementEnrollment`, `AuthorizeAndroidManagement`, `OrganizationDeviceScope`):**
   - Added `android_management_enrollments` & `android_management_memberships` (`2026_12_23_000002_create_android_management_enrollments.php`) and `php artisan android:authorize-management` command.
   - `EnsureIsSuperAdmin` attaches `OrganizationDeviceScope::REQUEST_ATTRIBUTE`, automatically scoping `Device` and related models (`DeviceActivity`, `DeviceCommand`, `ScreenSession`, `SecurityAlert`, etc.) so admins only see devices belonging to their authorized organization.
   - `AndroidProvisioningService::canIssueManagedQr()` enforces strict HTTPS URLs (`APP_URL`, `ANDROID_AGENT_APK_URL`) and a valid 43-char Base64URL `ANDROID_AGENT_SIGNATURE_CHECKSUM` before generating a Device Owner QR ticket (`/admin/devices/{device}/android-management`).
2. **Android DPC Provisioning (`ManagedProvisioning.kt`, `ProvisioningModeActivity.kt`, `PolicyComplianceActivity.kt`, `Enroller.kt`):**
   - Supports Device Owner QR extras (`enrollment_ticket`, `organization_id`) and binds the enrollment to `ANDROID_ID` + Device Owner check-in.

### C. Android Enterprise Policies, Kiosk, Apps & Compliance (`cbd366b7`)
1. **Versioned Android Policies & Group/Device Delivery (`AndroidPolicyController`, `AndroidPolicySync`, `ManagedPolicySync.kt`):**
   - Added `2026_12_24_000001_create_android_policies.php` + `2026_12_24_000006_track_kiosk_policy_versions.php`.
   - Supports versioned policies, rollback, stale-edit conflict protection, group & device assignments, and `android_policy_sync` commands delivered via heartbeat.
   - `EnterpriseSecurity.kt` enforces `disable_camera`, `block_unknown_sources`, and `screen_capture_blocked` (also reflected in `SysInfo.kt` capabilities and `AgentService.kt` blocking `screen_session`).
   - `ManagedRuntimePermissions.kt` manages runtime permission grants/denials in Device Owner mode.
2. **Kiosk Mode & Time-Bounded Recovery (`ManagedKiosk.kt`, `AndroidKioskRecovery.php`):**
   - Added `2026_12_24_000003`–`000005` migrations (`android_kiosk_recoveries` with `recovery_hash`, `lease_issued_at`, `lease_expires_at`, `exit_confirmed_at`).
   - Supports single-app/multi-app kiosk lock-task mode, remote admin deactivation, and time-bounded (max 300s within 24h) recovery exit codes with confirmed exit auditing.
3. **Enterprise APK Deployment (`Admin/AndroidAppController`, `Api/AndroidAppController`, `AndroidAppJobs`, `ApprovedAndroidApk`, `EnterprisePackages.kt`):**
   - Validates uploaded APKs (SHA-256 hash, manifest, organization signer), stores private APK assets, dispatches install/uninstall jobs, and tracks readback status.
4. **Compliance, Kiosk Audit & Liveness Alerts (`ReportController`, `SecurityAlert`, `android-agent-alerts.blade.php`):**
   - Added `/admin/reports/android-compliance` and `/admin/reports/android-kiosk-audit` with chunked CSV exports and formula-injection protection.
   - Added `2026_12_24_000007_add_security_alert_incident_state.php` + dashboard banner for Android agents that stopped checking in.

---

## 3. Code Review Findings

### Strengths
- **Strong Tenant Isolation:** `OrganizationDeviceScope` cleanly isolates organization-owned devices across `Device` and all child telemetry models without duplicating query logic in every controller.
- **Fail-Closed Provisioning Security:** `AndroidProvisioningService::canIssueManagedQr()` refuses to emit Device Owner QR payloads over HTTP or without a valid 43-char signing checksum.
- **Safe Kiosk Recovery:** Kiosk exit uses hashed recovery codes (`recovery_hash`), short-lived leases (`<= 300s`), and explicit `exit_confirmed_at` confirmation rather than leaving devices permanently stranded or permanently unlocked.
- **Windows Service Stability:** Exit code `78` in `agent.js` + `DeviceAgentService.cs` cleanly stops infinite 401 crash loops while keeping the setup server disabled.
- **Strong Test Coverage:** Added dedicated feature & unit tests (`AndroidManagementEnrollmentTest`, `OrganizationDeviceIsolationTest`, `AndroidPolicyTest`, `AndroidExperienceTest`, `AndroidEnterpriseAppsTest`, `Phase6HardeningAndReportingTest`, `test_401_reset.js`, `test_401_service_runtime.js`, `ManagedKioskTest`, `ManagedPolicySyncTest`, `EnterprisePackagesTest`).

### Risks & Observations
1. **Large Binary/Log Artifacts Committed to Git:**
   - Commits `9ba62209` and `cbd366b7` committed ~100+ PNG screenshots and raw test logs under `docs/testing/phase-2/` and `docs/final-technical-audit/`, increasing repository clone size.
2. **Three Parallel Android Policy Systems Coexist:**
   - The codebase now has: (a) `PolicyProfile` (`/admin/policies`), (b) `EmmPolicy` (`/admin/emm` for ManageEngine), and (c) `AndroidPolicyController` (`/admin/android-policy/{org}` for Custom DPC). Clear navigation/documentation is needed so admins know which one targets Basic Agent vs. Custom DPC vs. ManageEngine EMM.
3. **Request-Bound Tenant Scope (`OrganizationDeviceScope`):**
   - `OrganizationDeviceScope` relies on `request()->attributes->get('organization_device_admin_id')` set by `EnsureIsSuperAdmin`. Artisan commands, queued jobs, or non-admin routes bypass this scope (expected for system tasks, but any new admin middleware must also set it if added).
4. **QR Provisioning `.env` Prerequisites:**
   - Real Device Owner QR enrollment requires `APP_URL` (HTTPS), `ANDROID_AGENT_APK_URL` (HTTPS), and `ANDROID_AGENT_SIGNATURE_CHECKSUM` to match the hosted APK's signing certificate.

---

## 4. Workflows of Recently Implemented Features

### Workflow 1: Windows Screen View Consent & 401 Handling (`98f7e86a`, `cbd366b7`)
```mermaid
sequenceDiagram
    participant Admin as Admin Dashboard
    participant API as Laravel API
    participant Svc as Windows Service (agent.js)
    participant Helper as Session Helper (User Session)

    Admin->>API: POST /admin/devices/{id}/screen-sessions
    Svc->>API: Heartbeat (poll)
    API-->>Svc: screen_session (status: requested)
    Svc->>Helper: IPC screen_request (requested)
    Helper->>Helper: Prompt employee (screen_consent.ps1)
    Helper->>Svc: IPC screen_consent_result (allow/deny, consent_mode)
    Svc->>API: POST screen-session respond
    API-->>Svc: Next heartbeat (status: active)
    Svc->>Helper: IPC screen_request (active)
    Helper->>Svc: IPC screen_frame (JPEG) -> API upload

    Note over Svc,API: If API returns HTTP 401 in service mode:
    Svc->>Svc: Clear tokens, set requires_reenrollment=true, exit(78)
    Svc-->>Svc: DeviceAgentService.cs sees exit 78 -> stops restart loop
```

### Workflow 2: Custom DPC QR Enrollment (`9ba62209`)
```mermaid
flowchart LR
    A["Admin runs php artisan android:authorize-management"] --> B["Admin opens /admin/devices/{id}/android-management"]
    B --> C{"HTTPS + 43-char Checksum valid?"}
    C -- No --> D["QR Blocked (LogicException / Warning)"]
    C -- Yes --> E["Generate one-time Enrollment Ticket + QR"]
    E --> F["Factory-reset Tablet (6-tap QR scan)"]
    F --> G["ProvisioningModeActivity / PolicyComplianceActivity"]
    G --> H["POST /api/v1/android-management/prepare & Enroll"]
    H --> I["Device Owner active + Scoped to Organization"]
```

### Workflow 3: Android Enterprise Policy, Kiosk & Recovery (`cbd366b7`)
```mermaid
flowchart TD
    A["Admin creates/updates Android Policy (versioned)"] --> B["Assign to Group or Device"]
    B --> C["Laravel queues android_policy_sync command"]
    C --> D["Device Heartbeat delivers policy_sync / app_sync flags"]
    D --> E["ManagedPolicySync.kt fetches & applies policies"]
    E --> F["EnterpriseSecurity (camera/unknown sources/screen block)"]
    E --> G["ManagedKiosk (single/multi-app lock task)"]
    E --> H["EnterprisePackages (verified private APK install/uninstall)"]
    G --> I{"Need Kiosk Exit?"}
    I -- Remote --> J["Admin clicks Deactivate Kiosk -> exit_confirmed_at recorded"]
    I -- Offline/Recovery --> K["Admin issues Recovery Code (<=300s lease) -> Tablet exits & confirms"]
```
