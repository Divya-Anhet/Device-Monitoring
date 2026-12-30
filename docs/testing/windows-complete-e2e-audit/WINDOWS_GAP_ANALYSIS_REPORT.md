# Windows gap analysis

Audit baseline is `Yash-dm` at `e620883f` with the pre-existing GAP-15 working-tree changes. Repository references below are relative to this report. Fixture results apply to the inspected checkout.

Reproduction steps below are for the disposable test environment. **Source-confirmed** means the relevant path was observed in the current checkout. The native effect remains unverified wherever a Windows test is needed.

| Gap | Severity | Status | Release impact |
|---|---|---|---|
| GAP-16 Restart result precedes restart | High | Source-confirmed | Blocks reliable remote restart |
| GAP-17 Wipe result precedes wipe | Critical | Source and mock controller flow | Keep Windows wipe disabled |
| GAP-18 Legacy URL rules write at registry-key scope | High | Source-confirmed | Blocks use alongside separately managed browser rules |
| GAP-19 Legacy policy has no removal or rollback execution path | High | Source-confirmed | Blocks a reliable legacy policy removal claim |
| GAP-20 Browser coverage and Windows access observations | Medium | Scope confirmed | Blocks broader coverage claims |
| GAP-21 Windows device absent from Remote Sessions device selector | Medium | Source-confirmed | Blocks complete historical reporting |
| GAP-22 Windows inventory refresh is scheduled only | Medium | Source-confirmed | Delays deployment reconciliation |
| GAP-23 App operation status lacks identity readback | High | Source and installer mocks | Blocks verified install/uninstall/update claims |
| GAP-24 Windows CPU utilization absent | Low | Scope confirmed | Blocks CPU telemetry claim |
| GAP-25 Requested Windows hardening and control features absent | Medium | Scope confirmed | Blocks claims for those controls |
| GAP-26 Core Windows device routes use a global admin boundary | High | Scope confirmed | Blocks tenant-isolation claims for core Windows workflows |
| GAP-27 Chrome activity report uses Android-oriented labels | Low | Confirmed in Chromium and source | Documentation and UI clarity |

### GAP-16

