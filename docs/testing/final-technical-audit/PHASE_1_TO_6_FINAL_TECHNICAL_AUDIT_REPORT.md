# Custom Android DPC technical audit for Phases 1–6

**Decision: Hold Phase 7 until the correction and retest criteria below are met.** The custom DPC is integrated and the current automated suites pass. The code still has dashboard, policy lifecycle, reporting and operational gaps. Production enrollment and physical acceptance remain open.

## Scope and workspace

- Audited on 24 December 2026 on the Windows workstation. Branch `Yash-dm` at `46712961` (PR #23 merge), one commit ahead of its locally recorded tracking ref at the initial snapshot. This is a working-tree audit, including untracked Phase 3–6 source and documentation. The initial snapshot showed 29 modified tracked paths and no staged changes. No remote fetch was needed for this conclusion.
- Reviewed active Laravel routes, controllers, tenant scope, migrations, Blade forms and reports, Kotlin agent and DPC code, Node Windows agent and tests. Prior reports and evidence informed case selection only. Changes cannot be reliably attributed to Gemini or another contributor from an uncommitted working tree.
- Reused the existing Kotlin package `com.company.deviceagent`. Laravel Blade admin sessions and role checks feed Laravel controllers and SQLite/MySQL persistence. Device endpoints use the existing device bearer credentials. The Android Device Owner uses native DPM/PackageInstaller APIs. The Node Windows agent keeps its separate enrollment, telemetry, screen consent and RustDesk paths. Legacy Android EMM and policy-profile routes still exist alongside the custom implementation. They are separate and the custom DPC has no third-party EMM dependency.
- Main path: Blade actions or authorized admin requests publish a version or enqueue a per-device operation. Device Owner polls the authenticated managed API, receives the effective policy, calls Android services, reads back Android state and posts results. Laravel validates command ownership and desired state before surfacing compliance or app deployment outcomes. Some observed states are represented by aggregate flags, and some lifecycle metadata needs correction as described below.

Historical reports consulted for context and deferred items. [Phase 2](../phase-2/PHASE_2_TESTING_REPORT.md) · [Phase 3](../phase-3/PHASE_3_IMPLEMENTATION_AND_TESTING_REPORT.md) · [Phase 4](../phase-4/PHASE_4_IMPLEMENTATION_AND_TESTING_REPORT.md) · [Phase 5](../phase-5/PHASE_5_IMPLEMENTATION_AND_TESTING_REPORT.md) · [Phase 6](../phase-6/PHASE_6_IMPLEMENTATION_AND_TESTING_REPORT.md). The latest report's Phase 6-only rollback and 550-row kiosk audit test do not cover the full SQLite rollback or the large compliance export path examined here.

## Current test executions

| ID | Expected | Actual and evidence | Status |
|---|---|---|---|
| A01 | Complete PHPUnit suite passes on isolated test data | 168 tests, 2,103 assertions, exit 0. Includes enrollment, tenant access, policy versions and rollback, app management, experience, screen consent and Phase 6 reports. [Terminal](logs/A01_laravel.txt) | PASS |
| A02 | Windows Node suite and standalone RustDesk IPC pass | Both exit 0. Includes screen manager, lock, setup, activity, single instance, 401 credential-reset and IPC. Test transport and screen captures use fixtures. [Terminal](logs/A02_windows.txt) | PASS |
| A03 | Android unit tests pass and current debug APK assembles | `assembleDebug` succeeded. The unit-test task was initially up to date. A03b forced execution and confirmed 21 passing tests. [Terminal](logs/A03_android.txt) | PASS |
| A04 | Current migrations apply, roll back and reapply on an isolated file database | Apply passed. Five DPC migrations reversed. Full rollback failed at the older indexed command expiry column. Reapply passed. [Terminal](logs/A04_isolated_migrations.txt) | FAIL (full rollback) |
| A05 | Android 14 AOSP recognizes the Agent admin as Device Owner | `Phase2Evidence34`, API 34, Android reports `com.company.deviceagent/.AdminReceiver` as Device Owner. This verifies the existing emulator state. [Terminal](logs/A05_emulator_owner.txt) | PASS |

![A01–A03 actual Windows Terminal test results](screenshots/A01-A03_Automated_Regression.png)

![A04 actual Windows Terminal migration and rollback results](screenshots/A04_Isolated_Migration_And_Rollback.png)

![A05 actual Windows Terminal ADB Device Owner check](screenshots/A05_Android_Emulator_Device_Owner.png)

![F01 actual source output shows mismatched Windows service cleanup directory](screenshots/F01_Windows_401_Storage_Path_Mismatch.png)

### Status usage

‘Fully Implemented’ means the scoped capability is present in the audited source. A test PASS applies only to the stated environment and expected behavior. NOT TESTED indicates a scenario outside fresh verification. BLOCKED indicates a prerequisite is missing. A report gap established by source inspection is identified as such. Screenshots show the current audit run unless explicitly labeled historical.

## Additional regression executions

| ID | Expected | Actual | Status |
|---|---|---|---|
| A02b | Supplemental Windows policy, IPC helper, DPAPI/service, profile migration/uninstall, and app/wipe guard tests | All five files exited 0. Wipe callbacks were in-memory stubs. No Windows device wipe ran. | PASS |
| A03b | Re-execute Android unit tests even if Gradle is up to date | `:app:testDebugUnitTest --rerun-tasks` ran all 26 required tasks. 21 tests, zero failures and zero errors. | PASS |

[Supplemental Windows results](logs/A02b_windows_supplemental.txt) and [forced Android unit-test output](logs/A03b_android_forced_unit_rerun.txt).

![A02b and A03b actual terminal results](screenshots/A02b-A03b_Additional_Windows_And_Forced_Android_Tests.png)

![A11–A14 actual terminal showing native Android policy, permission, APK and kiosk outcomes](screenshots/A11-A14_Native_Android_Workflows.png)

The Android removal screen transmits a deactivation request before the subsequent system uninstall prompt. If the employee cancels the final prompt, monitoring credentials have already been revoked and the package can still be installed. The alert must be interpreted as a deactivation signal, not proof the package was removed. Windows installer code calls the same notification endpoint. Offline/forced removal can still produce silence only. [Android removal flow](../../../android-agent/app/src/main/java/com/company/deviceagent/MainActivity.kt#L202) and [Windows installer](../../../agent-node/installer/DeviceAgent.iss#L341).

## Findings and corrective priorities

| ID | Priority and status | Source and actual behavior | Required correction and acceptance |
|---|---|---|---|
| F01 | P1 security/recovery, source confirmed | [Windows agent](../../../agent-node/agent.js#L34) resolves service/custom storage as `DATA_DIR`, but [the running 401 handler](../../../agent-node/agent.js#L698) passes `__dirname` to cleanup. Credential and state files can remain in the configured data directory. [The 401 test](../../../agent-node/test_401_reset.js) supplies a temporary path to the helper from its own callback. Its pass covers helper behavior and a loopback API, leaving the real service path unverified. Clearing `enrolled` also changes how `ensureEnrolled` applies its administrator-only startup guard. | Use the same storage directory for every reset operation. Explicitly define when a revoked service may enter setup and preserve the admin re-enrollment requirement. Exercise the actual lifecycle with a distinct data directory, DPAPI state, retained build configuration and logs, and no retries with invalid credentials. |
| F02 | P1 release/rollback, **FAIL** on SQLite | [Older command expiry migration](../../../database/migrations/2026_12_22_000001_create_managed_apps_and_command_expiry.php) creates an index on `device_commands.expires_at` and tries to drop the column while that index still exists. The five current DPC migrations rolled back successfully before the batch stopped at the older migration. Reapplying the rolled-back subset succeeded. [Raw result](logs/A04_isolated_migrations.txt). | Drop the dependent index before the column. Verify an empty-to-current upgrade, reverse migration to baseline, and reapply with foreign key checks on SQLite and a disposable database matching production’s engine. |
| F03 | P1 policy integrity, source confirmed | [Experience saves](../../../app/Http/Controllers/Admin/AndroidPolicyController.php#L181) read the previous settings before the organization lock acquired by `publish/change`. A concurrent security edit can be overwritten. The [experience form](../../../resources/views/admin/apps/android-experience.blade.php) selects an existing policy without loading its current rules and kiosk selections, then replaces both settings arrays from the submitted form. | Merge against a version read under lock, use expected-version conflict detection, prefill edit state and distinguish omission from an explicit clear. Test concurrent edits and same-version replacement. |
| F04 | P1/P2 kiosk state and operations, source confirmed | [Recovery authorization](../../../app/Services/AndroidKioskRecovery.php#L32) records a five-minute lease when Laravel issues it, with a one-day window measured from policy version creation. [Compliance](../../../app/Services/AndroidPolicySync.php#L136) reports `active` from timestamps even if Android has not entered Lock Task. Old lease timestamps have no lease version field and can outlive a policy change. The compliance CSV substitutes `off` for missing kiosk observations. | Display issuance, receipt, observed Lock Task status, pending exit and confirmed exit separately. Bind lease metadata to the effective version, distinguish unknown from off and add explicit renewal behavior to meet operational requirements. Verify an offline or rejected renewal, assignment change and dated policy. |
| F05 | P2 fleet reporting, source confirmed | [Compliance report](../../../app/Http/Controllers/Admin/ReportController.php#L614) eagerly loads every enrollment, maps each with several queries and filters status in PHP. Both UI and CSV materialize the data before output. [Kiosk audit](../../../app/Http/Controllers/Admin/ReportController.php#L690) matches all `android_policy.%` actions and uses offset chunks. The Phase 6 550-row test covers only kiosk/policy audit CSV. | Paginate the view and stream compliance via stable keyset/chunks and set-based or batched state retrieval. Distinguish general policy vs kiosk events and exercise authorized/empty/large compliance exports, concurrent audit inserts and truthful unknowns. |
| F06 | P2 alert reliability, source confirmed | [Alert dedupe](../../../app/Models/SecurityAlert.php#L56) is a check then insert of an unacknowledged row. Concurrent producers can duplicate it. Acknowledging a prolonged-offline alert during the same outage makes it eligible to reappear. [Uninstall reporting](../../../app/Http/Controllers/Api/DeviceEnrollmentController.php#L916) reports authenticated agent notification, while [scheduled offline detection](../../../routes/console.php#L104) only observes last-seen silence. An abrupt uninstall cannot be distinguished from a network outage using that signal. | Define an incident lifecycle with an atomic single-open-incident invariant and closure on recovery. Label reported uninstall and prolonged silence distinctly. Test repeated runs, acknowledgment within an outage, recovery, concurrent production and abrupt disconnect. |
| F07 | P2 scope/design decision, source confirmed | [Placement CRUD](../../../app/Http/Controllers/Admin/PlacementMasterController.php) uses shared Zone/Location masters with role-only authorization. Device scope [only hides organization-bound devices](../../../app/Models/Scopes/OrganizationDeviceScope.php). Asset codes have a global unique index, restrictive foreign keys protect referenced masters, and the UI delete check happens before its transaction. | If these are tenant resources, first define ownership and migrate shared rows using an explicit ownership plan. If they are shared enterprise masters, document the boundary and designate the roles allowed to mutate them. Handle a concurrent new reference with a controlled response. |
| F08 | P2 dashboard workflow, source confirmed | [Device/group assignment and experience UI](../../../resources/views/admin/apps/android-experience.blade.php) shows a subset of devices/groups. [API routes](../../../routes/web.php#L111) implement group creation, policy version history, rollback and retry. The custom console has no complete discoverable browser workflow for those actions or a dedicated paginated managed-only fleet view. [The application page](../../../resources/views/admin/apps/android-enterprise.blade.php) dispatches install/uninstall/block/unblock; group dispatch is a one-time operation for its current members. | Complete the navigation and lifecycle screens, expose full searchable assignments and outcome history, and decide whether group app assignments must reconcile future members and drift. Preserve current API behavior. |

The findings are assessed on the current workspace. F02 was independently reproduced on the disposable database. The other findings are grounded in control flow and query design. Service-mode behavior, device fleet load and concurrent cases still require targeted acceptance tests.

## Feature completion matrix

| Phase | Feature | Implementation status | Test status | Source file reference | Evidence | Remaining issue |
|---|---|---|---|---|---|---|
| 1 | Existing Agent reused, native custom DPC and Laravel integration | Fully Implemented | PASS | [Manifest](../../../android-agent/app/src/main/AndroidManifest.xml), [routes](../../../routes/api.php) | A01/A03/A05 | Enterprise compatibility matrix remains open |
| 1 | Independent custom DPC with legacy EMM kept separate | Fully Implemented | PASS | [Web routes](../../../routes/web.php), [API routes](../../../routes/api.php) | A01 and source | Clarify operator navigation between the separate integrations |
| 2 | Admin receiver, admin/Device Owner checks, capabilities | Fully Implemented | PASS | [Manifest](../../../android-agent/app/src/main/AndroidManifest.xml), [Managed sync](../../../android-agent/app/src/main/java/com/company/deviceagent/ManagedPolicySync.kt) | A01/A03/A05 | Honor/OEM still pending |
| 2 | Fully Managed QR, ticket issuance, expiry and single use | Fully Implemented | PASS; production NOT TESTED | [Admin issuance](../../../app/Http/Controllers/Admin/AndroidManagementEnrollmentController.php), [prepare](../../../app/Http/Controllers/Api/AndroidManagementEnrollmentController.php) | A01 | Production eligibility is unconfirmed |
| 2 | TLS, enrollment identity, token rotation, renewal and recovery | Fully Implemented | PASS automated | [Enroll and heartbeat](../../../app/Http/Controllers/Api/DeviceEnrollmentController.php) | A01; devices and recovery tested with fixtures | Real release signing and physical reconnect pending |
| 2 | Authenticated heartbeat, owner-loss status, legacy enrollment | Fully Implemented | PASS automated | [Enroll and heartbeat](../../../app/Http/Controllers/Api/DeviceEnrollmentController.php) | A01 | OEM-specific owner transitions pending |
| 2 | Membership enforcement on managed device records and related exports | Fully Implemented for bound devices | PASS automated | [Org scope](../../../app/Models/Scopes/OrganizationDeviceScope.php), [tests](../../../tests/Feature/OrganizationDeviceIsolationTest.php) | A01 | Legacy unbound records use shared visibility by design. Confirm scope requirements before a multi-tenant rollout |
| 3 | Policy create/edit, immutable versions, assignments, direct precedence | Fully Implemented in API | PASS automated | [Admin policy](../../../app/Http/Controllers/Admin/AndroidPolicyController.php), [sync](../../../app/Services/AndroidPolicySync.php) | A01 | Dashboard incomplete, F03/F08 |
| 3 | Poll, dispatch, verified result, latest version check, retry and rollback | Partially Implemented | PASS for existing cases | [Policy sync](../../../app/Services/AndroidPolicySync.php), [policy API](../../../app/Http/Controllers/Api/AndroidPolicyController.php) | A01/A03 | Policy jobs lack explicit expiration and can return the same sent command, unlike APK jobs. Specify desired-state reconciliation versus command expiry and expose timeouts |
| 3 | Camera and unknown-source restriction, offline and compliance | Fully Implemented for supported modes | PASS automated | [ManagedPolicySync](../../../android-agent/app/src/main/java/com/company/deviceagent/ManagedPolicySync.kt), [policy tests](../../../tests/Feature/AndroidPolicyTest.php) | A01/A03/A21 | Both restrictions and rollback verified on AOSP. Phase 6 report modeling gaps, F04/F05 |
| 3 | Policy audit events | Fully Implemented | PASS automated | [Policy controller](../../../app/Http/Controllers/Admin/AndroidPolicyController.php), [AuditLog](../../../app/Models/AuditLog.php) | A01 | Audit pagination/metadata review at scale |
| 4 | Private APK upload, manifest identity, pinned signer, SHA-256 | Fully Implemented | PASS automated | [ApprovedAndroidApk](../../../app/Services/ApprovedAndroidApk.php), [enterprise app tests](../../../tests/Feature/AndroidEnterpriseAppsTest.php) | A01/A03 | Keep approved signers and toolchain configured in QA and production |
| 4 | Authenticated APK download and install/uninstall | Fully Implemented in supported Device Owner mode | PASS automated | [AndroidAppJobs](../../../app/Services/AndroidAppJobs.php), [EnterprisePackages](../../../android-agent/app/src/main/java/com/company/deviceagent/EnterprisePackages.kt) | A01/A03 | Silent behavior varies by package, user, OS and installer security rules. Fresh install and uninstall evidence is separately tracked below |
| 4 | Suspend/resume, catalog allowlist/blocklist, signer and recovery protection | Fully Implemented for approved APKs | PASS automated | [EnterpriseSecurity](../../../android-agent/app/src/main/java/com/company/deviceagent/EnterpriseSecurity.kt), [packages](../../../android-agent/app/src/main/java/com/company/deviceagent/EnterprisePackages.kt) | A01/A03 | Catalog allowlisting controls managed apps, not every unmanaged package on the device. Broader allowlisting requires a scope decision |
| 4 | Installed package/version inventory, device/group distribution history | Partially Implemented | PASS automated | [AppInventory](../../../android-agent/app/src/main/java/com/company/deviceagent/AppInventory.kt), [app controller](../../../app/Http/Controllers/Admin/AndroidAppController.php) | A01/A03/A13 | Group dispatch snapshots current members. Persistent assignments and reconciliation are absent |
| 4 | Screen capture restriction and consent protection | Fully Implemented in source | PASS for mocked session behavior | [Admin screen sessions](../../../app/Http/Controllers/Admin/ScreenSessionController.php), [device screen transport](../../../app/Http/Controllers/Api/DeviceScreenSessionController.php), [native enforcement](../../../android-agent/app/src/main/java/com/company/deviceagent/EnterpriseSecurity.kt) | A01/A02 | Test on a real session, including policy changes during sharing |
| 4 | USB data, Wi-Fi/Bluetooth configuration, install/uninstall restrictions | Fully Implemented on compatible Device Owner targets | PASS automated | [EnterpriseSecurity](../../../android-agent/app/src/main/java/com/company/deviceagent/EnterpriseSecurity.kt), [validation](../../../app/Services/AndroidPolicySettings.php) | A01/A03/A21 | Wi-Fi, Bluetooth, and app restrictions passed on AOSP. USB requires platform capability. Verify OEM controls/rollback and unsupported state UX |
| 4 | Credential complexity, maximum lock time and policy rollback | Fully Implemented for supported devices | PASS automated; physical NOT TESTED | [EnterpriseSecurity](../../../android-agent/app/src/main/java/com/company/deviceagent/EnterpriseSecurity.kt) | A01/A03 | Qualifying-credential acceptance deferred |
| 5 | App-specific grant/deny/default for camera, mic, location, contacts, phone, notifications | Fully Implemented for supported permissions and target packages | PASS automated | [Native permission management](../../../android-agent/app/src/main/java/com/company/deviceagent/ManagedRuntimePermissions.kt), [validation](../../../app/Services/AndroidExperienceSettings.php) | A01/A03 | Agent checks runtime permission declarations and sensor capability. Notification rules require Android 13+, and granting sensors varies by enrollment |
| 5 | Special permissions and device-wide vs application-specific camera | Unsupported for silent special grants; Fully Implemented policy validation | PASS automated | [Experience policy](../../../app/Services/AndroidExperienceSettings.php), [agent](../../../android-agent/app/src/main/java/com/company/deviceagent/ManagedRuntimePermissions.kt) | A01 | Accessibility and MediaProjection consent remain platform-controlled |
| 5 | Single-app, multi-app kiosk and Lock Task features | Fully Implemented in source | PASS automated | [ManagedKiosk](../../../android-agent/app/src/main/java/com/company/deviceagent/ManagedKiosk.kt) | A01/A03/A14/A19/A20 | Pilot works on SDK 31+ by policy; evaluate OEM UI and recovery |
| 5 | Local recovery, remote exit, boot/crash restore, rollback and offline window | Partially Implemented | PASS for fixtures and local test logic | [ManagedKiosk](../../../android-agent/app/src/main/java/com/company/deviceagent/ManagedKiosk.kt), [recovery](../../../app/Services/AndroidKioskRecovery.php) | A01/A03/A19/A20 | Local, remote and reboot recovery passed on AOSP. Lease reporting and crash/OEM acceptance remain open, F04 |
| 5 | Missing/suspended app, permissions conflicts and assignment precedence | Fully Implemented for configured rule set | PASS automated | [Experience settings](../../../app/Services/AndroidExperienceSettings.php), [kiosk controller](../../../app/Http/Controllers/Admin/AndroidPolicyController.php) | A01/A03 | Editor concurrency and preserving existing settings, F03 |
| 6 | Windows 401 reset and clean re-enrollment | Partially Implemented | PASS helper; service NOT TESTED | [Agent](../../../agent-node/agent.js), [loopback test](../../../agent-node/test_401_reset.js) | A02 | Service/custom storage mismatch. F01 |
| 6 | Explicit uninstall and prolonged-offline alerts | Partially Implemented | PASS for sequential fixtures | [Endpoint](../../../app/Http/Controllers/Api/DeviceEnrollmentController.php), [scheduler](../../../routes/console.php), [alert model](../../../app/Models/SecurityAlert.php) | A01 | Atomic dedupe and outage lifecycle, F06 |
| 6 | Compliance view and CSV, managed audit CSV, RBAC | Partially Implemented | PASS bounded cases | [ReportController](../../../app/Http/Controllers/Admin/ReportController.php), [CsvExportService](../../../app/Services/CsvExportService.php) | A01/A07/A08 | Full compliance data is hydrated. Event-type and observed-state labels need work, F04/F05 |
| 6 | Kiosk lease expiry, renewal and timestamp | Partially Implemented | PASS timestamp fixtures | [Kiosk recovery](../../../app/Services/AndroidKioskRecovery.php), [compliance](../../../app/Services/AndroidPolicySync.php) | A01 | Issued lease may look like active kiosk. F04 |
| 6 | Asset codes and dynamic Zone/Location masters | Fully Implemented as shared masters | PASS tested CRUD constraints | [Placement CRUD](../../../app/Http/Controllers/Admin/PlacementMasterController.php), [FK migration](../../../database/migrations/2026_12_10_000002_create_zone_and_location_masters.php), [asset migration](../../../database/migrations/2026_12_11_000001_add_asset_code_to_devices_table.php) | A01/A09/A10 | Shared ownership and collision semantics require sign-off, F07 |
| 6 | Audit schema mismatch | Fully Implemented | PASS | [Migration](../../../database/migrations/2026_11_28_000009_create_audit_logs_table.php), [AuditLog](../../../app/Models/AuditLog.php) | A01, A04 forward | Nullable `user_id`, nullable JSON `meta` and model `user()` align. Legacy production schema not accessed |
| 6 | Dashboard workflow, status/details, versions and policy recovery | Partially Implemented | PASS available page loads | [Enterprise page](../../../resources/views/admin/apps/android-enterprise.blade.php), [experience form](../../../resources/views/admin/apps/android-experience.blade.php), [managed detail](../../../resources/views/admin/devices/android-management.blade.php) | A06–A10 | Group/version/rollback/retry and fleet navigation, F03/F08 |
| All | Legacy Android/Windows enrollment, online/offline and hardware telemetry | Fully Implemented | PASS automated | [Enrollment and heartbeat](../../../app/Http/Controllers/Api/DeviceEnrollmentController.php), [Windows agent](../../../agent-node/agent.js), [Android agent](../../../android-agent/app/src/main/java/com/company/deviceagent/AgentService.kt) | A01/A02/A03 | Live Windows and physical Android acceptance deferred |
| All | Current application/activity, installed apps and app usage reports | Fully Implemented | PASS automated | [Windows agent](../../../agent-node/agent.js), [Android agent](../../../android-agent/app/src/main/java/com/company/deviceagent/AgentService.kt), [Reports](../../../app/Http/Controllers/Admin/ReportController.php) | A01/A02/A03 | Device-specific background and accessibility behavior pending |
| All | Browser visits and downloads | Fully Implemented for supported sources | PASS automated | [Browser API](../../../app/Http/Controllers/Api/BrowserActivityController.php), [Android browser](../../../android-agent/app/src/main/java/com/company/deviceagent/WorkBrowserActivity.kt), [browser tests](../../../tests/Feature/MobileBrowserActivityTest.php) | A01 | Does not provide unrestricted arbitrary browser history |
| All | Remote lock/unlock, restart, commands and alerts | Fully Implemented for supported device actions | PASS automated | [Command admin](../../../app/Http/Controllers/Admin/DeviceCommandController.php), [AgentService](../../../android-agent/app/src/main/java/com/company/deviceagent/AgentService.kt), [Windows agent](../../../agent-node/agent.js) | A01/A02/A03 | Android unlock cannot bypass OS credentials. Device Owner reboot and real OS policy behavior pending |
| All | Live screen with consent and RustDesk remote support | Fully Implemented for current supported paths | PASS backend and IPC; live NOT TESTED | [Screen consent](../../../app/Http/Controllers/Api/DeviceScreenSessionController.php), [remote support](../../../app/Services/RemoteSupport.php), [screen tests](../../../tests/Feature/ScreenViewingTest.php) | A01/A02 | Handshake uses consent and bearer scope. Screen capture restrictions and real Windows frame transport still require live verification |
| All | Legacy reports, auth and access control | Fully Implemented for existing scope | PASS automated | [Admin route middleware](../../../routes/web.php), [organization tests](../../../tests/Feature/OrganizationDeviceIsolationTest.php) | A01 | Confirm ownership rule for unbound assets and reports |
| Original | Arbitrary special grants, arbitrary credential unlock | Unsupported | NOT TESTED | [Permission settings](../../../app/Services/AndroidExperienceSettings.php), [DPM reference](https://developer.android.com/reference/android/app/admin/DevicePolicyManager) | Android platform rules | Keep system consent and device credential as required |
| Original | Remote wipe for this custom DPC pilot | Not Implemented as a pilot enterprise action | NOT TESTED | [Admin commands](../../../app/Http/Controllers/Admin/DeviceCommandController.php), [agent](../../../android-agent/app/src/main/java/com/company/deviceagent/AgentService.kt) | Source review | Keep disabled during QA. Legacy guarded functionality is outside pilot verification |

## Database, API and integration review

- The five current DPC migrations add policies/immutable versions, group/direct assignments, private APK metadata and device app version data, kiosk recovery, confirmation and lease timestamps. Policy versions have a unique policy/version pair. Private APK identity has a unique organization/package/version tuple. Device assignments are keyed by enrolled device. Related FKs constrain references, but group, policy and assignment tenant consistency is enforced by application checks rather than composite cross-table constraints. Review that invariant for import and maintenance paths. Existing `audit_logs` has indexes for action and creation time. The new JSON organization audit selector lacks a dedicated indexed tenant field. See [policy migration](../../../database/migrations/2026_12_24_000001_create_android_policies.php), [APK migration](../../../database/migrations/2026_12_24_000002_extend_android_application_management.php) and [audit migration](../../../database/migrations/2026_11_28_000009_create_audit_logs_table.php).
- `/api/v1/devices/android-management/prepare` and `/enroll` validate a managed HTTPS ticket. The successful enrollment response issues device credentials and preserves the assigned device identity. Authenticated `/heartbeat` updates ownership, capabilities and last-management synchronization. App downloads are private and tied to a live command, device, approved signer and stored package. The production Android trust configuration rejects cleartext. The emulator-specific CA is build-time, debug-only, and host-scoped. [API routes](../../../routes/api.php) and [Gradle configuration](../../../android-agent/app/build.gradle.kts).
- Policy sync accepts a protocol identifier. The response contains `command` (or null) and, for protocol 3 with both feature gates enabled, `kiosk_authorization`. Results contain observed settings, failure flag and optional granular experience errors. APK sync returns a per-device job. Its result reports observed install state, signature match, version and suspension as appropriate. Policy jobs are desired-state reconciliations and successful snapshots are periodically refreshed. On APK jobs the sent/expiry gate prevents unsafe blind retries; manual remediation needs to reconcile the device if a terminal result is lost. Policy success reporting uses authenticated agent readback, not hardware attestation. [Policy sync](../../../app/Services/AndroidPolicySync.php), [policy API](../../../app/Http/Controllers/Api/AndroidPolicyController.php), [APK jobs](../../../app/Services/AndroidAppJobs.php).
- Versioned policy takes precedence over a group policy when an explicit device policy exists. Kiosk and app policies have eligibility/conflict rules. The legacy catalog and policy-profile paths remain distinct and must remain distinguishable in the UI so operators do not assume the same integrity, delivery or verification guarantees. Dashboard forms for items exercised link to real controllers. Results shown for full-inventory scale and workflow completeness remain limited by F03, F04, F05 and F08. [Admin routes](../../../routes/web.php), [enterprise page](../../../resources/views/admin/apps/android-enterprise.blade.php).
- Android management currently has an API 31+ product gate even where platform primitives exist earlier. Native per-app permissions rely on Device Owner and the managed package declaring a supported runtime permission. Android 12+ sensor behavior is provisioning-sensitive, Android 13+ gates notifications, and Android 14 introduces newer reporting and installer behaviors. Lock Task differs from screen pinning. Install confirmation behavior is subject to Android and installer/package conditions. [DPM reference](https://developer.android.com/reference/android/app/admin/DevicePolicyManager), [Android 12 enterprise changes](https://developer.android.com/work/versions/android-12), [Lock Task guide](https://developer.android.com/work/dpc/dedicated-devices/lock-task-mode), [PackageInstaller reference](https://developer.android.com/reference/android/content/pm/PackageInstaller.SessionParams).

## Verified route families and coverage limits

| Flow | Active endpoints | Checks and payload |
|---|---|---|
| Admin provisioning | `GET /admin/devices/{device}/android-management`, `POST .../ticket` | Session auth, administrator and organization authorization, scoped device binding; QR carries the one-time provisioning material. A01 verifies lifecycle. |
| Device provisioning and liveness | `POST /api/v1/devices/android-management/prepare`, `POST .../enroll`, `POST .../heartbeat` | Managed transport is HTTPS, ticket is hashed/single-use, records are verified by device identity and authenticated heartbeats. A11 exercised the already-enrolled native path. |
| Policy admin | `/admin/android-policy/{organization}/policies`, `/groups`, `/devices/{device}/assignment`, `/compliance` | Session/CSRF and membership checks, normalized settings, versioning and rollback routes, direct/group assignment and authorized results. A01 exercises writes; A06–A08 rendered current dashboard pages. |
| Policy delivery and kiosk exit | `POST /api/v1/devices/android-policy/sync`, `POST .../commands/{command}/result`, `POST .../kiosk-exit` | Bearer device scope, HTTPS and feature gates; responses carry desired/observed state and optional kiosk lease. A11–A14 exercised native delivery. |
| Approved app distribution | `/admin/android-apps/{organization}` and `/{app}/commands`, device-side `/api/v1/devices/android-apps/sync`, `/{command}/download` and `/{command}/result` | Admin tenant membership, trusted uploads, authenticated device dispatch/download, digest/signature and package-state verification. A01 and A13 exercised fixture and native variants. |
| Governance | `GET /admin/reports/android-compliance` and `/android-kiosk-audit`, with `?export=csv` | Role and membership filters. A07/A08 confirm authenticated response; A01 checks tenant and bounded-size exports. |

The audit covers the original Custom DPC plan in the project discussion and the Phase 6 requirements supplied for this audit. Emulator coverage is Android 14 AOSP. Production-scale data, non-default OEM behavior and live Windows agents require the qualification phase. [Web route source](../../../routes/web.php) and [device API route source](../../../routes/api.php).

## Additional source review and evidence

### Command timing and dashboard accuracy

The APK queue's expiry check runs on enqueue, poll or result, so a device that stays offline can have an overdue item displayed as pending until one of those paths runs. The policy queue intentionally reoffers a sent desired state while awaiting verification, but it records no explicit timeout. Define observable pending, dispatched, timed-out and reconciled states and test what the dashboard shows without requiring another heartbeat. [APK jobs](../../../app/Services/AndroidAppJobs.php#L122) and [policy dispatch](../../../app/Services/AndroidPolicySync.php#L62).

Kiosk output currently exposes a mode label and aggregate app/permission status. It lacks a durable per-app readback payload for operators to confirm the actually installed allowlist and Lock Task flags after a failure or device restart. Policy removal and local recovery are implemented; immutable versions and the latest-version check are useful safeguards, but applying OS changes and posting a database command result remain separate operations. An interrupted or partial application needs explicit recovery testing. [Kiosk Agent](../../../android-agent/app/src/main/java/com/company/deviceagent/ManagedKiosk.kt), [outcome API](../../../app/Http/Controllers/Api/AndroidPolicyController.php), [compliance](../../../app/Services/AndroidPolicySync.php#L136).

### Supplemental dashboard and rollback cases

| ID | Expected | Actual | Status |
|---|---|---|---|
| A15 | Device detail exposes the asset-code control | A real device-detail response from the isolated fixture displayed the asset-code section. Mutation and uniqueness were verified in A01. | PASS |
| A16 | Security alerts page loads | The isolated fixture returned the actual alert report. Classification and sequential dedupe are verified separately by A01. | PASS |

[Dashboard HTTP results](logs/A15_A16_dashboard.txt).

![A15 verified asset-code controls](screenshots/A15_Asset_Code.png)

![A16 verified agent security alert report](screenshots/A16_Agent_Alerts.png)

## Current isolated dashboard evidence

The pages below were served by the current Laravel code using an isolated copy of the disposable QA fixture and a certificate- and hostname-verified localhost HTTPS connection. The screenshots are redacted Chrome renderings of the genuine HTML responses. The captured records are test fixtures. These GET checks prove routing/rendering and export responses. Server-side mutation scenarios are covered where indicated by A01 or the emulator cases.

| ID | Expected | Actual | Status |
|---|---|---|---|
| A06 | Authenticated organization administrator can load app catalog, security, permission and kiosk section | HTTP 200, response contains the real form and sections | PASS |
| A07 | Compliance view renders and authorized CSV returns | HTTP 200 for both; fixture CSV has header plus one record | PASS |
| A08 | Policy/kiosk audit view renders and authorized CSV returns | HTTP 200 for both; fixture CSV has 148 lines | PASS |
| A09 | Zones management page loads | HTTP 200, real Blade page | PASS |
| A10 | Locations management page loads | HTTP 200, real Blade page | PASS |

[Sanitized dashboard and CSV terminal results](logs/A06_A10_dashboard.txt).

![A06 verified application, security, permission and kiosk dashboard](screenshots/A06_Enterprise_Apps_And_Experience.png)

![A07 verified compliance dashboard](screenshots/A07_Android_Compliance.png)

![A08 verified kiosk and policy audit dashboard](screenshots/A08_Android_Kiosk_Audit.png)

![A09 verified Zones dashboard](screenshots/A09_Zones.png)

![A10 verified Locations dashboard](screenshots/A10_Locations.png)

## Android 14 native verification

The current source was assembled again as a debug APK for the disposable AOSP emulator, using a scoped QA CA and the existing HTTPS emulator endpoint. The APK was installed as an update to the already managed application. This exercised the real Kotlin agent and authenticated managed device API. No release APK or physical device was involved.

| ID | Expected | Actual | Status |
|---|---|---|---|
| A11-1 | Older QA fixture serves the current policy API | It initially returned HTTP 500. The fixture copy showed the kiosk lease migration had not been applied to the older emulator database. Forward migration completed and the same endpoint responded during the native rerun. | FAIL before fixture upgrade, PASS after |
| A11-2 | Trusted debug APK builds, updates the existing managed emulator and reports a baseline | Build and ADB update passed. Laravel recorded the native baseline policy result as compliant. This proves reuse of the managed session and authenticated sync with existing credentials. | PASS |
| A11-3 | Android 14 Setup Wizard runs QR provisioning from a reset or freshly created AVD | Existing owner and enrollment were reused for the audit. No fresh QR Setup Wizard cycle ran. | NOT TESTED |
| A12 | The agent applies deny, grant and default to an approved app | All three requests reported compliant. Android package readback independently confirmed granted camera, microphone and fine location. | PASS |
| A13-1 | Private approved APK install and package suspension/resumption reach verified terminal states | A fresh install of the second QA package completed. Block and unblock each reached success through native readback. | PASS |

[Current test APK build](logs/A11_emulator_trusted_debug_build.txt), [fixture forward migration](logs/A11_emulator_fixture_upgrade.txt) and [native results, including initial failed attempts](logs/A11_A14_native.txt). A second attempt also stopped when the temporary harness initially treated a normal missing-package exit as an error. The successful rerun handles that return value.

![A12 emulator screen showing actual permissions granted to an approved QA app](screenshots/A12_Emulator_Runtime_Grants.png)

![F02 terminal showing the exact missing indexed-column rollback error](screenshots/F02_SQLite_Rollback_Failure.png)

[A17 SQLite schema and referential integrity check](logs/A17_sqlite_schema.txt) reported zero foreign key violations on the disposable post-upgrade fixture. [A18 Git snapshot](logs/A18_git_snapshot.txt) records the audit branch and working-tree state.

### Additional observed Android results

| ID | Expected | Actual | Status |
|---|---|---|---|
| A13-2 | Remove the approved test app and reinstall it | Native PackageInstaller command handling reported success for both operations. Independent Android package lookup confirmed absence after uninstall and presence after reinstall. | PASS |
| A14-1 | Single-app and multi-app kiosk actually enter Lock Task | Android ActivityManager reported `LOCKED` in both scenarios. The multi-app launcher displayed both approved QA apps and the administrator exit control. | PASS |
| A14-2 | Remote deactivation is acknowledged by Android and normal mode can be applied | Laravel reported `kiosk_exited` after native deactivation for both modes and subsequently `compliant` for the `off` policy. The retained previous result can still display `single`, illustrating the difference between historical observation and current exit status. | PASS for deactivation; reporting gap F04 |

![A14 actual Android single-app kiosk](screenshots/A14_Emulator_single_Kiosk.png)

![A14 actual Android multi-app kiosk](screenshots/A14_Emulator_multi_Kiosk.png)

### Guarded destructive action

The pilot denies or gates legacy wipe in the admin command controller, and wipe was outside audit execution. The legacy Android implementation reports success before calling the OS wipe method. That source behavior must stay out of pilot and production enablement until product semantics distinguish accepted/started from any safely verifiable outcome. [Admin command gate](../../../app/Http/Controllers/Admin/DeviceCommandController.php), [Android command handler](../../../android-agent/app/src/main/java/com/company/deviceagent/CommandHandler.kt#L139).

## Emulator recovery and enforcement follow-up

| ID | Expected | Actual | Status |
|---|---|---|---|
| A19 | Invalid local code retains Lock Task offline. Valid administrator code restores navigation offline and the agent confirms exit to Laravel after reconnect. | Final retest in airplane mode observed both outcomes. Laravel then reached `kiosk_exited`. The first harness attempt used stale dialog coordinates. The second sampled the previous `compliant` state too early. The final retest waited for the exit state on the same policy version. | PASS |

[All recovery attempts and capture timestamps](logs/A19_A20_kiosk_recovery.txt).

![A19 actual emulator recovery entry screen](screenshots/A19c_Emulator_Kiosk_Recovery_Home.png)

![A19 actual emulator administrator exit dialog before credential entry](screenshots/A19c_Emulator_Offline_Recovery_Dialog.png)

### A20 restart and immutable kiosk rollback

A single-app kiosk entered native Lock Task before an ADB reboot of the disposable emulator. Android returned to its normal managed lock screen and Laravel recorded the exit. Publishing the off version was compliant. Rolling back published a new version, and native readback and ActivityManager confirmed that single-app Lock Task applied again. A final remote exit was confirmed by Laravel. **PASS.** The final restart and rollback trace appears in [A19/A20 native output](logs/A19_A20_kiosk_recovery.txt).

![A20 actual managed Android keyguard after emulator reboot](screenshots/A20_Emulator_After_Kiosk_Reboot.png)

![A19–A20 actual terminal recovery and rollback output](screenshots/A19-A20_Native_Kiosk_Recovery_And_Rollback.png)

### Severity notes for release operations

- Clearing enterprise feature flags during an active policy does not itself clear restrictions already stored by Android. The Agent returns when managed policy sync fails, while Laravel can suppress delivery of extended snapshots when feature gates or protocol capability are missing. A release operator needs a documented sequence to issue and confirm an off/rollback version before disabling the delivery feature. Verify this during Phase 7 on managed devices coming out of an outage. [Sync controller](../../../app/Http/Controllers/Api/AndroidPolicyController.php), [effective policy delivery](../../../app/Services/AndroidPolicySync.php), [Android Agent application](../../../android-agent/app/src/main/java/com/company/deviceagent/ManagedPolicySync.kt).
- Windows `node --check` passed for both `agent.js` and `session_helper_agent.js`. The conflict marker scan found none in those files. IPC and fixture capture regression pass. An actual consent-to-frame Windows session remains deferred. [Windows session helper](../../../agent-node/session_helper_agent.js), [Windows suite log](logs/A02_windows.txt).

### A21 native Android security controls and rollback

**PASS on Android 14 AOSP.** The device reported the observed camera and screen capture restrictions, unknown-source restriction, Bluetooth and Wi-Fi configuration restrictions, and app installation and uninstallation restrictions as enabled. A version rollback cleared all seven and returned a compliant readback. USB data signaling changes and qualifying password complexity were outside this native run. See [A21 terminal output](logs/A21_native_security.txt).

![A21 actual Android security verification and rollback results displayed in Windows Terminal](screenshots/A21_Native_Security_Policy.png)

## Deferred acceptance

| Scope | Status | Required evidence later |
|---|---|---|
| Authorized signed release APK and QA HTTPS from Honor Pad 9 | NOT TESTED | Authorized signing identity match, release signature and actual tablet download with certificate verification |
| Honor Pad 9 QR provisioning, physical Device Owner, and physical feature acceptance | NOT TESTED | Approved test-device setup, successful Setup Wizard completion, enrollment heartbeat and complete acceptance matrix |
| Google custom DPC production eligibility | BLOCKED pending confirmation | Document eligibility for the precise provisioning/distribution route. Google says new registrations for custom DPCs using the Google Play EMM API are closed. AOSP development provisioning does not establish approval for a production route. [Google enrollment registration](https://developers.google.com/android/work/play/emm-api/register) |
| Live Windows sharing and native RustDesk acceptance | NOT TESTED | Real endpoint consent, frame transport, deny, stop and disconnect behavior |
| Password complexity with a qualifying credential | NOT TESTED | Confirm qualifying credential, actual compliance, rollback and normal recovery |
| Non-default OEMs and Android versions, production-equivalent schema upgrade | NOT TESTED | Multi-version device matrix and database-engine matched copy |

## Readiness and next phase

Phases 1–6 are substantially implemented, with gaps in production service recovery, full reversal of database migrations, policy editing safety, fleet reporting, kiosk state and dashboard workflows. The original full requirements are therefore incomplete. Some missing work consists of additional acceptance tests, but the source findings require fixes first. The current workspace does not establish who authored the missed items. Existing automated authorization and consent coverage is successful. No unconditional cross-organization bypass for managed devices was confirmed during this audit. Shared legacy device scope and placement masters still need an explicit ownership decision.

1. Correct Windows service data-path/authorized re-enrollment behavior and the indexed-column rollback failure. Add tests that use the actual service reset path and an isolated full database round trip.
2. Fix policy edit concurrency and kiosk lease/observed-state semantics. Verify local and remote recovery, restart/crash recovery, timeout, policy conflict and rollback on Android before fleet use.
3. Complete the dashboard policy lifecycle and fleet views. Paginate/stream appropriately, make alerts incident-based, resolve placement ownership and define persistent group application reconciliation if required.
4. Phase 7 should be release qualification after these gates. Run migration and rollback on the deployment database engine using isolated data, repeat authorization/tenant/API tests and native Android enforcement/recovery under realistic online/offline conditions, and obtain approvals for platform eligibility and all deferred physical-site validation. Record signed artifacts, dashboard evidence, device results and release acceptance in a traceable checklist.

Only audit documentation and test evidence were written in the workspace. Previous phase reports and screenshot assets were retained. No Phase 7 implementation was started.
## Phase 6.1 correction and retest addendum

The findings, test results and screenshots above record the original audit. Phase 6.1 corrected the indexed-column SQLite rollback failure and an additional MariaDB catalog dependency, Windows service-mode credential cleanup and authorized re-enrollment, concurrent policy editing, kiosk lease/enforcement reporting, compliance export scaling, alert incident deduplication, and the missing browser policy lifecycle actions.

Fresh results include 172 Laravel tests with 2,156 assertions, 21 Android unit tests and a successful debug APK build, Windows and RustDesk IPC regressions, a native Windows DPAPI service-mode credential lifecycle, and SQLite and MariaDB migration round trips. The concurrent alert test recorded one active incident and one audit entry for six workers. Native Android 14 verified pending and confirmed kiosk status, remote exit, offline administrator recovery, reboot recovery and rollback. The previous audit remains available above with the original failures and limits.

Phase 7 remains approval-gated and should be release qualification. The exact production database version, signed release APK, production provisioning eligibility, Honor Pad 9 acceptance, qualifying password complexity and live Windows screen-sharing tests remain pending. Shared placement ownership and persistent group application reconciliation remain separate scope decisions.

[Phase 6.1 corrections, full feature matrix and fresh evidence](../phase-6-corrections/PHASE_6_CORRECTIONS_AND_RETESTING_REPORT.md)

