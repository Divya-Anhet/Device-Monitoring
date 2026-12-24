# Phase 6.1 corrections and retesting

## Scope and decision

This correction pass addresses the seven approved stabilization areas found in the independent Phase 1–6 audit. Testing used disposable SQLite and MariaDB databases, an isolated Windows agent process, and the Android 14 AOSP QA emulator. The installed Windows service was inspected through SCM only. No production database, deployment, physical device, or remote wipe was used. Phase 7 awaits review.

[Original independent audit and evidence](../final-technical-audit/PHASE_1_TO_6_FINAL_TECHNICAL_AUDIT_REPORT.md)

## Implementation and evidence

| ID | Root cause | Correction | Verification |
|---|---|---|---|
| DB01–DB07 | `2026_12_22_000001_create_managed_apps_and_command_expiry` removed `expires_at` while its index remained. MariaDB also exposed a foreign key that depended on the catalog unique index in `2026_12_24_000002_extend_android_application_management`. | Changed only the historical `down()` paths. Remove the command index before the column, and the catalog foreign key before its supporting unique index and columns. Already-applied forward history needs no rewrite. Full reversal of feature migrations removes those feature tables by design. The forward upgrade and reversal of the two new migrations preserve existing base data. | SQLite first reproduced the failure. Fresh, single-step, full rollback, reapplication, upgrade and integrity checks ran on disposable SQLite. Isolated MariaDB 10.4.32 ran fresh, single-step, supported reverse-order reset and reapplication. Its first run exposed the FK dependency. Its second experimental out-of-order batch removal was intentionally superseded by normal reverse-order testing. Exact production engine version remains unverified. |
| W01–W03 | The service created its DPAPI store under its runtime data directory, while the 401 handler deleted from the installation directory. Clearing the enrolled marker also allowed normal startup to enter setup automatically. The command journal separately defaulted to the installation directory. | Reset through the configured data directory, clear live API credentials immediately, retain an administrator re-enrollment marker, and have the service supervisor stop retrying when the agent exits with the dedicated recovery code. Ignore late 401 responses for an older token. Store the command journal in the data directory and carry forward the previous journal for a still-authenticated upgrade. Leave packaged configuration, logs and unrelated files intact. | SCM showed `DeviceMonitoringAgent` under LocalSystem. The separate service-mode Node process used real Windows DPAPI and an isolated loopback API. Valid heartbeat, revoked 401, cleanup, guarded restart, authorized enrollment and successful new heartbeat passed. The test supplied the administrator setup input without opening a browser. The installed live service was not restarted. |
| P01–P02 | The experience form read a policy version before acquiring the organization lock and submitted an entire replacement. Two editors could overwrite each other without noticing. | Existing-policy edits and rollbacks must include `expected_version`. Laravel validates it under the organization lock and rejects stale writes. SQLite claims the writer before reading the policy head. Experience edits merge within the lock and the security form preserves experience settings. Dashboard loads the current version and displays a reloadable conflict. | Stale API returned HTTP 409 with the current version. The stale browser submission returned form errors. Version history and device assignment stayed correct. |
| E03–E08 | Lease timestamps did not identify the version and were presented as active enforcement even before the device reported its state. Older kiosk observations also looked current in CSV. | Bind leases to an effective version, cap the grant at the policy authorization window and retain rollback provenance. Separate lease `not_issued/issued/expired/exited` from recent authenticated Android Lock Task observations, failed enforcement, pending confirmation, confirmed exit and unknown/stale state. Current-mode export uses verified observations or `Unknown`. | API and browser tests cover issued, renewed, expired, pending, confirmed, failed and stale states. Android 14 independently reported actual `LOCKED` for the confirmed state, then acknowledged remote exit and a completed rollback. |
| C01 | Compliance export hydrated all enrollment rows and recomputed dependent queries for each record before streaming. | Stream keyset chunks of 200. Fetch assignments, versions, final command and kiosk recovery state once per chunk. Apply existing organization/status filters, preserve columns, and retain shared spreadsheet formula sanitization. The dashboard pages through the same result stream. | A 421-device fixture crossed multiple chunks, returned 422 CSV lines including the header, and met the query-count bound. Empty and foreign-organization exports, status filtering and formula escaping passed. |
| L03–L04 | A read-then-insert allowed duplicate active alerts or SQLite writer-lock errors. Acknowledgment was incorrectly treated as closing an outage. | Claim a single active incident through a conditional database insert and a composite unique index. Acknowledge without closing the incident. Resolve offline alerts when a device is heard from, and reported uninstall on successful re-enrollment. Historical upgrade preserves records and selects one current incident. A silent device raises offline alerts only. | Six independent PHP workers tested actual concurrent writes. After correction they produced one active alert and one audit entry. The recovery test verifies acknowledged outage, successful heartbeat, and a new incident when the device goes offline again. |
| D01 | Policy endpoints existed, while the browser workflow lacked a reliable editor, version selection, rollback and full fleet assignment view. | Reused the enterprise dashboard with prefilled security and permission/kiosk edits, version history, rollback, editable group/device assignment and removal, group creation, retry of failed synchronization, policy command history and scoped compliance/audit navigation. | Browser regression and actual HTTPS dashboard renders verified the editor and native pending, confirmed and rollback views. API regression verifies direct/group precedence, assignment removal and tenant isolation. |

