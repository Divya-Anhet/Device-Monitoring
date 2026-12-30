# Windows end-to-end test and native acceptance

Baseline `Yash-dm` at `e620883f` plus the existing GAP-15 working-tree edits. The audit ran in-memory Laravel tests, the Windows Agent fixture scripts and a Chromium browser against a fresh loopback Laravel/SQLite instance. Chromium used synthetic inventory and activity with ephemeral test credentials. No actual Windows Agent was enrolled in the browser lab.

The [screenshot index](WINDOWS_REGRESSION_TEST_RESULTS.md#chromium-and-api-fixture-evidence) documents browser coverage. The [command fixture](WINDOWS_REGRESSION_TEST_RESULTS.md#synthetic-command-lifecycle) connects the admin route, queue, heartbeat delivery, authenticated result, dashboard and audit using a synthetic response.

The full chain requires observation of dashboard action, Laravel route and validation, data write, authenticated Agent receipt, independent OS state, result, dashboard readback and the relevant audit event. Some passive telemetry flows have no per-heartbeat audit event. Use the server's record and dashboard timestamp with independent OS proof in those cases. Browser page screenshots show only the displayed result. Tests that simulate a privileged adapter remain PARTIAL overall. Native execution count is **0**.

## Native test prerequisites

- Obtain explicit authorization for an isolated x64 Windows VM or device. Record supported versions/editions and browser versions. Set up a staging Laravel API, disposable database, synthetic admin/user accounts and organization, approved signed Agent builds, previous installer, trusted staging HTTPS and disposable applications. Use dedicated, non-production RustDesk infrastructure for support tests.
- Record a VM checkpoint and a staging database backup before each disruptive group. Verify access to the out-of-band VM console and an authorized local administrator. Verify the recovery script from the same signed package and record the restore procedure. Confirm that approved recovery credentials are stored out of band. Create a separate sacrificial checkpoint for wipe.
- Capture one device-side screenshot and one dashboard-side screenshot for each independently verified feature, with boot or event times for asynchronous cases. Photograph or capture the VM console for operations that blank the display. Attach sanitized correlated API and audit evidence. Remove bearer tokens, passwords, enrollment and recovery codes, peer credentials, private keys, personally identifying window titles and certificate private data from captures.
- Across IDs run negative and repeat cases as applicable. Use missing/invalid input, role and tenant denials, non-targeted device reads, expired/duplicate commands and late results, network loss before and after execution, service crash/restart, logged-on and signed-out sessions, standard user versus administrator, offline expiry, reboots, version/edition differences and previous-version compatibility. Capture expected and observed state for each. Roll back after every restrictive or failed scenario.

## N1

**Installer and enrollment.** On a checkpointed VM, verify installer signer and hash, install as admin, issue a disposable Windows ticket in Devices → Provision, enroll through local setup, verify dashboard enrollment, identity and token consumption. Test duplicate hardware, expired and consumed ticket, incorrect platform, revoked credentials, approved admin-only re-enrollment, asset preservation and approved Agent removal. Verify the correct status after uninstall and after offline uninstall reconciliation. Capture installer, setup success, dashboard status and audit screens without credentials. Restore the checkpoint and revoke staging-only credentials after the group.

## N2

**Service, security and reliability.** Inspect SCM service identity/start mode, watchdog task, privileges, file protections, single process and per-user helper. Confirm boot-before-logon heartbeats, login/logoff/switch/Fast User Switching and recovery after a deliberate crash. Compare previous-installer upgrade for service/legacy startup deduplication and unchanged identity. Record CPU/RAM, disk growth and log rotation with idle, activity and network failure over a representative soak. Exercise Agent-removal alerts as approved. Use the staging console and restore the checkpoint if service, registry, ACL or access fails. Capture SCM/Task Scheduler, Performance Monitor, Windows timestamps and dashboard evidence.

## N3

**Connectivity.** Record online heartbeat, polling interval changes and authenticated status. Disconnect VM network through its console, wait through thresholds, verify offline timestamp and stale data display, reconnect and reconcile. Test management URL migration only between authorized staging hosts, and restore the previous configured staging URL via the approved recovery channel or checkpoint. Capture OS network state and dashboard before, during and after disruption.

## N4

**Monitoring.** Compare reported OS/model, RAM, storage and battery with Windows tools. Use physical test hardware for meaningful battery states if the VM lacks a battery. Compare installed machine and user apps with Apps & Features, capture initial and periodic inventory, install/remove approved fixtures in N6, and verify behavior on an empty or failed scan. Exercise app focus changes, idle, lock, logoff and concurrent sessions. Compare actual time windows with activity, usage and active screen time. Restore test-only apps and account state.

## N5

**Command execution.** With console recovery verified, issue one approved lock/unlock at a time and observe overlay visibility, session input and dashboard state. Exercise offline grace and legitimate staged emergency recovery. Correlate restart with boot time and Windows System log. Test expiry, duplicates, offline queue, interrupted result delivery and reconnect. Wipe requires separate authorization, a sacrificial checkpoint and a supported WMI environment. Preserve wipe disabled in all other cases. Restore console access, checkpoint and staging command/device records after the group.

## N6

**Applications.** Seed a catalog with benign signed MSI and EXE and approved uninstall identity. Compare installer checksum/signer then observe use, version and inventory after install, update-by-install and uninstall. Exercise genuine failure, bad hash, missing signer, protected Agent identity, interrupted download, reboot-required and winget availability under SYSTEM. Capture Windows product registration and dashboard command/history per operation. Restore prior application or checkpoint.

## N7

**Screen and remote support.** With consent from the test operator, exercise deny, approve, time-out, explicit stop, lock and disconnect. Independently verify indicator, only current authorized image, frame expiry, and no capture after consent termination. Exercise legacy and invitation-based RustDesk separately where enabled, including approved peer/handoff and actual connection. Capture two sanitized views for the same session. Stop both ends, revoke staging consent and close remote access. Restore the checkpoint if the overlay or helper stays active.

## N8

**Browser and policies.** Save original Chrome/Edge managed policy state. On approved staging domain fixtures, test groups/devices, trusted publish, allow/block, private mode, managed policy readback, opt-in telemetry and completed download reporting. Test another supported Windows browser version, pre-existing safe enterprise settings, conflicting legacy rules, withdrawal, offline and restoration after reboot. For unsupported browsers record ordinary managed-policy availability only. Verify cross-organization access through fixture authorization tests. Revert or withdraw staging policy, verify previous state via browser management screens and restore the checkpoint if residue remains.

## N9

**Dashboard and reporting.** Drive N1–N8 with authorized accounts, then independently reconcile status, inventory, reports, alerts, audit, filters, sort, pagination and CSV against expected records. Run asset, zone and employee create/update/reassignment and check historical attribution. Verify command and policy compliance statuses with OS evidence. Compare report boundary times using synthetic long/overlapping sessions. Delete test-only records by restoring the staging database snapshot and resetting the lab.
