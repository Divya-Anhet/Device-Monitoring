# Phase 3 Custom Android DPC implementation and testing

## Scope and merged baseline

The workspace initially matched remote `main` at `46712961` (PR #23). Its tree matched the Phase 2 PR head `925afe96`. The pre-change Laravel run passed 157 tests and the Android unit task succeeded. Phase 2’s authorized enrollment, organization isolation, Android Device Owner and Windows fixes remained in the merged tree. Release signing, Honor Pad 9 QR setup and live Windows screen sharing remain unverified.

Phase 3 keeps the current Android application and package, Laravel organizations, device enrollment and bearer credentials, web login and command history. Native restrictions are separate from legacy monitoring policies, screen sharing, consent, remote support and Windows commands. Phase 3 requires both `ANDROID_MANAGEMENT_ENABLED=true` and `ANDROID_POLICY_MANAGEMENT_ENABLED=true`. The new flag defaults to false.

## Implementation

- Organization members with the existing `super_admin` role can publish, edit, read, assign and recover policy. An edit appends a version. Rollback copies an earlier snapshot into a new version. Policy snapshots are immutable through these APIs.
- A managed device can belong to one group and have one direct policy. Direct assignment takes precedence. All assigned devices target the latest published version of their effective policy. Removing both assignment sources queues the default settings for a previously managed device.
- The agent uses `DevicePolicyManager.setCameraDisabled` and `addUserRestriction` or `clearUserRestriction` for `DISALLOW_INSTALL_UNKNOWN_SOURCES`. Android reports effective state through `DevicePolicyManager.getCameraDisabled` and `UserManager.hasUserRestriction`. Android API 31 or newer, active Device Admin and verified Device Owner status are required. Unmanaged devices and devices that lost ownership cannot receive a policy command. [Android camera policy](https://developer.android.com/reference/android/app/admin/DevicePolicyManager#setCameraDisabled(android.content.ComponentName,boolean)) [Android unknown-source restriction](https://developer.android.com/reference/android/os/UserManager#DISALLOW_INSTALL_UNKNOWN_SOURCES)
- Assignment and version are durable desired state. The queue materializes the current desired state into the existing `device_commands` table when the device checks in. This avoids dispatching superseded versions to previously offline devices. Existing command history shows the same command ID through `pending`, `sent`, and `success` or `failed`. The legacy delivery/result endpoints exclude these commands. A delivered command can be redelivered with the same ID until a result arrives. A newer desired version supersedes an outstanding command and rejects its late result. Duplicate results for the latest completed command return success without rewriting it.
- A policy result is compliant only after the agent reports both observed settings and Laravel compares them to the desired snapshot. The admin compliance API includes desired version and policy, current group and direct assignment, latest result and last management heartbeat. It distinguishes `unassigned`, `unsupported`, `offline`, `pending`, `dispatched`, `compliant` and `noncompliant`. A report older than five minutes counts as offline. A successful current snapshot is rechecked after 15 minutes on a subsequent poll. Failed applications require an authorized retry or changed desired version.
- The admin API uses HTTPS, existing session authentication and CSRF protection on mutations, and organization membership. Device policy APIs use HTTPS and the enrolled device bearer. Device synchronization also checks the live enrollment record and recent management heartbeat. Audit actions include publication, rollback, group creation, assignment, retry and execution result. Policy audit data is filtered by organization in the shared audit log and export.

## Database

`2026_12_24_000001_create_android_policies.php` creates `android_policies`, `android_policy_versions`, `android_policy_groups` and `android_policy_devices`. Policies and groups link to the Phase 2 organization. Versions have a unique policy/version pair and an author. Device assignments link to the Phase 2 enrollment, optional group and direct policy. Existing device records, tokens, and command columns are reused. Migration and tests ran on isolated SQLite.

## Administrative HTTPS API

All paths below are relative to `/admin/android-policy`. Use a signed-in Super Admin session, send `Accept: application/json`, and attach the page CSRF token to the POST or PUT requests. `{org}` is the UUID from the organization discovery endpoint. `{device}` is the numeric device record ID.

| Method and path | Request and response |
|---|---|
| `GET /organizations` | Returns authorized organization IDs and names. |
| `GET /{org}` | Returns separately paginated policies and groups. |
| `POST /{org}/policies` | `{"name":"Pilot","settings":{"disable_camera":true,"block_unknown_sources":true}}` returns HTTP 201 with ID, name, version and settings. Both settings are required. |
| `PUT /{org}/policies/{policy}` | Same body as create. Returns HTTP 200 and the new version. |
| `GET /{org}/policies/{policy}/versions` | Returns paginated immutable settings snapshots, latest first. |
| `POST /{org}/policies/{policy}/rollback` | `{"version":1}` returns HTTP 200 and the newly published version containing version 1 settings. |
| `POST /{org}/groups` | `{"name":"Pilot devices"}` returns HTTP 201 with group ID. |
| `PUT /{org}/groups/{group}/assignment` | `{"policy_id":1}` assigns a policy. `null` clears the group policy. |
| `PUT /{org}/devices/{device}/assignment` | `{"policy_id":null,"group_id":1}` assigns/inherits the group. Non-null `policy_id` overrides the group. Both keys are required. Both `null` clear the assignment. |
| `GET /{org}/compliance` | Paginated device and command status, desired policy and version, last management check-in and observed result. |
| `POST /{org}/devices/{device}/retry` | Retries a failed current snapshot. Returns HTTP 202 with the queued command ID. |

Unauthorized organization/object access returns 404. HTTPS is required. Incompatible assignment or invalid input returns 422. Retry without a current failed command returns 409.



## Device API and operating procedure

| Method and path | Request and response |
|---|---|
| `POST /api/v1/devices/heartbeat` | Existing authenticated Phase 2 request. For enabled, checked-in Device Owners, `android_management.policy_sync` is `true` alongside the enrollment state. |
| `POST /api/v1/devices/android-policy/sync` | `{}` with the existing enrolled bearer. Returns `{"command":null}`, or a command with `id`, `version_id`, `version` and the two boolean `settings`. A clear operation uses null version fields and false settings. |
| `POST /api/v1/devices/android-policy/commands/{command}/result` | `{"operation_failed":false,"observed":{"disable_camera":true,"block_unknown_sources":true}}`. Unreadable values are null and count as noncompliant. Accepted or duplicate current results return 204. A different device's command returns 404. Superseded or unsent results return 409. |

1. On the Windows laptop, use an isolated Laravel test database and trusted test HTTPS origin. Apply migrations with `php -d extension=intl artisan migrate`. Set both flags in the lab process only. Use the Phase 2 setup for the disposable Device Owner emulator and the approved origin. No physical reset or release signing is required for this development path.
2. Sign in to the local Laravel dashboard with an authorized Super Admin. Read `GET /admin/android-policy/organizations`, then open the org API path. Use your signed-in browser session for writes. From the browser’s developer console on the local dashboard, a JSON request can use `const csrf = document.querySelector('meta[name=csrf-token]')?.content ?? document.querySelector('input[name=_token]').value;`. Include `Content-Type: application/json`, `Accept: application/json` and `X-CSRF-TOKEN: <csrf>`. Use test IDs and values. Keep cookies and credentials out of captures.
3. Create a policy, add a group if needed, and assign a test device. Leave the app open or wait for its scheduled heartbeat. Use `GET /{org}/compliance` to verify the actual observed restrictions, then inspect the existing **Reports → Command History** and **Audit Logs**.
4. To recover, roll back to a recorded version, remove the assignment, or retry a failed current command from the same org API. Wait for successful post-change readback. Device connectivity and Device Owner privileges are required to remove an applied restriction. Before turning the feature off, first complete any required rollback or unassignment while the agent can still synchronize.

## Files created and modified

| Area | Files |
|---|---|
| Backend additions | `app/Http/Controllers/Admin/AndroidPolicyController.php`, `app/Http/Controllers/Api/AndroidPolicyController.php`, `app/Services/AndroidPolicySync.php`, `database/migrations/2026_12_24_000001_create_android_policies.php` |
| Backend integration | `.env.example`, `config/android_management.php`, `routes/web.php`, `routes/api.php`, `app/Http/Controllers/Api/DeviceEnrollmentController.php`, `app/Http/Controllers/Admin/AuditLogController.php`, `app/Models/DeviceCommand.php` |
| Android | New `ManagedPolicySync.kt` and `ManagedPolicySyncTest.kt`. Updated `AgentService.kt` and `Api.kt` under `android-agent/app/src/main/java/com/company/deviceagent/`, and `android-agent/app/src/main/res/xml/device_admin.xml`. |
| Tests and artifacts | `tests/Feature/AndroidPolicyTest.php`, this report, and `docs/testing/phase-3/logs/` and `docs/testing/phase-3/screenshots/`. |

## Known limitations and pending verification

- One group per device. The APIs expose policy and compliance data within the existing admin session. A dedicated policy editing dashboard is outside this backend phase.
- The policy set currently covers camera and the managed Android user’s unknown-source setting. Android documents that the latter excludes ADB and trusted app stores. The effective state can also reflect another policy authority. Application distribution, runtime permission policies, kiosk controls and other enterprise restrictions remain outside this phase. [Android unknown-source scope](https://developer.android.com/reference/android/os/UserManager#DISALLOW_INSTALL_UNKNOWN_SOURCES)
- Offline devices retain the last applied restrictions until the next successful check-in. Older agents that do not implement this policy API can continue monitoring but cannot apply a Phase 3 policy. Server compliance reflects the device’s authenticated readback. This is not a hardware-backed attestation.
- Authorized release APK signing and verification, production QR eligibility, physical Honor Pad 9 deployment and live Windows screen sharing remain pending. The emulator was already Device Owner through development provisioning. Phase 4 remains paused for review.



## Test results and genuine evidence

| ID | Expected | Actual and status |
|---|---|---|
| P301 | Apply the Phase 3 migration without changing Phase 2 enrollment records. | **PASS.** The new migration ran on a copy of the disposable Phase 2 SQLite fixture. The original device enrollment remained usable. [Migration transcript](logs/P301_migration.txt) |
| P302 | Android tests and the final lab APK build pass. | **PASS.** 17 JVM tests, zero failures or errors. The final debug APK built and was installed on AOSP Android 14. [Gradle transcript](logs/P302_android.txt) [Test counts](logs/P302_android_counts.txt) |
| P303 | A native Device Owner receives assigned policy and reports matching readback. Authorized rollback clears both restrictions. | **PASS.** Confirmed group assignment over verified HTTPS. With the final APK, version 6 enabled both restrictions and version 7 restored both to false. Laravel showed compliant only after each real authenticated device result. A second organization’s signed-in Super Admin received HTTP 404 for the compliance endpoint. [Native trace](logs/P303_native_policy.txt) |
| P304 | Existing Windows regression and remote-support IPC suites pass. | **PASS, automated.** Setup, activity, lock, screen-view and IPC suites exited 0. No live Windows sharing session was performed. [Windows transcript](logs/P304_windows.txt) |
| P305 | Complete Laravel regressions and policy tests pass. | **PASS.** 159 tests, 1,966 assertions. Phase 3 tests exercised direct-over-group resolution, offline status, policy replacement and rollback, duplicate/stale reports, retry, HTTPS, and tenant/device boundary rejection. [Laravel transcript](logs/P305_laravel.txt) |
| P307 | Verify signed release and run on physical Android and live Windows. | **NOT TESTED.** The final APK used the existing debug signing configuration on the lab emulator. The signed release, Honor Pad 9 and live Windows verification remain pending. |

The first emulator rollback returned noncompliant because Android’s per-admin camera getter returned false while effective camera restriction remained true. The agent now calls the setter before effective-state readback. An authorized retry cleared both restrictions. A fresh apply-and-rollback cycle passed on the final APK. The initial Laravel run hit a duplicate employee fixture ID after the new tests advanced the shared factory counter. The new tests use independent fixture employees and the full rerun passed. [Camera readback and recovery](logs/P303_native_policy.txt) [Initial Laravel run](logs/P305_initial_laravel.txt)

The screenshots below show the actual lab emulator and recorded command output in PowerShell, with capture timestamps. The Android settings attempt reached the managed lock screen. Enforcement evidence comes from native readback and the HTTPS compliance API. The Device Agent screenshot confirms that the final APK retained its Device Owner enrollment after rollback.

| Screenshot | Evidence |
|---|---|
| P301 migration | ![P301 SQLite migration](screenshots/P301_Local_SQLite_Migration.png) |
| P302 Android test and build | ![P302 Android test and build output](screenshots/P302_Android_Unit_Tests_And_Build.png) |
| P303 native enforcement and rollback | ![P303 Policy readback and organization rejection](screenshots/P303_Native_Enforcement_Rollback_And_Org_Isolation.png) |
| P303 emulator after rollback | ![P303 Device Agent still enrolled and Device Owner](screenshots/P303_Emulator_Device_Owner_After_Rollback.png) |
| P304 Windows regression | ![P304 Windows regression output](screenshots/P304_Windows_Regressions.png) |
| P305 Laravel regression | ![P305 Final Laravel regression output](screenshots/P305_Laravel_Regression_Results.png) |

Phase 3’s local backend and native emulator verification are ready for review. The pending Phase 2 release and live-device checks remain open. No production database, deployment, physical reset or remote wipe was involved.