MariaDB test instances used a fresh local data directory and loopback port. [Official MariaDB Windows system-table initialization documentation](https://mariadb.com/docs/server/server-management/install-and-upgrade-mariadb/installing-mariadb/installing-system-tables-mariadb-install-db/mariadb-install-db-exe).

## Files changed by Phase 6.1

- Database: `database/migrations/2026_12_22_000001_create_managed_apps_and_command_expiry.php`, `2026_12_24_000002_extend_android_application_management.php`, plus `2026_12_24_000006_track_kiosk_policy_versions.php` and `2026_12_24_000007_add_security_alert_incident_state.php`.
- Windows: `agent-node/agent.js`, `agent-node/api.js`, `agent-node/service/DeviceAgentService.cs` and new regression `agent-node/test_401_service_runtime.js`.
- Laravel: `Admin/AndroidAppController.php`, `Admin/AndroidPolicyController.php`, `Admin/ReportController.php`, `Api/DeviceEnrollmentController.php`, `AndroidPolicySync.php`, `AndroidKioskRecovery.php`, `SecurityAlert.php` and `routes/console.php`.
- Dashboard: `android-enterprise.blade.php`, `android-experience.blade.php`, new `android-policy-editor.blade.php` and `android-policy-commands.blade.php`, `android-compliance.blade.php` and `tamper-alerts.blade.php`.
- Laravel tests: `AndroidPolicyTest.php`, `AndroidExperienceTest.php` and `Phase6HardeningAndReportingTest.php`. The existing Android DPC implementation was reused.
## Fresh verification results

| Test | Environment and actual outcome | Status |
|---|---|---|
| DB01 | Full rollback on a fresh SQLite fixture reproduced the command-expiry index error before the source correction. [Terminal](logs/DB01_before.txt) | FAIL before correction |
| DB02, DB06, DB07 | Fresh and individual rollback, historical expiry-index rollback, full rollback and reapply all passed. SQLite checks found no foreign-key violations. The upgrade fixture preserved pre-existing data, retained the acknowledged active outage, and closed the older duplicate. [SQLite sequence](logs/DB02_sqlite.txt) · [Final rollback](logs/DB06_sqlite_final.txt) · [Upgrade data](logs/DB07_upgrade_data.txt) | PASS |
| DB03, DB04, DB05 | First clean MariaDB run exposed the APK-catalog foreign key dependency. DB04 ran an out-of-order batch scenario before the harness was corrected. DB05 passed fresh apply, individual reverse, full reverse-order reset and reapply on isolated MariaDB 10.4.32. [First failure](logs/DB03_mariadb.txt) · [Out-of-order harness output](logs/DB04_mariadb_retest.txt) · [Corrected retest](logs/DB05_mariadb_final.txt) | PASS for supported order |
| W00, W03 | Installed SCM state read without mutation. All Windows tests and supplemental IPC, installer and policy tests exited zero. The separate Windows child authenticated, received 401, cleared native DPAPI state, declined automatic setup, re-enrolled through the authorized fixture path and authenticated with its new token. [SCM snapshot](logs/W00_installed_service.txt) · [Windows results](logs/W03_windows_final.txt) | PASS |
| L07 | Complete Laravel suite on isolated SQLite. **172 tests, 2,156 assertions, exit 0.** [Final suite](logs/L07_final_phpunit.txt) | PASS |
| L06, C01, D01 | Targeted policy, browser, kiosk, tenancy, alerts and reporting. **18 tests, 218 assertions, exit 0.** Large export returned 422 lines across multiple chunks and used fewer than 100 queries. [TestDox](logs/L06_targeted_testdox.txt) | PASS |
| L03–L04 | Initial concurrent SQLite harness reproduced write lock errors. The atomic retest reported five deduplicated attempts, one created incident and one audit entry. [Initial test](logs/L03_alert_concurrency.txt) · [Concurrent retest](logs/L04_alert_concurrency_retest.txt) | PASS after correction |
| A01–A03 | Forced Android debug build and all **21 Android unit tests** passed. The scoped HTTPS debug build and current emulator fixture migration also passed. [Android test/build](logs/A01_android.txt) · [Trusted debug APK build](logs/A02_trusted_build.txt) · [Fixture forward migration](logs/A03_fixture_upgrade.txt) | PASS |
| E01–E06 | Existing Android 14 Device Owner installed the updated test APK. Laravel rejected stale edit with 409. Stopped agent showed pending, active agent reported Android Lock Task `LOCKED` and showed confirmed. Remote deactivation and actual rollback completion were subsequently confirmed. [Native results](logs/A04_native.txt) | PASS |

The initial PHPUnit run used PHP without the required `intl` extension and still expected the old lease labels. The next initial run also exposed a fixture that rewrote a stale in-memory model rather than resetting its persisted heartbeat timestamp. Those logs are retained. [Initial PHPUnit](logs/L01_initial.txt) · [Intermediate PHPUnit](logs/L02_laravel.txt)

## Genuine evidence

![DB01 actual SQLite indexed-column rollback failure](screenshots/DB01_Rollback_Before_Correction.png)

![DB05 and DB06 successful reverse-order SQLite and MariaDB retests](screenshots/DB05-DB06_SQLite_And_MariaDB_Rollback_Succeeded.png)

![W01 actual installed service inspection and isolated runtime recovery output](screenshots/W01_Windows_Service_401_Runtime_Recovery.png)

![L04 actual six-worker alert incident result](screenshots/L04_Concurrent_Alert_Deduplication.png)

![L06 real policy conflict, isolation and large CSV test execution](screenshots/L06_Policy_Conflict_And_Multi_Chunk_Export.png)

![E03 real dashboard response while policy confirmation is pending](screenshots/E03_Dashboard_Kiosk_Pending.png)

![E04 real dashboard response with separately identified confirmed enforcement and issued lease](screenshots/E04_Dashboard_Kiosk_Confirmed.png)

![E04 actual Android emulator under Lock Task](screenshots/E04_Emulator_Confirmed_Lock_Task.png)

![E06 actual dashboard version history and completed rollback](screenshots/E06_Dashboard_Policy_History_And_Rollback.png)

![E01 through E06 actual native workflow terminal output](screenshots/E01-E06_Native_Kiosk_Enforcement_And_Rollback.png)

Dashboard screenshots are Chrome renders of redacted genuine HTTPS responses from the localhost fixture. The corresponding commands and timestamps are linked above. Emulator screen captures are direct ADB captures. Source code was not attributed to a contributor without evidence.

## Phase 1–6 feature verification matrix

Implementation status describes the audited working tree. Test evidence describes only Phase 6.1 execution unless an item is explicitly marked deferred.

| Phase | Feature | Implementation | Phase 6.1 verification and remaining limits |
|---|---|---|---|
| 1 | Reused Android Agent, Laravel dashboard, native DPC and separate Windows Agent | Fully implemented | PASS, Laravel regression, Android build and native HTTPS sync. |
| 1 | Independence from third-party MDM in Custom DPC | Fully implemented | Source checked. Legacy integrations remain separate. |
| 2 | Device Admin receiver, Device Owner and capabilities | Fully implemented | PASS on the Android 14 AOSP QA emulator. |
| 2 | Provisioning QR and one-use HTTPS ticket | Fully implemented for the supported pilot mechanism | PASS in Laravel tests. Production QR eligibility and fresh physical Setup Wizard acceptance remain pending. |
| 2 | Native enrollment status, authenticated heartbeat and credential rotation/recovery | Fully implemented | PASS in Laravel and existing native emulator heartbeat. Fresh QR Setup Wizard was outside this run. |
| 2 | Organization isolation and legacy compatibility | Fully implemented for organization-bound devices | PASS for relevant requests and exports. Shared legacy visibility remains a product ownership question. |
| 3 | Policy create, prefilled editing, immutable versions and concurrent-write rejection | Fully implemented | PASS, stale API 409 and browser conflict tests. |
| 3 | Direct/group policy assignments, removal and precedence | Fully implemented | PASS automated. Existing assignments survive rollback. |
| 3 | Sync, command tracking, retry, audit, and compliance | Fully implemented for current supported workflow | PASS automated and native. Dashboard now includes tenant-scoped command history. |
| 3 | Offline desired state, rollback and effective status | Fully implemented | PASS automated and on emulator for rollback. Large/offline fleet operational acceptance is part of qualification. |
| 3–4 | Camera and unknown-source policies; USB, screen capture, Wi-Fi/Bluetooth configuration, app restrictions and screen-lock controls | Implemented for supported Android ownership and OS capabilities | PASS in automated regression. The full on-device restriction matrix was not rerun on hardware. |
| 4 | Approved private APK ingestion, signer and digest verification, device-scoped downloads | Fully implemented | PASS Laravel, Android unit and debug build regression. Release APK signing remains pending. |
| 4 | App install/uninstall, suspend/resume, target protection, deployment state and inventory | Fully implemented for supported package operations | PASS in fresh automated suites. Native app deployment was not repeated in this correction pass. Existing group dispatch is a snapshot of current members. |
| 4 | App allowlist/blocklist and recovery package protection | Fully implemented for approved catalog packages | PASS automated. Arbitrary unmanaged apps remain outside the catalog policy. |
| 4 | Password complexity with a qualifying credential | Implemented for supported ownership and API levels | NOT TESTED with a qualifying credential. |
| 5 | Runtime permission grant/deny/default and conflict validation, separate from device-wide restrictions | Fully implemented for supported approved apps | PASS Laravel and Android regression. Accessibility and MediaProjection retain Android controls. |
| 5 | Single-app and multi-app kiosk activation, launcher and recovery | Fully implemented for supported managed devices | PASS for fresh single-app activation, remote exit and version rollback. Multi-app is covered by automated regression, not a fresh multi-app device activation. |
| 5–6 | Kiosk issued/expired lease, pending, active confirmation, stale, failed, exit and rollback | Fully implemented | PASS for automated state transitions and actual device confirmation. |
| 6 | Windows 401 credential recovery and protected local files | Corrected | PASS with real Windows DPAPI and service-mode child process. Live installed service was read-only. |
| 6 | Uninstall/deactivation vs prolonged silence, incident deduplication and recovery | Corrected | PASS for six concurrent writes and outage closure/reopen. Silence cannot prove uninstallation. |
| 6 | Tenant-scoped compliance and audit exports | Corrected | PASS for multiple chunks, bounded queries, filters, empty data and formula protection. |
| 6 | Dynamic Zones/Locations, asset-code uniqueness and safe deletion | Implemented as shared master data | PASS automated. No new tenant ownership model was authorized. |
| 6 | Audit metadata, user relation and reports | Fully implemented | PASS schema, audit queries, tenant scope and report regression. |
| All | Android and Windows enrollment, telemetry, online/offline, app usage, browser/download reporting | Fully implemented for existing supported paths | PASS automated. |
| All | Remote lock/unlock/restart, screen consent and RustDesk remote support | Fully implemented for existing supported paths | PASS backend/fixture/IPC tests. Live Windows sharing remains deferred. Secure Android credentials cannot be remotely bypassed. |
| All | Signed release, production provisioning, Honor Pad 9 and complete physical acceptance | Release qualification pending | NOT TESTED or BLOCKED for approval and expected device access. |

## Readiness and outstanding scope decisions

- **Implementation:** The approved corrections are present. The database tests cover current SQLite and a disposable MariaDB 10.4.32 instance using the Laravel MySQL-compatible driver. Exact production version, configuration, migration backups and migration timing still need release qualification.
- **Local acceptance:** The fresh automated Windows, Android and Laravel suites, SQL reversal, concurrent alert tests and named native emulator workflows are recorded here. The emulator used company QA fixtures, a scoped debug CA and an already provisioned Device Owner.
- **Physical acceptance and production:** Signed release and certificate verification, Google custom DPC production provisioning eligibility, tablet-accessible trusted HTTPS, Honor Pad 9 QR provisioning and Device Owner/feature acceptance, qualifying password acceptance and live Windows screen sharing remain pending. No physical device or live service regression is inferred from these tests.
- **Outside the targeted correction:** The original audit flagged who should own Zones/Locations and unbound legacy records, and whether group app assignments need persistent desired-state reconciliation instead of one-time dispatch. These are product scope decisions and remain available for a separately approved change.
- **Recommendation:** After review, Phase 7 can start as release qualification. Use an isolated environment matching the deployment database engine, exercise signed delivery and rollback, verify production provisioning eligibility, and complete the deferred physical acceptance items before any production readiness decision. No Phase 7 work has started.

## Final follow-up checks

- **E07 and E08, PASS.** The native Android 14 emulator rejected an incorrect recovery code in airplane mode and accepted the authorized code. It restored navigation while offline and confirmed kiosk exit to Laravel after reconnecting. A separate emulator reboot restored normal navigation and reported exit. A subsequent off/on rollback used a new immutable policy version and the final remote exit was confirmed. The harness emits its inherited A19/A20 labels inside the fresh Phase 6.1 log. [Native offline and reboot output](logs/A05_native_offline_and_reboot.txt)
- **DB08 and DB09, PASS.** The final migration files completed the same fresh, individual reverse, reverse-order reset and reapply sequence on disposable MariaDB 10.4.32. A separate metadata query verified the command expiry index, the unique three-column incident index and 63 foreign keys. [Final MariaDB migration output](logs/DB08_mariadb_final_schema.txt) · [Final MariaDB metadata](logs/DB09_mariadb_integrity.txt)

![R01 actual final Laravel, Android and Windows test output](screenshots/R01_Final_Regression_Suites.png)

![E07 actual emulator recovery entry dialog before any credential is typed](screenshots/E07_Emulator_Offline_Recovery_Dialog.png)

![E08 actual managed Android keyguard after the test emulator reboot](screenshots/E08_Emulator_After_Kiosk_Reboot.png)

![E07 and E08 actual offline recovery, reboot, and rollback terminal results](screenshots/E07-E08_Native_Offline_And_Reboot_Recovery.png)