In N5, schedule a restart on a disposable VM and record the dashboard completion timestamp, Windows restart event and next boot time. The Agent posts success before invoking Windows restart and the API maps successes into completed command state. A restart failure can therefore leave a misleading outcome once the result has become final. Add an initiated state and post-boot correlation, and exercise failed invocation, lost response, replay and cancellation. [Agent command](../../../agent-node/commands.js#L154) · [API result](../../../app/Http/Controllers/Api/DeviceEnrollmentController.php#L839)

### GAP-17

The feature is opt-in and capability-gated. Within the mock, inspect the order of the successful result and wipe adapter call. The dashboard can show success before execution. On a specifically approved sacrificial VM, test support detection and clear distinction between accepted initiation and verified completion. Recover with a VM checkpoint and staging database snapshot. Retain policy, TTL, model/capability and confirmation gates. [Agent command](../../../agent-node/commands.js#L168) · [Fixture](../../../agent-node/test_wipe_and_app_deploy.js) · [Server feature flag](../../../config/monitoring.php#L22)

### GAP-18

Use the recording registry adapter in the legacy policy mock and check the scope of its operations. The Agent plans Chrome and Edge URLBlocklist key deletion before rebuilding it. A failed write can leave a partial policy, and an unmanaged value in that key has no ownership tracking. Use owned-value reconciliation and test external-rule preservation, failure recovery and coexistence with Website Management. Windows registry validation is blocked. [Legacy policy](../../../agent-node/policy_manager.js#L11) · [Website registry adapter](../../../agent-node/website_policy_registry.js)

### GAP-19

In N8, apply a legacy profile on an approved VM, withdraw the profile and capture the resulting heartbeat and registry state. The controller deletes the profile and the Agent handles policy application when heartbeat contains a policy. No legacy neutral payload or explicit revision rollback endpoint was found. Define clear semantics for withdrawal and prior revision application, with assigned, removed, offline and restarted-device tests. Managed Website Policy has its own assignment and cleanup path. [Profile deletion](../../../app/Http/Controllers/Admin/PolicyProfileController.php#L126) · [Heartbeat handler](../../../agent-node/agent.js#L929) · [Legacy routes](../../../routes/web.php#L146)

### GAP-20

Publish a benign scoped staging rule and inspect Chrome and Edge managed policy pages in N8. The Windows registry adapter targets those browser policy providers. Website Management's access observation integration is distinct from the optional Chrome telemetry extension, which reports visits and completed downloads. Record support boundaries in UI and release notes, test the supported browser matrix and avoid system-wide or unified Windows access reporting claims. [Windows adapter](../../../agent-node/website_policy_registry.js) · [Website sync](../../../app/Http/Controllers/Api/WebsitePolicyController.php) · [Browser activity routes](../../../routes/api.php#L31)

### GAP-21

With synthetic Windows legacy remote-session history, open Reports → Remote Sessions and compare the result to the session lifecycle API history. The device selector lists Android devices only. The report query itself has no Windows platform exclusion, so the unfiltered list may include Windows rows. Include relevant Windows devices in the selector or clarify the separate history surfaces, then test filter and CSV parity. Browser screenshot, when available, proves the page rendered. [Report](../../../app/Http/Controllers/Admin/ReportController.php#L363) · [Device detail](../../../app/Http/Controllers/Admin/DeviceController.php#L316) · [Legacy session test](../../../tests/Feature/RemoteSessionTest.php#L70)

### GAP-22

In N4/N6, compare installed-app dashboard data immediately after an authorized test install/removal and after the next periodic scan. The scanner runs after five seconds and every 30 minutes and only reports a non-empty scan. The Windows command handler does not refresh inventory after application actions. Design refresh with genuine scan time and distinguish successful empty scans from failures. Test install, uninstall, reconnect, stale display and transient scan failure. [Scanner](../../../agent-node/app_scanner.js#L49) · [Install and uninstall handlers](../../../agent-node/commands.js#L193)

### GAP-23

In N6, compare the dashboard outcome with the installed product identity and version after approved install/uninstall. The code verifies SHA-256 and Authenticode before installation, then uses installer or uninstaller completion as success. It has no dedicated Windows upgrade lifecycle or installation identity/version readback. Add verified reconciliation and test success with the correct version, no product change, downgrade, reboot-required status, and SYSTEM-context winget availability. [Deployment verification](../../../agent-node/app_deployer.js#L99) · [Uninstall paths](../../../agent-node/app_deployer.js#L78) · [Command result](../../../agent-node/commands.js#L193)

### GAP-24

Inspect a Windows heartbeat fixture and Device detail. The Agent reads system model, OS, RAM, disk and battery and has no CPU usage sample or dashboard contract. If required, add explicit units, sample intervals and tests. [System telemetry](../../../agent-node/sysinfo.js#L51)

### GAP-25

Compare the requested Windows management controls with the command schema, editable profile settings and Agent handlers. Standalone shutdown, arbitrary shell, process enumeration/control, executable restrictions, removable media controls, Settings/Control Panel/Task Manager restrictions, password enforcement, Windows Update, kiosk, Windows location reporting, standalone screenshot/recording, download prevention and external alert delivery have no complete Windows implementation. Treat individual features as separate scope decisions. Add version/edition authorization, recovery and per-feature regressions before any new claim. [Device command request](../../../app/Http/Requests/Admin/IssueDeviceCommandRequest.php) · [Profile settings](../../../app/Http/Controllers/Admin/PolicyProfileController.php#L144) · [Agent commands](../../../agent-node/commands.js)

### GAP-26

Core Windows operations are routed through the shared super-admin middleware. Website Management exercises its own organization boundary on enrolled Windows devices. Enterprise tenant isolation for core devices, commands, reports and asset actions needs a documented authorization model and target-scoped regression coverage before a tenant-isolated release. [Admin routes](../../../routes/web.php#L40) · [Admin middleware](../../../app/Http/Middleware/EnsureIsSuperAdmin.php#L14) · [Website isolation tests](../../../tests/Feature/WebsiteManagementTest.php#L95)

### GAP-27

Open Chrome Activity from a Windows fixture's Device Details. The page title reads Work Browser & Shared Downloads and the primary tab is labeled Managed Work Browser History even though the Windows source is the Chrome extension. The shared template uses Android-oriented tab labels outside the platform conditional. Use source-appropriate Windows titles and labels and add a dashboard assertion for both platforms. The reporting-key controls already have Windows-specific setup instructions. [Windows device link](../../../resources/views/admin/devices/show.blade.php#L782) · [Shared browser view](../../../resources/views/admin/devices/browser.blade.php#L1) · [Chromium proof](screenshots/21-browser-activity.png)
