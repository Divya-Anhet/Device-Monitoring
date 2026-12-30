# Windows user guide and manual testing

This guide covers the 60 implemented or partially implemented groups in the [Windows verification matrix](WINDOWS_FEATURE_VERIFICATION_MATRIX.md). The other 15 are listed at the end. Keep the [manual testing tracker](WINDOWS_MANUAL_TESTING_TRACKER.md) open. The audit had 27 Chromium screenshots and zero native Windows E2E passes. Reference material includes the [inventory](WINDOWS_COMPLETE_FEATURE_INVENTORY.md), [native audit checklist](WINDOWS_END_TO_END_TEST_REPORT.md), [gap register](WINDOWS_GAP_ANALYSIS_REPORT.md), [security report](WINDOWS_SECURITY_AND_RELIABILITY_REPORT.md), [regression evidence](WINDOWS_REGRESSION_TEST_RESULTS.md) and [readiness verdict](WINDOWS_PRODUCTION_READINESS_REPORT.md).

## Before any write or Windows test

Use an approved isolated Windows test device, staging dashboard, active test employee and staging-only account. The shared dashboard requires **Super Admin**. Website Management also checks organization membership. Installation and maintenance use an authorized local Windows administrator. Ordinary Agent tests use the assigned lab user. Confirm the OS build, Agent signer and checksum, staging HTTPS hostname and VM snapshot with IT. Confirm console access and an approved recovery process before any action that might interrupt access. Explicit permission is required before disruptive controls. Keep Windows wipe disabled.

Examples use device **WIN-QA-01**, person **QA Operator**, asset **QA-WIN-001**, and the placeholder origin **https://qa.example.test**. Substitute approved test values. Routes starting with **/admin/** are paths on your signed-in dashboard host. Where a page lacks a sidebar entry, the actual route is given.

**Agent baseline.** The Windows source package and installer identify **1.0.5**. Use an IT-approved signed build containing the audited functions. Source version does not establish the production installer version or signer. The current installer requires admin rights, installs under Program Files by default, and registers a LocalSystem service. Older per-user documentation describes a different install path. Record deviations and confirm that the intended control is advertised by the test Agent. Dashboard-only controls can be inspected without an Agent.

**Timing.** Current defaults are about **5 seconds** per Windows heartbeat, **60 seconds** before offline classification and **120 seconds** for ordinary command timeout. Dashboard polling, retry and server scheduling add time. App inventory starts around **5 seconds** and repeats every **30 minutes**. Website policy sync is rate-limited to about **60 seconds**. Reports read stored records on page load or Filter. Activity and extension batches can be delayed by network failure, user inactivity or retries. Measure the actual intervals and compare timestamps. [Monitoring config](../../../config/monitoring.php) · [Agent schedules](../../../agent-node/agent.js) · [App scanner](../../../agent-node/app_scanner.js)

**Proof.** Record date/time, feature ID, device or fixture, Agent version, exact action, dashboard state, independent OS outcome when applicable, and redacted screenshots/logs. For dashboard-only flows reopen the record or independently match CSV, stored event or audit entry. If a control is missing, capture the position and check role, flags, platform, enrollment and online/capability state. No previous result is counted as a manual pass.

## Enrollment and credentials

### WIN-01 — Installer and bundled runtime

