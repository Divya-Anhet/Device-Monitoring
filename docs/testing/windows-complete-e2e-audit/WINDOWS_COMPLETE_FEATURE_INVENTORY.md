# Windows complete feature inventory

Audit baseline is `Yash-dm` at `e620883f` with the pre-existing GAP-15 working-tree changes. Repository references below are relative to this report. Fixture results apply to the inspected checkout.

The inventory groups related controls that share a workflow. Counts use the feature IDs in the matrix. Windows inventory comes from Laravel routes and models, Blade pages, the Node Agent, PowerShell, the installer, C# service and Chrome extension. Android enterprise controls were checked for platform gates. The current front end primarily uses shared Blade templates.

| Key | Dashboard, Laravel and persistence trace |
|---|---|
| Admin web routes | [routes/web.php](../../../routes/web.php#L30) → Auth, Employee, Placement and Device controllers → users, employees, zones, locations and audit logs |
| Device/Dashboard | [routes/web.php](../../../routes/web.php#L40) → Dashboard and Device controllers → devices, installed apps, device commands, activity and connection history |
| Device API | [routes/api.php](../../../routes/api.php#L24) → [DeviceEnrollmentController](../../../app/Http/Controllers/Api/DeviceEnrollmentController.php#L42) and device token middleware → devices, applications, activities, connection/policy histories, alerts and consent |
| Command lifecycle | [DeviceCommandController](../../../app/Http/Controllers/Admin/DeviceCommandController.php#L23) → device commands → agent heartbeat and authenticated result → command history and audit |
| Managed Apps | [routes/web.php](../../../routes/web.php#L115) → ManagedAppController/catalog, DeviceCommandController/device command → Agent verification/installer → command result |
| Screen/Remote Support | [routes/web.php](../../../routes/web.php#L85) and [routes/api.php](../../../routes/api.php#L55) → screen/remote controllers → session, consent, audit and latest-frame storage |
| Website Policy | [routes/web.php](../../../routes/web.php#L43) → Admin WebsitePolicyController → WebsitePolicyState and organization membership/assignment/revision tables → [device sync](../../../app/Http/Controllers/Api/WebsitePolicyController.php#L14) and compliance |
| Policy Profiles | [routes/web.php](../../../routes/web.php#L146) → PolicyProfileController → profiles and assignments → heartbeat and policy-status → dashboard history |
| Browser Activity | [routes/web.php](../../../routes/web.php#L91) and [routes/api.php](../../../routes/api.php#L31) → device extension key and browser events → DeviceBrowserController reports |
| Reports | [ReportController](../../../app/Http/Controllers/Admin/ReportController.php) and [audit route](../../../routes/web.php#L170) → activity, alerts, sessions, consents, commands, and audit models → HTML and applicable CSV |

- **WIN-01** Installer and bundled runtime (Implemented). UI Devices → Provision. Laravel trace → Admin web routes. Windows source → DeviceAgent.iss, build-installer.ps1.
- **WIN-02** Local setup server and console fallback (Implemented). UI Provision code. Laravel trace → Device API. Windows source → agent.js, setup_server.js, server_config.js.
- **WIN-03** Ticket issuance, expiry and single use (Implemented). UI Devices → Provision. Laravel trace → Device API. Windows source → api.js, setup_server.js.
- **WIN-04** Hardware identity and duplicate prevention (Implemented). UI Devices. Laravel trace → Device API. Windows source → sysinfo.js, api.js.
- **WIN-05** Bearer token scope, credential storage and rotation (Implemented). UI Devices → access lifecycle. Laravel trace → Device API. Windows source → secret_store.js, DeviceAgentService.cs, api.js.
- **WIN-06** Revocation, 401 recovery and administrator re-enrollment (Implemented). UI Device detail. Laravel trace → Device API. Windows source → agent.js, test_401_service_runtime.js.
- **WIN-07** Reset enrollment and uninstall acknowledgement (Implemented). UI Device detail. Laravel trace → Device/Dashboard. Windows source → agent.js, DeviceAgent.iss.
- **WIN-08** Uninstall notice and revocation (Implemented). UI Device detail. Laravel trace → Device API. Windows source → DeviceAgent.iss, api.js.
- **WIN-09** LocalSystem automatic service and restart watchdog (Implemented). UI Device online indicator. Laravel trace → Device/Dashboard. Windows source → DeviceAgent.iss, DeviceAgentService.cs.
- **WIN-10** Single-instance protection and legacy migration (Implemented). UI —. Windows source → single_instance.js, migrate-legacy-agent.ps1.
- **WIN-11** DPAPI and file permissions (Implemented). UI —. Windows source → secret_store.js, DeviceAgentService.cs.
- **WIN-12** Interactive helper IPC, session switching and tray (Implemented). UI Device detail capabilities. Laravel trace → Device/Dashboard. Windows source → ipc_bridge.js, session_helper_agent.js, tray_icon.ps1.
- **WIN-13** Crash recovery and duplicate process detection (Implemented). UI Device online indicator. Laravel trace → Device/Dashboard. Windows source → DeviceAgentService.cs, single_instance.js.
- **WIN-14** Upgrade preserves identity and removes old startup paths (Implemented). UI —. Windows source → DeviceAgent.iss, migrate-legacy-agent.ps1.
- **WIN-15** CPU, RAM and disk overhead and long-run stability (Partially implemented). UI —. Windows source → agent.js, logger.js.
- **WIN-16** Client log rotation and queue backlog (Implemented). UI —. Windows source → logger.js, queue.js, activity_uploader.js.
- **WIN-17** Heartbeat, status polling and runtime interval (Implemented). UI Dashboard and device detail. Laravel trace → Device API. Windows source → api.js, agent.js.
- **WIN-18** Offline transitions and reconnect (Implemented). UI Dashboard, Devices, Online/Offline. Laravel trace → Device API. Windows source → agent.js, api.js.
- **WIN-19** Approved management server URL migration (Implemented). UI Device detail command. Laravel trace → Command lifecycle. Windows source → server_config.js, commands.js.
- **WIN-20** Hardware model, serial and OS version (Implemented). UI Device detail. Laravel trace → Device API. Windows source → sysinfo.js.
- **WIN-21** CPU utilization and core telemetry (Not implemented). UI —.
- **WIN-22** RAM, disk and battery telemetry (Implemented). UI Device detail. Laravel trace → Device API. Windows source → sysinfo.js.
- **WIN-23** Installed software and scheduled inventory (Implemented). UI Device detail → Apps. Laravel trace → Device API. Windows source → app_scanner.js, get_installed_apps.ps1.
- **WIN-24** On-demand and post-change inventory refresh (Not implemented). UI —.
- **WIN-25** Foreground app and window metadata (Implemented). UI Dashboard and Device activity. Laravel trace → Device API. Windows source → window_tracker.js, session_helper_agent.js.
- **WIN-26** All running processes and process control (Not implemented). UI —.
- **WIN-27** App duration, idle gating and active screen time (Implemented). UI Reports → App Usage, Screen Time. Laravel trace → Device API. Windows source → window_tracker.js, activity_helper.js.
- **WIN-28** Local logon, logoff, lock and unlock activity (Implemented). UI Reports → Login/Logout. Laravel trace → Device API. Windows source → session_monitor.js, session_helper_agent.js.
- **WIN-29** Location tracking from Windows (Not implemented). UI Shared location UI. Laravel trace → Device API.
- **WIN-30** Employee creation, status and assignment (Implemented). UI Employees; Device detail. Laravel trace → Admin web routes.
- **WIN-31** Asset codes and reassignment with historical attribution (Implemented). UI Device detail. Laravel trace → Admin web routes.
- **WIN-32** Zones, locations and device placement (Implemented). UI Master data; Device detail. Laravel trace → Admin web routes.
- **WIN-33** Remote lock overlay and online unlock (Implemented). UI Device detail → Actions. Laravel trace → Command lifecycle. Windows source → commands.js, lock_manager.js, lock_overlay.ps1.
- **WIN-34** Offline grace, offline code and event reconciliation (Implemented). UI Device detail → Offline Unlock. Laravel trace → Command lifecycle. Windows source → lock_manager.js, offline_unlock_crypto.js, offline_unlock_queue.js.
- **WIN-35** Remote restart (Partially implemented). UI Device detail → Restart. Laravel trace → Command lifecycle. Windows source → commands.js.
- **WIN-36** Standalone shutdown (Not implemented). UI —.
- **WIN-37** WMI remote wipe / factory reset (Partially implemented). UI Device detail if enabled. Laravel trace → Command lifecycle. Windows source → commands.js.
- **WIN-38** Arbitrary shell command runner (Not implemented). UI —.
- **WIN-39** Queue, expiry, pending delivery, result reporting (Implemented). UI Device detail; Command History. Laravel trace → Command lifecycle. Windows source → commands.js, api.js.
- **WIN-40** Managed installer catalog and archive (Implemented). UI Managed Applications. Laravel trace → Managed Apps.
- **WIN-41** Remote EXE/MSI install with SHA-256 and Authenticode (Implemented). UI Device detail → Actions. Laravel trace → Managed Apps. Windows source → app_deployer.js, commands.js.
- **WIN-42** Remote MSI/winget uninstall and Agent package protection (Implemented). UI Device detail → Actions. Laravel trace → Managed Apps. Windows source → app_deployer.js, commands.js.
- **WIN-43** Managed update, version verification and app compliance (Partially implemented). UI Install newer catalog package where appropriate. Laravel trace → Managed Apps. Windows source → app_deployer.js.
- **WIN-44** App block/unblock, executable allowlist/blocklist (Not implemented). UI —.
- **WIN-45** Consent-gated live screen view, deny, stop and expiry (Implemented). UI Device detail → Screen View. Laravel trace → Screen/Remote Support. Windows source → screen_manager.js, screen_capture.ps1.
- **WIN-46** Screen-sharing indicator and frame retention lifecycle (Implemented). UI Screen viewer. Laravel trace → Screen/Remote Support. Windows source → screen_indicator.ps1, screen_manager.js.
- **WIN-47** Standalone screenshot command and recording (Not implemented). UI —.
- **WIN-48** Legacy direct-host RustDesk session (Implemented). UI Legacy device endpoints and history. Laravel trace → Screen/Remote Support. Windows source → rustdesk_manager.js, remote_consent.ps1, remote_banner.ps1.
- **WIN-49** RustDesk invitation, peer, consent and native verification (Implemented). UI Device detail → Remote Support. Laravel trace → Screen/Remote Support. Windows source → remote_support.js, session_helper_agent.js.
- **WIN-50** Admin authentication, role gate, 2FA and audit (Implemented). UI Admin sign-in and account. Laravel trace → Admin web routes.
- **WIN-51** Windows policy membership and device organization scope (Partially implemented). UI Website Management; core Devices. Laravel trace → Website Policy. Windows source → api.js, website_policy.js.
- **WIN-52** Tamper alerts, acknowledgement and service hardening (Implemented). UI Device detail; Tamper Alerts. Laravel trace → Device API. Windows source → DeviceAgent.iss, harden-windows-agent.ps1.
- **WIN-53** USB and removable media controls (Not implemented). UI —.
- **WIN-54** Settings, Control Panel, Task Manager, shell controls (Not implemented). UI —.
- **WIN-55** OS password, screen-lock policy, Windows Update and kiosk (Not implemented). UI —.
- **WIN-56** Legacy Chrome/Edge URL block and private-mode controls (Implemented). UI Policy Profiles. Laravel trace → Policy Profiles. Windows source → policy_manager.js.
- **WIN-57** Legacy policy withdrawal, rollback and ownership (Partially implemented). UI Policy Profiles. Laravel trace → Policy Profiles. Windows source → policy_manager.js, agent.js.
- **WIN-58** Organization policy publication and binding (Implemented). UI Website Management. Laravel trace → Website Policy. Windows source → website_policy.js.
- **WIN-59** Chrome/Edge URL allow/block, controlled approved-only (Implemented). UI Website Management. Laravel trace → Website Policy. Windows source → website_policy.js, website_policy_registry.js.
- **WIN-60** Policy readback, compliance, CSV and cleanup (Implemented). UI Website Management. Laravel trace → Website Policy. Windows source → website_policy_registry.js.
- **WIN-61** Policy persistence through cache, restart and offline cycle (Implemented). UI Website Management. Laravel trace → Website Policy. Windows source → website_policy.js.
- **WIN-62** Other browsers and system-wide URL enforcement (Not implemented). UI —.
- **WIN-63** Chrome extension install and optional forcing policy (Implemented). UI Device detail → Browser Activity. Laravel trace → Browser Activity. Windows source → browser-extension, harden-windows-agent.ps1.
- **WIN-64** Per-device reporting token, revision and revocation (Implemented). UI Device detail → Browser Activity. Laravel trace → Browser Activity. Windows source → browser-extension, api.js.
- **WIN-65** Chrome visits, redaction, retry queue and completed download events (Implemented). UI Device detail → Browser Activity. Laravel trace → Browser Activity. Windows source → browser-extension.
- **WIN-66** Managed browser access observation on Windows (Not implemented). UI Website Management shared report. Laravel trace → Website Policy.
- **WIN-67** Download prevention and file transfer control (Not implemented). UI —.
- **WIN-68** Dashboard status and device search/filters (Implemented). UI Dashboard; Devices. Laravel trace → Device/Dashboard. Windows source → agent.js (data source).
- **WIN-69** Login/logout, app usage, online/offline and active time (Implemented). UI Reports menu. Laravel trace → Reports. Windows source → session_monitor.js, window_tracker.js.
- **WIN-70** Device and employee activity, placement context (Implemented). UI Reports menu. Laravel trace → Reports. Windows source → window_tracker.js.
- **WIN-71** Commands, screen sessions and consent history (Implemented). UI Reports menu. Laravel trace → Reports. Windows source → commands.js, screen_manager.js.
- **WIN-72** Legacy Windows remote-session report/export (Partially implemented). UI Reports → Remote Sessions. Laravel trace → Reports. Windows source → rustdesk_manager.js.
- **WIN-73** Tamper and security alerts, audit list (Implemented). UI Reports; Audit Logs. Laravel trace → Reports. Windows source → DeviceAgent.iss, agent.js.
- **WIN-74** External alert delivery and standalone Windows compliance (Not implemented). UI Website-only compliance; dashboard alerts. Laravel trace → Reports.
- **WIN-75** Filtering, sorting, pagination and CSVs (Implemented). UI Device lists and reports. Laravel trace → Reports.

## Platform boundaries

Inno Setup bundles the Windows runtime. The service runs as LocalSystem and activates an interactive helper for session work. The installer is configured for x64-compatible Windows and requires administrator privileges. The actual edition/build matrix, RDP/RustDesk compatibility, winget under LocalSystem, and WMI wipe eligibility require target verification. Registry policy readback is available for supported Chrome and Edge channels. The extension activity stream is Chrome-scoped and reports completed downloads when enabled.

Windows application usage is elapsed foreground activity clipped to report windows. Screen Time reports active foreground time on Windows. Registry application inventory covers uninstall entries and its visibility depends on execution context. The Windows lock command is implemented with the Agent's overlay and recovery workflow. Wipe uses a Windows MDM WMI class and is disabled by default. Native video capture, policy persistence, service hardening and installer signing have separate acceptance checks.

See the [verification matrix](WINDOWS_FEATURE_VERIFICATION_MATRIX.md) for evidence and the [native checklist](WINDOWS_END_TO_END_TEST_REPORT.md) for per-module verification.
