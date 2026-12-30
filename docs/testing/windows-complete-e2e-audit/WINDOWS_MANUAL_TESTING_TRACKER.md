# Windows manual testing tracker

This is a new manual run. Audit fixtures and screenshots remain in the [separate audit evidence](WINDOWS_REGRESSION_TEST_RESULTS.md). No native operation has been authorized for this interactive run. No manual feature is marked PASS.

**Current activity:** Feature 1 (WIN-01), step 1 requested. Awaiting user confirmation that **Devices → Device Inventory & Enrollment** opens. No device change has been requested.

**Evidence rules.** Each verified row records who tested, date/time, environment, Agent version, dashboard screenshot and independent OS proof where applicable. For a dashboard-only row, document why native verification is not applicable. Use **PASS**, **FAIL**, **PARTIAL**, **BLOCKED**, **NOT TESTED** or **NOT IMPLEMENTED**. Check sensitive data before saving evidence. Zero steps are complete until the user confirms an observed outcome.

| Feature ID | Feature Name | Steps Completed | Dashboard Verification | Windows Verification | Test Status | Evidence | Known Gap |
|---|---|---|---|---|---|---|---|
| WIN-01 | Installer and bundled runtime | 0 — step 1 requested | Pending | Pending authorized verification | NOT TESTED | — | — |
| WIN-02 | Local setup server and console fallback | 0 | Pending | Pending authorized verification | NOT TESTED | — | — |
| WIN-03 | Ticket issuance, expiry and single use | 0 | Pending | Pending authorized verification | NOT TESTED | — | — |
| WIN-04 | Hardware identity and duplicate prevention | 0 | Pending | Pending authorized verification | NOT TESTED | — | — |
| WIN-05 | Bearer token scope, credential storage and rotation | 0 | Pending | Pending authorized verification | NOT TESTED | — | — |
| WIN-06 | Revocation, 401 recovery and administrator re-enrollment | 0 | Pending | Pending authorized verification | NOT TESTED | — | — |
| WIN-07 | Reset enrollment and uninstall acknowledgement | 0 | Pending | Pending authorized verification | NOT TESTED | — | — |
| WIN-08 | Uninstall notice and revocation | 0 | Pending | Pending authorized verification | NOT TESTED | — | — |
| WIN-09 | LocalSystem automatic service and restart watchdog | 0 | Pending | Pending authorized verification | NOT TESTED | — | — |
| WIN-10 | Single-instance protection and legacy migration | 0 | Pending | Pending authorized verification | NOT TESTED | — | — |
| WIN-11 | DPAPI and file permissions | 0 | Pending | Pending authorized verification | NOT TESTED | — | — |
| WIN-12 | Interactive helper IPC, session switching and tray | 0 | Pending | Pending authorized verification | NOT TESTED | — | — |
| WIN-13 | Crash recovery and duplicate process detection | 0 | Pending | Pending authorized verification | NOT TESTED | — | — |
| WIN-14 | Upgrade preserves identity and removes old startup paths | 0 | Pending | Pending authorized verification | NOT TESTED | — | — |
| WIN-15 | CPU, RAM and disk overhead and long-run stability | 0 | Pending | Pending authorized verification | NOT TESTED | — | — |
| WIN-16 | Client log rotation and queue backlog | 0 | Pending | Pending authorized verification | NOT TESTED | — | — |
| WIN-17 | Heartbeat, status polling and runtime interval | 0 | Pending | Pending authorized verification | NOT TESTED | — | — |
| WIN-18 | Offline transitions and reconnect | 0 | Pending | Pending authorized verification | NOT TESTED | — | — |
| WIN-19 | Approved management server URL migration | 0 | Pending | Pending authorized verification | NOT TESTED | — | — |
| WIN-20 | Hardware model, serial and OS version | 0 | Pending | Pending authorized verification | NOT TESTED | — | — |
| WIN-21 | CPU utilization and core telemetry | 0 | Pending scope check | — | NOT IMPLEMENTED | — | GAP-24 |
| WIN-22 | RAM, disk and battery telemetry | 0 | Pending | Pending authorized verification | NOT TESTED | — | — |
| WIN-23 | Installed software and scheduled inventory | 0 | Pending | Pending authorized verification | NOT TESTED | — | GAP-22 |
| WIN-24 | On-demand and post-change inventory refresh | 0 | Pending scope check | — | NOT IMPLEMENTED | — | GAP-22 |
| WIN-25 | Foreground app and window metadata | 0 | Pending | Pending authorized verification | NOT TESTED | — | — |
| WIN-26 | All running processes and process control | 0 | Pending scope check | — | NOT IMPLEMENTED | — | GAP-25 |
| WIN-27 | App duration, idle gating and active screen time | 0 | Pending | Pending authorized verification | NOT TESTED | — | — |
| WIN-28 | Local logon, logoff, lock and unlock activity | 0 | Pending | Pending authorized verification | NOT TESTED | — | — |
| WIN-29 | Location tracking from Windows | 0 | Pending scope check | — | NOT IMPLEMENTED | — | GAP-25 |
| WIN-30 | Employee creation, status and assignment | 0 | Pending | — | NOT TESTED | — | — |
| WIN-31 | Asset codes and reassignment with historical attribution | 0 | Pending | — | NOT TESTED | — | — |
| WIN-32 | Zones, locations and device placement | 0 | Pending | — | NOT TESTED | — | — |
| WIN-33 | Remote lock overlay and online unlock | 0 | Pending | Pending authorized verification | NOT TESTED | — | — |
| WIN-34 | Offline grace, offline code and event reconciliation | 0 | Pending | Pending authorized verification | NOT TESTED | — | — |
| WIN-35 | Remote restart | 0 | Pending | Pending authorized verification | NOT TESTED | — | GAP-16 |
| WIN-36 | Standalone shutdown | 0 | Pending scope check | — | NOT IMPLEMENTED | — | GAP-25 |
| WIN-37 | WMI remote wipe / factory reset | 0 | Pending | Pending authorized verification | BLOCKED | — | GAP-17 |
| WIN-38 | Arbitrary shell command runner | 0 | Pending scope check | — | NOT IMPLEMENTED | — | GAP-25 |
| WIN-39 | Queue, expiry, pending delivery, result reporting | 0 | Pending | Pending authorized verification | NOT TESTED | — | — |
| WIN-40 | Managed installer catalog and archive | 0 | Pending | — | NOT TESTED | — | — |
| WIN-41 | Remote EXE/MSI install with SHA-256 and Authenticode | 0 | Pending | Pending authorized verification | NOT TESTED | — | GAP-23 |
| WIN-42 | Remote MSI/winget uninstall and Agent package protection | 0 | Pending | Pending authorized verification | NOT TESTED | — | GAP-23 |
| WIN-43 | Managed update, version verification and app compliance | 0 | Pending | Pending authorized verification | NOT TESTED | — | GAP-23 |
| WIN-44 | App block/unblock, executable allowlist/blocklist | 0 | Pending scope check | — | NOT IMPLEMENTED | — | GAP-25 |
| WIN-45 | Consent-gated live screen view, deny, stop and expiry | 0 | Pending | Pending authorized verification | NOT TESTED | — | — |
| WIN-46 | Screen-sharing indicator and frame retention lifecycle | 0 | Pending | Pending authorized verification | NOT TESTED | — | — |
| WIN-47 | Standalone screenshot command and recording | 0 | Pending scope check | — | NOT IMPLEMENTED | — | GAP-25 |
| WIN-48 | Legacy direct-host RustDesk session | 0 | Pending | Pending authorized verification | NOT TESTED | — | GAP-21 |
| WIN-49 | RustDesk invitation, peer, consent and native verification | 0 | Pending | Pending authorized verification | NOT TESTED | — | — |
| WIN-50 | Admin authentication, role gate, 2FA and audit | 0 | Pending | — | NOT TESTED | — | — |
| WIN-51 | Windows policy membership and device organization scope | 0 | Pending | Pending authorized verification | NOT TESTED | — | GAP-26 |
| WIN-52 | Tamper alerts, acknowledgement and service hardening | 0 | Pending | Pending authorized verification | NOT TESTED | — | — |
| WIN-53 | USB and removable media controls | 0 | Pending scope check | — | NOT IMPLEMENTED | — | GAP-25 |
| WIN-54 | Settings, Control Panel, Task Manager, shell controls | 0 | Pending scope check | — | NOT IMPLEMENTED | — | GAP-25 |
| WIN-55 | OS password, screen-lock policy, Windows Update and kiosk | 0 | Pending scope check | — | NOT IMPLEMENTED | — | GAP-25 |
| WIN-56 | Legacy Chrome/Edge URL block and private-mode controls | 0 | Pending | Pending authorized verification | NOT TESTED | — | GAP-18 |
| WIN-57 | Legacy policy withdrawal, rollback and ownership | 0 | Pending | Pending authorized verification | NOT TESTED | — | GAP-19 |
| WIN-58 | Organization policy publication and binding | 0 | Pending | Pending authorized verification | NOT TESTED | — | — |
| WIN-59 | Chrome/Edge URL allow/block, controlled approved-only | 0 | Pending | Pending authorized verification | NOT TESTED | — | — |
| WIN-60 | Policy readback, compliance, CSV and cleanup | 0 | Pending | Pending authorized verification | NOT TESTED | — | — |
| WIN-61 | Policy persistence through cache, restart and offline cycle | 0 | Pending | Pending authorized verification | NOT TESTED | — | — |
| WIN-62 | Other browsers and system-wide URL enforcement | 0 | Pending scope check | — | NOT IMPLEMENTED | — | GAP-20 |
| WIN-63 | Chrome extension install and optional forcing policy | 0 | Pending | Pending authorized verification | NOT TESTED | — | — |
| WIN-64 | Per-device reporting token, revision and revocation | 0 | Pending | Pending authorized verification | NOT TESTED | — | — |
| WIN-65 | Chrome visits, redaction, retry queue and completed download events | 0 | Pending | Pending authorized verification | NOT TESTED | — | GAP-27 |
| WIN-66 | Managed browser access observation on Windows | 0 | Pending scope check | — | NOT IMPLEMENTED | — | GAP-20 |
| WIN-67 | Download prevention and file transfer control | 0 | Pending scope check | — | NOT IMPLEMENTED | — | GAP-25 |
| WIN-68 | Dashboard status and device search/filters | 0 | Pending | Pending authorized verification | NOT TESTED | — | — |
| WIN-69 | Login/logout, app usage, online/offline and active time | 0 | Pending | Pending authorized verification | NOT TESTED | — | — |
| WIN-70 | Device and employee activity, placement context | 0 | Pending | Pending authorized verification | NOT TESTED | — | — |
| WIN-71 | Commands, screen sessions and consent history | 0 | Pending | Pending authorized verification | NOT TESTED | — | — |
| WIN-72 | Legacy Windows remote-session report/export | 0 | Pending | Pending authorized verification | NOT TESTED | — | GAP-21 |
| WIN-73 | Tamper and security alerts, audit list | 0 | Pending | Pending authorized verification | NOT TESTED | — | — |
| WIN-74 | External alert delivery and standalone Windows compliance | 0 | Pending scope check | — | NOT IMPLEMENTED | — | GAP-25 |
| WIN-75 | Filtering, sorting, pagination and CSVs | 0 | Pending | — | NOT TESTED | — | — |

See the [user guide](WINDOWS_COMPLETE_USER_AND_MANUAL_TESTING_GUIDE.md) for controls, timing, failure checks and recovery. The original [audit matrix](WINDOWS_FEATURE_VERIFICATION_MATRIX.md) keeps historical evidence and statuses.