1. In the dashboard sidebar click **Devices**. Expect **Device Inventory & Enrollment** and **Enroll New Device**. The source has no Windows installer download button.
2. Obtain the IT-approved **DeviceAgent-Setup-<version>.exe** through your approved IT distribution channel. Verify hash, signer, staging HTTPS hostname and lab checkpoint. The Windows audit did not verify a signed installer.
3. After lab installation approval, open the verified installer on the VM as an authorized local admin. Check **I understand and acknowledge this monitoring notice**, continue the installer wizard and finish. If the publisher differs from what IT specified, stop.
4. Verify installed files, bundled runtime, service and local setup. A fresh install can take a few seconds to start. The dashboard reflects this indirectly after enrollment and heartbeat. If startup fails, inspect installer output and local service state with IT. The lab checkpoint restores the previous machine state. [Device Inventory](../../../resources/views/admin/devices/index.blade.php#L6) · [Installer source](../../../agent-node/installer/DeviceAgent.iss#L18)

### WIN-02 and WIN-03 — Local setup, console fallback and one-time ticket

1. Click **Devices → Enroll New Device**. At **Provision Device Enrollment**, fill **Assign to Employee** with QA Operator, **Device Name / Hostname** with WIN-QA-01, and **Asset Code** with QA-WIN-001. Choose the approved zone/location if shown. Under **Target Operating Platform**, select **Windows 10 / 11**. Click **Generate Enrollment Token**.
2. Confirm the pending record. Copy the ticket privately from **Enrollment Credentials Generated (One-Time View)**. Do not include the ticket in evidence.
3. If needed, open **http://127.0.0.1:7878/setup** on the lab VM. Verify **Monitoring Server URL (Pre-configured)**. Paste the ticket in **Enrollment Token**, check **I understand this device is monitored by company IT under the transparent policy above.**, and click **Enroll Device**. A console fallback applies only if the approved interactive Agent offers it. A previously enrolled SYSTEM service with missing credentials requires authorized IT recovery.
4. Expect **Device Enrolled Successfully** locally and **Enrolled** with a recent heartbeat in Devices. The setup listener should stop after success. Test consumed/expired ticket rejection only with disposable staging records. For failure, check ticket, platform, consent, staging origin and TLS. Ask the staging admin for a replacement when needed. Restore the staging fixture rather than changing credentials on an existing device. [Provision form](../../../resources/views/admin/devices/create.blade.php#L46) · [Setup](../../../agent-node/setup_server.js)

### WIN-04 through WIN-08 — Identity and access lifecycle

Reset, revocation and removal are controlled tests. Obtain permission and confirm console recovery before using these controls.

| ID | Clicks or action | Dashboard, Windows evidence and recovery |
|---|---|---|
| WIN-04 | **Devices** → find WIN-QA-01 → open its record and note its device ID. Reopen after an approved normal Agent/service restart. Use staging fixtures for repeat identity/duplicate enrollment. | Expect the same intended record and explicit denial of an invalid/repeated ticket. Compare hardware/record ID and audit. Restore staging data if the duplicate test creates a bad fixture. |
| WIN-05 | **Devices** → test record and note **Last Seen**. For approved recovery test restart the lab Agent through Windows **Services**. There is no dashboard token display or generic rotation button. | Verify stable identity, resumed telemetry, and denied old credentials in the staging test. A 401 or re-enrollment notice requires authorized recovery. Avoid reading out credential material. |
| WIN-06 | On an approved disposable record click **Revoke Device Access**, then confirm. For approved recovery click **Re-enroll Device** on the same record and use the one-time setup flow with authorized SYSTEM-context assistance. | Server denial takes effect immediately and the Agent detects it on subsequent contact. Telemetry should stop. Recovery needs new credentials or coordinated lab snapshots. |
| WIN-07 | Before approving **Reset Enrollment** on staging, record identity. Click it on the disposable record, then confirm. For uninstall acknowledgement inspect record and audit state using the staged uninstall fixture. The acknowledgement endpoint exists without a general button on the current detail view. | Verify pending setup, old token retirement and authorized replacement path. Reset invalidates offline recovery secrets. Use approved staging re-enrollment or checkpoint to recover. |
| WIN-08 | With Agent removal approval, in Windows **Settings → Apps → Installed apps** (Windows 11) or **Apps & features** (Windows 10), find **Device Monitoring Agent** and select the OS **Uninstall** control. Inspect **Devices** and **Reports → Tamper Alerts**. | Independently confirm removal and cessation of heartbeat. Connected uninstall may notify the server. An offline removal cannot notify immediately. Restore checkpoint or approved reinstall/re-enrollment. |

[Device controls](../../../resources/views/admin/devices/show.blade.php#L282) · [Enrollment lifecycle](../../../app/Http/Controllers/Api/DeviceEnrollmentController.php#L42) · [Installer source](../../../agent-node/installer/DeviceAgent.iss)

## Service, Agent maintenance and telemetry

The default service/Agent installation described above is required for the service-specific tests. Read operations under **Devices → Details** and **Dashboard** show stored or polled telemetry. Background mechanisms have no button of their own. Use read-only Windows tools first. Any intentional crash, service start/stop, sign-out, VM network change or upgrade needs approved lab scope.

| ID and purpose | Exact starting point and sequence | Expected result, timing and recovery |
|---|---|---|
| WIN-09 Service/autostart and watchdog | **Devices → Details**, record Last Seen. In Windows open **Services**, find **Company Device Monitoring Agent** and inspect Running, automatic startup and Log On. Open **Task Scheduler → Task Scheduler Library** and inspect **DeviceMonitoringAgentWatchdog** if installed. | Verify actual service identity and reports before interactive sign-in during a separately approved boot test. Watchdog schedule in source repeats about 5 minutes. Verify a new heartbeat after recovery. If absent, confirm package type and installer evidence. Use snapshot or approved repair. |
| WIN-10 Single Agent and legacy migration | With the lab version actually installed, open **Task Manager → Details** and **Task Scheduler**. Compare approved pre/post-upgrade process and startup lists. **Devices → Details** should show one identity. | One service runtime and intended helpers, with legacy startup paths retired after approved migration. Agent health is not measured by counting all Node processes. A duplicate starts a troubleshooting case. Restore previous snapshot. |
| WIN-11 Local credential protection | Have lab IT check owner/permissions of Agent state via Windows file **Properties → Security**, and compare standard-user access with the approved service context. Read **Devices → Details → Last Seen**. | Service can authenticate across restart; normal lab user cannot obtain protected credentials. Never open or export secret content. If access differs, capture redacted ACL evidence and restore the verified baseline. |
| WIN-12 Interactive helper and tray | On the lab VM inspect its notification area and **Task Manager → Users/Details**, then use two approved test sessions if available. **Devices → Details** shows the current user/foreground state when supported. | Interactive helper follows the expected session. Tray, helper and foreground reporting should correspond. A disconnected user session can affect visibility. Sign back in to original test session or restore the VM. |
| WIN-13 Restart/crash recovery | Compare **Services**, **Task Manager → Details**, and **Devices → Details** before and after an explicitly approved disposable-lab service recovery exercise. | Watchdog/service recovers without a duplicate identity or duplicate processes, and telemetry resumes. Wait through actual service or watchdog timing. Record stalled recovery instead of repeatedly restarting. Use console and checkpoint. |
| WIN-14 In-place upgrade | Record installed version, Agent identity, recent heartbeats and assigned test policy. Run the newer signed setup only on the approved lab VM after backup/checkpoint. Recheck **Services**, Windows installed apps and **Devices → Details**. | Compare signer, installed version, preserved enrollment/config and resumed telemetry. Check for old startup entries, repeated setup and lost policy. Restore the previous VM/staging state if the approved upgrade fails. Signed previous-to-current upgrade remains unverified. |
| WIN-15 Resource use and stability | Use Windows **Task Manager** or **Performance Monitor** on the lab VM during approved idle/active and disconnect runs; compare heartbeat and activity via **Dashboard** and **Devices**. | Record actual CPU, memory and disk overhead and long-run availability. No fixed SLA was verified. This is resource testing of the Agent itself. Dashboard CPU telemetry is not implemented. End the test or restore the snapshot if the VM is affected. |
| WIN-16 Logs and queued events | With IT access inspect Agent log timestamps and file sizes only, then compare **Reports → App Usage** before and after an approved reconnect. | Observe replay of accepted events once and bounded Agent logs. Current logger retains one prior file and rotates at roughly 5 MiB. Timing depends on activity, network and log growth. Sanitize logs and avoid changing queue state by hand. |
| WIN-17 Heartbeat and status polling | On **Dashboard** or **Devices → Details**, observe **Connectivity** and **Last Seen** over several expected heartbeat intervals. Compare Windows service time and reported timestamp. | A live VM reports on the configured interval. If stale, check service, staging DNS/TLS, session time and authorized connectivity. There is no general force-heartbeat button. |
| WIN-18 Offline and reconnect | With approval disconnect only the test VM using the lab console. Observe **Devices → Details** and **Reports → Online / Offline**. Reconnect its virtual network. | Expect **Offline** after the configured threshold and renewed **Online** after contact, with corresponding report transitions. If timing differs compare actual deployment setting and scheduler. Restore the original connection. |
| WIN-19 Approved server URL migration | No current dashboard control submits **update_server_url**. Backend/Agent have the authorized command handler. For read-only learning, verify the preconfigured origin in the local setup screen or consult IT's signed build manifest. | Actual migration is **BLOCKED** without approved staging operator access and two allowed HTTPS hosts. A later lab test compares old/new authenticated destinations and uses a verified recovery endpoint or checkpoint. No URLs should be changed on the working machine. |
| WIN-20 Model, serial and OS | **Devices → Details → Device Details**. Compare hardware model, OS and available serial data with Windows **Settings → System → About** and approved system information. | Supported values should match after heartbeat. Missing OEM fields can be unavailable and must not be fabricated. Check whether the Agent is enrolled and recently reporting. No changes to undo. |
| WIN-22 RAM, disk and battery | **Devices → Details → Live Status**, compare **Battery**, **Memory (RAM)** and **Storage** with Windows **Task Manager** and **Settings → System → Storage**. | Expect plausible values within sample timing. VM/desktop battery may be absent. For charge/discharge states use authorized battery hardware. Capture timestamps and compare like units. |
| WIN-23 Installed application inventory | **Devices → Details**, scroll to **Installed Applications Inventory** and type a known name in **Filter applications...**. Compare with Windows **Installed apps** for the same machine/user scope. Clear search to restore. | Initial scan starts after about 5 seconds, then every 30 minutes. Missing/stale rows can reflect registry scope or a scan problem. No Windows refresh button or immediate post-install trigger exists. GAP-22. |
| WIN-25 Foreground application | **Devices → Details** inspect last/current application. On the lab VM open two benign apps in turn, e.g. Calculator and Notepad. Check **Dashboard → Recent Device Activity** and the device activity report. | Foreground application and available title change after Agent sampling and heartbeat. Data does not enumerate all running processes. Close test apps to restore. |
| WIN-27 App duration, idle and active time | Use the same two apps, record foreground start/end and an idle interval. Open **Reports → App Usage** and the **/admin/reports/screen-time** page. Apply the test device/date controls described below. | Compare closed activity and elapsed active foreground time. Wait for upload/next refresh. Windows Screen Time is active foreground time. A currently open segment may not yet appear in a duration total. |
| WIN-28 Logon, logoff and lock transitions | After approval, generate one Windows lab session transition at a time and note native timestamps. Open **Reports → Login / Logout**, select device and date range and click **Filter**. | Match recorded transitions and durations to actual Windows events. Ordinary Windows lock and Agent admin overlay are distinct. Return to the original approved session and verify service remains running. |

[Agent runtime](../../../agent-node/agent.js) · [Session helper](../../../agent-node/session_helper_agent.js) · [System telemetry](../../../agent-node/sysinfo.js) · [Installer](../../../agent-node/installer/DeviceAgent.iss) · [Legacy URL command](../../../agent-node/commands.js#L220)

## Employees, assets and physical placement

### WIN-30 — Employee records and assignment

Open **Employees** in the sidebar. Click **Add New Employee** on **Employee Directory**. Enter **Employee ID** QA-EMP-01, **Full Name** QA Operator, **Email Address** qa-operator@example.test, **Department** QA, **Designation** Tester and **Joining Date** (the staging test date). **Contact Number** is optional. Select **Status → Active** and click **Save Employee**, then reopen the employee name. Use the directory row's **Actions** menu → **View**, **Edit**, or **Deactivate**/**Activate**. On edit, use **Save Changes** or **Cancel**. Test the active/inactive summary filters and enter QA-EMP-01 in the search box, then click **Search**. To test assignment, use the Device setup flow and select this active employee. Verify device row, employee detail and audit state immediately. If missing, verify search/status, unique ID and whether the employee was deactivated. Restore original values/status or the disposable database. Irreversible **Delete** needs specific staging approval and existing linkage review. [Directory](../../../resources/views/admin/employees/index.blade.php) · [Create](../../../resources/views/admin/employees/create.blade.php)

### WIN-31 — Asset code and reassignment

On **Devices → Details**, expand **Edit asset code**, enter a unique value such as QA-WIN-002 and click **Save asset code**. Reopen the record and confirm the change. Click **Reassign Employee** (or **Reassign** next to the assigned employee), choose the active employee under **Select New Employee**, enter **Reassignment Notes / Reason** such as QA fixture exchange, then click **Confirm Reassignment**. Verify the current employee and **Device Assignment History**, and independently generate staged activity after the effective time. Older activity retains its original attribution where the report supports it. Restore the original asset code with the same control. An authorized reassignment back creates another history event, so use staging snapshot recovery if the test must be removed. [Device controls and history](../../../resources/views/admin/devices/show.blade.php#L740)

### WIN-32 — Zones and locations

Use sidebar **Master → Zones** and **Master → Locations**. In **Zones**, enter **Zone name** QA Zone and click **Add zone**. In **Locations**, select **Zone** QA Zone, enter **Location name** QA Lab, and click **Add location**. A row's **Edit** action loads the values; **Save changes** updates them. Then use the offered **Zone** and **Location** during **Enroll New Device**. Reopen **Device Details** to verify the placement and look for the selected location in the proper zone. Changes to these records are server-side and visible after refresh. If a location is missing, verify its selected zone/active state. Restore previous staged values and keep historical references. Only remove disposable master data after specific approval and dependency checks. [Master view](../../../resources/views/admin/masters/placement.blade.php) · [Placement fields](../../../resources/views/admin/devices/placement-fields.blade.php)

## Remote commands and app operations

These actions change a Windows machine or its access. A consented lab operator, independently authorized target, console recovery and checkpoint are prerequisites. Inspect only until approved. Report timing is after refresh and dispatch is normally at the next heartbeat. A command toast proves only queuing.

| ID and purpose | Exact controls and sequence after approval | Windows check, failure and restoration |
|---|---|---|
| WIN-33 Lock and unlock | On **Devices → Details**, click **Lock**, confirm. After viewing the result on the lab console, return to the same record, click **Unlock**, confirm. | Independently see the fullscreen Agent overlay and then its disappearance. Compare **Reports → Command History**. Offline, already locked or failed helper may stop execution. Reconnect and use authorized unlock or the pre-approved console recovery procedure. The overlay is an Agent-managed state. |
| WIN-34 Offline grace and administrator unlock | Before the lab test verify the Agent has enrolled offline credentials, and confirm the deployment's grace configuration with IT. The grace setting is not an admin form. In an authorized controlled outage and recovery exercise, use the challenge from **Offline Administrator Unlock** on the approved device. In its dashboard record click **Offline Unlock Code**, use **Device Challenge**, then **Generate Code**. The authorized operator uses the response privately in the corresponding device recovery dialog and selects **Verify & Unlock**. | Verify overlay dismissal and the reconciled event after reconnect. Avoid saving challenge/response screenshots. Missing support, expired/used challenge or revoked credentials require the authorized lab recovery path. Reconnect or restore the checkpoint. |
| WIN-35 Restart | On **Devices → Details**, click **Restart**. Review the **Confirm Device Restart** dialog and select **Confirm Restart** only after explicit reboot approval. | Windows schedules a restart with a 30-second countdown. Record source event and new boot time, then check resumed heartbeat. A **Success** result can precede or outlive an actual reboot (GAP-16). If missing, check capabilities and heartbeat. Use console after reboot; restore checkpoint for a failed lab run. |
| WIN-37 Wipe | Keep Windows wipe disabled. At most inspect the expected absence of **Wipe Device** or record any unexpected appearance without selecting it. | There is no live wipe test in this guide. The Agent's gated code can post success before WMI execution (GAP-17). Escalate unexpected availability to the responsible administrator and preserve the disabled state. |
| WIN-39 Command tracking | On **Devices → Details**, inspect its latest command and open **Reports → Command History**. Select **Device**, optionally **Employee**, **Status** and dates, click **Filter**, then **Export CSV** if approved. | Pending/sent/terminal state should match the staged action, ID and timestamps. The dashboard rejects commands to offline devices and same-type pending/sent work. Already-issued work can be delayed during disconnect and can expire. No general Cancel control for the command queue is present. Avoid reissuing while the native state is unknown. |

[Device actions and gates](../../../resources/views/admin/devices/show.blade.php#L17) · [Command dispatch](../../../agent-node/commands.js#L154) · [Server decisions](../../../app/Http/Controllers/Admin/DeviceCommandController.php#L23)

### WIN-40 — Managed installer catalog

In the signed-in browser open **/admin/apps** → **Managed App Catalog**. There is no current sidebar shortcut. Under its add form fill **App Name** QA Example App, **Platform** Windows, **Package ID / MSI / Winget ID** with the approved fixture's actual MSI product code or package ID, **Version** 1.2.3 (example), **HTTPS Download URL** with the approved signed installer URL, and **SHA-256 (64 hex chars)** with the actual verified digest. **Silent Arguments (Windows optional)** accepts only the fixture's documented arguments. Click **Add to Catalog**. Reopen and confirm row and audit. Catalog creation does not install anything. If validation fails, check the real hash, URL, supported installer and protected package rules. With approval **Remove** deletes the catalog entry; native removal has a separate control. Use a disposable catalog and preserve prior deployment references. [Catalog](../../../resources/views/admin/apps/index.blade.php#L1)

### WIN-41, WIN-42 and WIN-43 — Install, uninstall and update-by-install

1. Use only a benign approved signed MSI/EXE or supported uninstall identity. The Agent requires HTTPS download, matching SHA-256 and valid Authenticode for install. Use an enrolled online approved target and matching Windows catalog entry.
2. Open **Devices → Details**. In the catalog dropdown choose **QA Example App (1.2.3)**. Click **Install App**. For a separately approved removal choose the same catalog entry, click **Uninstall App**, and confirm. MSI or winget uninstall availability depends on package identity, context and installed tooling.
3. For a supported updater, create a second approved version in the catalog and select its **Install App** control. This is an updater/installer behavior test. There is no dedicated Windows Update App control, managed upgrade verification or generic app rollback.
4. Check **Reports → Command History** and independently check Windows installed product/version or its absence. Catalog/command success records the installer outcome rather than the verified product state (GAP-23). A fresh inventory scan can lag for up to the next periodic scan or longer on failure (GAP-22).
5. If the tool fails, check the result reason, configured user/service scope, signing, version and installer return code. Stop on a hash or trust mismatch. For rollback use the approved prior installer/restore plan for that fixture or VM checkpoint with explicit permission. Protect the monitoring Agent package. No Windows executable/app block and unblock or application allowlist exists. [Device app actions](../../../resources/views/admin/devices/show.blade.php#L94) · [Agent app deployment](../../../agent-node/app_deployer.js)

## Screen viewing and RustDesk

Use authorized staging sessions with opt-in test participants and a non-sensitive test window. Keep viewer and client evidence separate. If an option is missing, check online state, the console session/helper, flags, supported client, consent and whether another session is active.

### WIN-45 and WIN-46 — Live view, consent, indicator and stop

1. Open **Devices → Details** and click **Request Screen View**, then confirm. For the default consent test leave **Skip consent** unchecked. That checkbox is present for Windows Super Admins; testing it needs separately authorized staged access and still requires monitoring/indicator evidence.
2. On the lab VM choose **Allow** or **Deny** in the Windows consent prompt. For approval expect an active authorized viewer and visible sharing indicator on the VM. In separate cases decline, wait for timeout, and verify the dashboard reflects each outcome. The default consent window is 30 seconds, and frame cadence starts around 2 seconds subject to deployment settings.
3. With a harmless fixture on screen, compare the actual window with the viewer. Click **Stop Session** on the dashboard, then confirm; separately test stopping from the Windows sharing bar. Check **Reports → Screen Sessions** and **Consents**. Verify frames stop and no further authorized view remains. This is live viewing, not standalone screenshot capture or recording. If an approved live session does not stop, end it on both sides, disconnect the isolated fixture and escalate. [Request](../../../resources/views/admin/devices/show.blade.php#L106) · [Viewer](../../../resources/views/admin/screen-sessions/show.blade.php) · [Windows consent](../../../agent-node/screen_consent.ps1)

### WIN-48 and WIN-49 — Legacy and attended remote support

- **WIN-48, legacy.** On the Windows **Device Details** page use **Start Remote Support** when the device readiness allows it. On the VM read the request and select **Allow** or **Deny**. Use **Connect** if active and verify the separately authorized native RustDesk connection. While waiting use **Cancel** if needed, or use **End** for the active dashboard request and close RustDesk on both sides. Approval waiting defaults to 120 seconds for the legacy flow. Compare **Reports → Remote Control** and actual RustDesk status. The legacy report's device picker is labeled **All Android Devices** and does not list Windows rows as device options (GAP-21).
- **WIN-49, attended flow.** If enabled, on the Windows device page use **Remote Support setup and history**. The route is **/admin/devices/<record-id>/remote-support** on the authorized dashboard. With staging RustDesk installed and configured, enter the actual approved peer value in **RustDesk ID** and select **Save device ID**. Select **Start Remote Support**. On the VM review and approve or decline the native request. Use **Refresh status** and then **Continue to RustDesk** if offered. The dashboard handoff does not establish the native connection. When the entry exposes the control, enter **Controlling client’s RustDesk ID** and select **Check RustDesk connection**. Independently verify the live connection from both native clients. Use **Close dashboard request** and end native RustDesk access. Timing depends on request expiry and client action. If blocked, check server feature flags, peer status, client readiness and consent.
- For either flow use synthetic screen content. Record whether a user accepted, the dashboard status, native connection evidence and the final close outcome. Do not preserve client credentials or peer identifiers in screenshots. Rollback is closed sessions on both ends and restoring the original staging peer configuration.

[Legacy device controls](../../../resources/views/admin/devices/show.blade.php#L153) · [Attended support page](../../../resources/views/admin/devices/remote-support.blade.php) · [Windows prompt](../../../agent-node/remote_consent.ps1)

## Admin access, security and alerts

### WIN-50 — Sign-in, role, authenticator and audit

On staging open **/admin/login**, enter the approved account email/password, choose **Remember this device** only as authorized, and click **Sign In to Admin Portal**. If the account already has 2FA, the **Two-Factor Verification** page shows **Enter Authenticator Code**. Enter the current code privately and select **Verify**. Open the account menu → **Sign out** after the test. Account 2FA enrollment/removal endpoints are not exposed as a current profile menu in this checkout; ask the authorized staging owner to preconfigure the test account. Verify expected access and denial with separately provisioned accounts and **Audit Logs**. This is immediate server-side. If access is denied, verify role and account setup without recording credentials. Use the authorized test account recovery procedure. [Auth](../../../app/Http/Controllers/Admin/AuthController.php) · [Sign-in screen](../../../resources/views/admin/auth/login.blade.php) · [2FA](../../../resources/views/admin/auth/two-factor.blade.php)

### WIN-51 — Windows organization scope

Use **Website Management → Organization → Open** and compare available organizations with the staging membership of each approved admin account. Use test identities and authorized staged records only. Verify membership-scoped policy/device views and CSVs. Repeat with both roles on two synthetic organizations. Core **Devices**, command and shared reporting routes use the global Super Admin boundary (GAP-26). There is no core Windows tenant-scoping control. If records are unexpectedly exposed, stop testing, record redacted role/evidence and escalate. Restore staged membership and policy data through the authorized staging baseline; no Agent action is required for viewing. [Website dashboard](../../../resources/views/admin/website-management.blade.php#L6) · [Web routes](../../../routes/web.php#L40)

### WIN-52 and WIN-73 — Hardening indicators, tamper alerts and acknowledgement

1. Open **Devices → Details** and inspect **Tamper Protection** and **Extension Policy** where present. Review authorized Windows **Services**, installed setup state and recent Agent heartbeat independently. Hardening is installer/Agent configuration. There is no dashboard toggle to turn it on or off.
2. Open **Dashboard** and inspect security alerts, or **Reports → Tamper Alerts**. Select **Device**, **Alert Type** and **State** (All, Open, Acknowledged, Resolved) and click **Filter**. On an approved staged alert use **Acknowledge**. Use **Reset** to clear filters and **Export CSV** if allowed by the lab's evidence handling.
3. Verify the staged alert, acknowledgement and audit record agree. Acknowledgement updates the dashboard and does not itself repair a Windows condition. Native tamper generation requires a separately authorized test plan. If no alerts are present, use a known staged fixture rather than stopping or removing the Agent on your current machine. Restore staging snapshot if acknowledgement itself must be undone. No external alert-delivery control exists. [Dashboard alerts](../../../resources/views/admin/dashboard.blade.php) · [Tamper report](../../../resources/views/admin/reports/tamper-alerts.blade.php) · [Hardening source](../../../agent-node/installer/harden-windows-agent.ps1)

## Legacy browser policies and Website Management

Both paths can change policy for Chrome/Edge on a Windows device. Use only a dedicated VM, authorized test policy/employee, known safe URLs and saved browser/registry baseline. Record organization, target, selected policies, rule set and original browser state. Keep console access and a VM snapshot. Existing organization policies or a root-domain wildcard can affect more than the test. Avoid employee/zone/location/group/platform assignment tests until all contained devices are confirmed synthetic. Check native **chrome://policy** and **edge://policy** and ordinary visits to benign staging URLs. A saved profile or registry readback alone is insufficient.

### WIN-56 and WIN-57 — Legacy profile and withdrawal limits

1. Open **/admin/policies** → **Policy Profiles & Website Blocking**. Under **Create Policy Profile**, enter **Profile Name** QA Legacy Browser, choose **Platform → Windows (Chrome & Edge)**, add an approved domain such as blocked.qa.example.test in **Blocked URLs / Domains (one per line)**, and choose **Disable Incognito / InPrivate browsing** per the lab case. Leave **Allowed Android Browsers (package IDs)**, **Android Location (Opt-In)** and **Interval (s)** for Android. Click **Create Profile** after authorization.
2. On the new profile select its assignment dropdown → **Device**, enter the numeric staging record **Target ID** (for example 3 when that is the authorized record, not its DEV-… UID), then click **Assign**. Other choices are **Employee**, **Zone**, and **Location**.
3. Wait through the Agent heartbeat and policy-status reporting. Compare the profile's visible status, Windows Chrome and Edge policies, blocked test domain and private browsing behavior. The legacy writer can clear the URLBlocklist registry key and affect separately managed values (GAP-18). Do not run it alongside an existing enterprise policy on a shared machine.
4. The profile has **Delete**, which removes the profile. There is no safe Windows rollback or withdrawal action in this legacy view (GAP-19). Deleting the row is not evidence of native restoration. Use the approved VM/staging recovery snapshot after the test and verify browser state. Do not use this path for coverage where recovery cannot be guaranteed. [Legacy profile](../../../resources/views/admin/policies/index.blade.php) · [Windows writer](../../../agent-node/policy_manager.js)

### WIN-58 through WIN-61 — Publish, assign, verify, restore and check persistence

1. In the sidebar click **Website Management**. Choose **Organization** QA Lab and click **Open**. In devices section locate WIN-QA-01, optionally select **Group**, and select **Enroll in Website Management** or **Update group** if already bound. Group creation, if needed, is outside this screen. Confirm the target identity and binding before publishing.
2. Under **Policies**, enter **Policy name** QA Browser Test, set **Mode** (Unrestricted, Allowlist, or Blocklist), and **State → Enabled**. In **Website rules** enter one approved HTTPS rule per line, e.g. https://blocked.qa.example.test. Windows does not support exact-path policies. Use **Create policy** or **Publish next version** on the existing policy card.
3. In assignments choose the **Device · WIN-QA-01** row, select the policy and click **Save assignment**. Group and Platform rows exist. Use them only for a test fleet whose entire membership is approved. Expect dashboard assignment immediately, then Windows policy sync normally within about one minute under working connectivity.
4. **WIN-59.** Verify the expected block and allow using ordinary Chrome/Edge navigation to approved test sites and the native policy pages. An Allowlist can deny all other sites in scope. Keep recovery available before selecting it. Browsers outside the supported scope are not claimed.
5. **WIN-60.** Check the **Devices and compliance** state and **Download CSV** for the device, policy revision, scope and status. Windows compliance here is browser registry readback. **Decision → All / Allowed / Blocked**, **Filter observations**, and **Download access CSV** are available on the same page, but Windows managed browser decision observations are not implemented. Chrome extension history is independent (GAP-20).
6. **WIN-61.** With explicit network/reboot approval compare native enforcement before/after loss of connectivity and reboot. Reconnect, wait through a sync cycle and confirm the same or later intended revision. No registry edit on the working machine is needed.
7. To restore, use the prior policy assignment or choose **No assignment** and click **Save assignment**. For version rollback select the recorded item under **Version history** and use **Publish next version**. Verify the newly published revision and owned-value cleanup in native browser state, and compare with the recorded pre-test baseline. If sync or cleanup fails, stop and restore the lab VM and backup as approved. [Website controls](../../../resources/views/admin/website-management.blade.php) · [Windows sync](../../../agent-node/website_policy.js)

## Chrome activity and completed downloads

### WIN-63 through WIN-65 — Extension, reporting key and event verification

1. On **Devices → Details** open **Chrome Activity** for an enrolled Windows device with assigned employee. The heading currently says **Work Browser & Shared Downloads** and the visit tab is **Managed Work Browser History** (GAP-27). In **Reporting key setup** choose **Generate browser key** (or **Replace browser key** for an approved rotation test). Copy **Server URL**, **Device ID**, and **Browser key** privately. Do not capture the flashed key.
2. On the authorized Chrome work profile use the approved extension distribution or, for a separately approved lab extension install, open **chrome://extensions → Developer mode → Load unpacked**, then select the repository's **chrome-extension** directory. Open **Chrome activity reporting → Open setup**. Enter **Server URL**, **Device ID** and **Browser key**, select **Enable reporting**, and review and accept Chrome's permission request as the test user. Optional enforced install is the verified organization's approved Windows hardening policy path; there is no dashboard force-install button. Check **Extension Policy** where available and Chrome extension state.
3. Visit a harmless approved HTTPS test page and complete a small benign download in that authorized Chrome profile. Reopen **Chrome Activity**. Confirm the visit in the visit tab and completed download in **Downloads & Shared Folder**. Windows events come from **Browser Extension**, despite the shared Android-oriented names and source filters. Compare visit timestamp and sanitized host/path, filename and the actual browser Downloads page. First batch can take about one minute. Retry/reconnect and upload permissions can increase this.
4. Verify opt-in, rotation and revocation with synthetic events. Existing history may remain visible. Select **Stop reporting** in the extension or **Revoke browser key** in the dashboard. New uploads should cease; test a replacement key only with the same authorization and consenting user. Restore the original test profile or remove the extension through approved lab tooling. If no events appear, check correct work profile, enabled badge, consent, staging URL, Chrome permissions and whether the key has changed. Download blocking and Windows-wide browser activity are outside implemented scope. [Browser view](../../../resources/views/admin/devices/browser.blade.php) · [Extension guide](../../../chrome-extension/README.md) · [Extension setup controls](../../../chrome-extension/popup.html)

## Dashboard, reports and evidence

### WIN-68 — Dashboard, device filters and row actions

1. Click sidebar **Dashboard** to inspect the live summary and **Recent Device Activity**. Click **Devices** for **Device Inventory & Enrollment**.
2. Use **Search by device name, UID, or employee...** with WIN-QA-01. Choose **Windows 10/11** in the platform dropdown, then **Filter**. Use the visible status summary links for status-specific lists. Click **Reset** to clear selection. Use pagination when present.
3. On the matching row choose **Details**. Any quick remote-support actions follow the same prerequisites as the details screen. Verify name, UID, status and time against the Windows device or authorized fixture. With no matches, remove filters and check role, name and platform. Search and filtering are immediate on load. [Device list](../../../resources/views/admin/devices/index.blade.php) · [Dashboard](../../../resources/views/admin/dashboard.blade.php)

### WIN-69, WIN-70, WIN-71, WIN-72, WIN-73 and WIN-75 — Reports, CSV and pagination

Generate a benign staging event using the applicable sections first. On each page select the example test device or employee and actual test dates, then **Filter**. Open the CSV with an approved viewer and compare IDs, times, status and number of matching rows. **Reset** is shown only on the pages indicated below. To clear filters on date-range pages without Reset, reopen the base path. Pagination appears when enough matches exist. No generic sorting dropdown is shown on these report forms; verify default result order. A report view is server-side and reflects records already ingested. Wait for underlying Agent upload for native activity and refresh. Reports and exports do not issue any Windows actions.

| ID | Exact page | Fields/control names | Independent verification and current limitations |
|---|---|---|---|
| WIN-69 | **Reports → Login / Logout** | Device, Employee, Start Date, End Date, Filter, Reset, Export CSV | Compare actual Windows session transitions and associated timestamps to rows. |
| WIN-69 | **Reports → App Usage** | Device, Employee, Start Date, End Date, Filter, Reset, Export CSV | Compare recorded app focus and elapsed time. A closed segment may be delayed. |
| WIN-69 | **Reports → Online / Offline** | Device, Employee, Status, Start Date, End Date, Filter, Reset, Export CSV | Use Online and Offline against actual native network events and configured threshold. |
| WIN-69 | **/admin/reports/screen-time** → **Screen Time Report** | Device, Employee, From, To, Filter, Export CSV | Compare active foreground time with observation. It is not all display-on time on Windows. |
| WIN-70 | **/admin/reports/device-activity** → **Device-Wise Activity Report** | Device, From, To, Filter, Export CSV | Compare the staged foreground activity and device. Check event times against the Windows interaction. |
| WIN-70 | **/admin/reports/employee-activity** → **Employee-Wise Activity Report** | Employee, From, To, Filter, Export CSV | Compare previous/new ownership events with the authorized staging histories. |
| WIN-71 | **Reports → Command History** | Device, Employee, Status, Start Date, End Date, Filter, Reset, Export CSV | Status includes Pending, Sent, Success and Failed. Independently confirm the command effect. Restart/wipe and app results have their documented gaps. |
| WIN-71 | **Reports → Screen Sessions** | Device, Employee, Status, Start Date, End Date, Filter, Reset, Export CSV | Verify Waiting for approval, Viewing (Active), Denied, Ended, Expired and Failed with operator/VM evidence. |
| WIN-71 | **Reports → Consents** | Device, Employee, Consent Type, Filter, Reset, Export CSV | Match the actual test consent decisions and permitted revocation state. Do not include session identifiers with secrets. |
| WIN-72 | **Reports → Remote Control** | Device, Employee, Status, Start Date, End Date, Filter, Reset, Export CSV | Legacy remote history. Windows is absent from the Device selector (GAP-21). Try an authorized test employee/time filter and independently compare rows/CSV to the known Windows session. Do not infer coverage of the attended workflow from the legacy report. |
| WIN-73 | **Reports → Tamper Alerts** | Device, Alert Type, State, Filter, Reset, Export CSV, Acknowledge where present | Verify alarm state and audit against the approved simulated or native event. |
| WIN-75 | **Audit Logs** | User, Action, Start Date, End Date, Filter, Reset, Export CSV | Example Action: **Remote command completed** for the staged event. Inspect actor, target, timestamp and detail. An audit event proves recording and not independent OS execution. |

If results are empty, check page access, current app/employee scope, dates and displayed timezone, and whether the related event was actually uploaded. To distinguish stale results from a filtering problem, re-open the base page before applying one filter. Return to the base page or clear filters to restore the UI. Keep export copies private and remove lab-only artifacts under the agreed workflow. [Report controllers](../../../app/Http/Controllers/Admin/ReportController.php) · [Menu labels](../../../resources/views/components/layouts/admin.blade.php#L220) · [Audit filters](../../../resources/views/admin/audit-logs/index.blade.php#L22)

## Windows features without a manual test procedure

| ID | Feature | Current scope |
|---|---|---|
| WIN-21 | CPU utilization and core telemetry | Dashboard has no Windows CPU utilization/core telemetry. Measuring Agent resource use on the VM is a separate test. |
| WIN-24 | On-demand and post-change inventory refresh | No Windows Refresh Inventory button or event-triggered app inventory refresh. Use the scheduled scan. |
| WIN-26 | All running processes and process control | Foreground application tracking exists. No full process list or remote process control. |
| WIN-29 | Location tracking from Windows | Physical placement exists. No native Windows location tracking workflow. |
| WIN-36 | Standalone shutdown | Restart exists. No standalone shutdown command. |
| WIN-38 | Arbitrary shell command runner | Only named, allowed command types exist. No arbitrary shell runner. |
| WIN-44 | App block/unblock, executable allowlist/blocklist | No Windows app block/unblock or executable allowlist/blocklist. |
| WIN-47 | Standalone screenshot command and recording | Consent-based live view exists. No standalone screenshot/recording workflow. |
| WIN-53 | USB and removable media controls | No USB/removable media restriction workflow. |
| WIN-54 | Settings, Control Panel, Task Manager, shell controls | No Windows Settings, Control Panel, Task Manager or shell restriction workflow. |
| WIN-55 | OS password, screen-lock policy, Windows Update and kiosk | No OS password, screen-lock policy, Windows Update or Windows kiosk workflow. Agent overlay is separate. |
| WIN-62 | Other browsers and system-wide URL enforcement | Registry integration targets supported Chrome and Edge. No system-wide/other-browser enforcement workflow. |
| WIN-66 | Managed browser access observation on Windows | Windows registry compliance and optional extension events exist. Windows managed access-decision observations do not. |
| WIN-67 | Download prevention and file transfer control | Completed Chrome downloads can be reported. No file-transfer or download prevention. |
| WIN-74 | External alert delivery and standalone Windows compliance | Dashboard alerts and website compliance exist. No external alert delivery or standalone Windows-wide compliance. |

## Numbered feature checklist

1. **WIN-01** Installer and bundled runtime
2. **WIN-02** Local setup server and console fallback
3. **WIN-03** Ticket issuance, expiry and single use
4. **WIN-04** Hardware identity and duplicate prevention
5. **WIN-05** Bearer token scope, credential storage and rotation
6. **WIN-06** Revocation, 401 recovery and administrator re-enrollment
7. **WIN-07** Reset enrollment and uninstall acknowledgement
8. **WIN-08** Uninstall notice and revocation
9. **WIN-09** LocalSystem automatic service and restart watchdog
10. **WIN-10** Single-instance protection and legacy migration
11. **WIN-11** DPAPI and file permissions
12. **WIN-12** Interactive helper IPC, session switching and tray
13. **WIN-13** Crash recovery and duplicate process detection
14. **WIN-14** Upgrade preserves identity and removes old startup paths
15. **WIN-15** CPU, RAM and disk overhead and long-run stability (partial)
16. **WIN-16** Client log rotation and queue backlog
17. **WIN-17** Heartbeat, status polling and runtime interval
18. **WIN-18** Offline transitions and reconnect
19. **WIN-19** Approved management server URL migration
20. **WIN-20** Hardware model, serial and OS version
21. **WIN-22** RAM, disk and battery telemetry
22. **WIN-23** Installed software and scheduled inventory
23. **WIN-25** Foreground app and window metadata
24. **WIN-27** App duration, idle gating and active screen time
25. **WIN-28** Local logon, logoff, lock and unlock activity
26. **WIN-30** Employee creation, status and assignment
27. **WIN-31** Asset codes and reassignment with historical attribution
28. **WIN-32** Zones, locations and device placement
29. **WIN-33** Remote lock overlay and online unlock
30. **WIN-34** Offline grace, offline code and event reconciliation
31. **WIN-35** Remote restart (partial)
32. **WIN-37** WMI remote wipe / factory reset (partial)
33. **WIN-39** Queue, expiry, pending delivery, result reporting
34. **WIN-40** Managed installer catalog and archive
35. **WIN-41** Remote EXE/MSI install with SHA-256 and Authenticode
36. **WIN-42** Remote MSI/winget uninstall and Agent package protection
37. **WIN-43** Managed update, version verification and app compliance (partial)
38. **WIN-45** Consent-gated live screen view, deny, stop and expiry
39. **WIN-46** Screen-sharing indicator and frame retention lifecycle
40. **WIN-48** Legacy direct-host RustDesk session
41. **WIN-49** RustDesk invitation, peer, consent and native verification
42. **WIN-50** Admin authentication, role gate, 2FA and audit
43. **WIN-51** Windows policy membership and device organization scope (partial)
44. **WIN-52** Tamper alerts, acknowledgement and service hardening
45. **WIN-56** Legacy Chrome/Edge URL block and private-mode controls
46. **WIN-57** Legacy policy withdrawal, rollback and ownership (partial)
47. **WIN-58** Organization policy publication and binding
48. **WIN-59** Chrome/Edge URL allow/block, controlled approved-only
49. **WIN-60** Policy readback, compliance, CSV and cleanup
50. **WIN-61** Policy persistence through cache, restart and offline cycle
51. **WIN-63** Chrome extension install and optional forcing policy
52. **WIN-64** Per-device reporting token, revision and revocation
53. **WIN-65** Chrome visits, redaction, retry queue and completed download events
54. **WIN-68** Dashboard status and device search/filters
55. **WIN-69** Login/logout, app usage, online/offline and active time
56. **WIN-70** Device and employee activity, placement context
57. **WIN-71** Commands, screen sessions and consent history
58. **WIN-72** Legacy Windows remote-session report/export (partial)
59. **WIN-73** Tamper and security alerts, audit list
60. **WIN-75** Filtering, sorting, pagination and CSVs
