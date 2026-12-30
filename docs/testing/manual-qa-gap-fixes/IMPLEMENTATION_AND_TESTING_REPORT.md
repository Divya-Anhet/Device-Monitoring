# Device Monitoring manual QA gap fixes

## Executive summary

Implemented device-scoped inventory refresh, clearer kiosk eligibility, server-driven APK review and signer approval, and timezone-aware dashboard timestamps on `Yash-dm`. The full local Laravel suite passed with 201 tests and 2,666 assertions. The signed Android 1.0.8 QA build passed an in-place upgrade and native kiosk checks on a disposable Android 14 Device Owner emulator. Live acceptance remains pending.

## Audit and confirmed causes

The starting tree was clean at `f256ad40`. The audit reviewed the preceding fixes, feature flags, migrations, API validation, Android service and package inventory, policy resolution, command handling, and signer governance. Prior evidence included the Android DPC audit, kiosk selection, and Phase 7 qualification reports. The Windows Agent and Website Management code were outside the change set.

| Gap | Reported behavior | Confirmed local cause and implementation |
|---|---|---|
| GAP-01 | Android displayed installed apps with stale inventory despite an online Device Owner. | The GET action loaded database rows only. Heartbeat and application inventory were separate requests, so a healthy heartbeat could coexist with a stale snapshot. Inventory was scheduled after unrelated heartbeat work, managed package results could start a concurrent inventory sync, and ordinary package changes had no immediate refresh trigger. The new single-flight scheduler polls every 15 minutes for managed enrollment, retries failures, reacts to package changes, and accepts a scoped refresh request on authenticated heartbeat. |
| GAP-02 | Calendar, Camera, Contacts, and Clock could appear installed but unavailable in kiosk. | The existing 30-minute age gate and system-package safeguards were doing separate jobs, while the picker gave limited context. The picker now exposes per-device reasons, signing identity differences, revocation, last received inventory, and online state. Fresh supported apps remain eligible for single-app, multi-app, and mixed-source kiosk policies. The system-app allowlist remains curated. The availability of Calendar, Contacts, or an OEM Camera depends on the actual package and existing protections. |
| GAP-03 | Upload required manual application name, package name, and version code. | The form mirrored the legacy declaration-based endpoint even though `aapt` already parsed the manifest. The browser now sends the selected file for analysis and shows the resolved label or package fallback, package, version name and code, file size, SDK levels, and signer details. The fallback catalog label can be edited. |
| GAP-04 | Upload required the administrator to calculate SHA-256. | The old endpoint calculated SHA-256 only to compare it with a human-supplied declaration. The backend now calculates the review hash and recalculates it on final submission. An authenticated, encrypted review binds the hash, administrator, organization, and 20-minute expiry. Substituted bytes fail validation. |
| GAP-05 | Signer approval required an external fingerprint lookup. | Upload verification already used `apksigner`, but the form had no preview or link to signer decisions. The review now shows the verified fingerprint and approval state. An authorized administrator can prefill the approval form, confirm the organization and independent verification, give a reason, and continue after reanalysis. Revocation takes precedence over a server-configured approval. |
| GAP-06 | Policy version history showed `2026-12-30 04:38:35`, while command history showed `2026-12-30T04:38:35+00:00` at about 10:08 AM IST. | The views rendered a UTC query-builder value and an ISO timestamp directly. `DashboardTime` converts at the presentation boundary. Both formats now display as `30 Dec 2026, 10:08:35 AM IST` under `Asia/Kolkata`. Report date filters convert the selected local day boundaries to UTC before querying. |

The exact cause of the snapshot observed on live Device ID 17 remains unconfirmed. Establish it during authorized live acceptance by recording that agent's actual build version and release checksum if available, last successful inventory, and inventory HTTP or validation outcome. The previously observed `stale inventory` message confirms age-based ineligibility. It does not identify which part of delivery failed.

## Inventory and kiosk workflow

1. Choose a device or group and click **Load stored inventory**. For each device, the dashboard shows the latest successful inventory and its separate heartbeat-based online state. Existing rows provide the timestamp fallback for devices with pre-migration inventory.
2. Click **Request fresh inventory** for an individual supported Device Owner. The HTTPS dashboard authorizes the administrator and organization membership. Repeated requests on the same device reuse its pending request. The request expires after five minutes and may wait for an offline device to reconnect.
3. The authenticated heartbeat sends the request identifier to that device. The Android Agent collects the existing package, signer, version, system, and eligibility fields and posts the snapshot to the authenticated applications endpoint. Package install, removal, replacement, and changed-state broadcasts trigger the same inventory worker. A completed managed package command requests a new snapshot as well.
4. Laravel updates the snapshot timestamps only after receiving and storing a valid payload. Only a successful sync with the matching request identifier completes that refresh. The dashboard shows waiting, offline, completed, expired, or update required. Select **Check refresh status** or reload the stored inventory to see the result.
5. An installed app must still be within the 30-minute freshness window, have a supported package, current version and signer, and pass device-side eligibility checks. A signer revoked for the organization cannot authorize a new installed-app selection. Policies pin the observed identity and verify it again for a lease and on the device. Existing Device Agent, launcher, active administrator, input method, allowlist, blocklist, Lock Task, recovery, and offline lease protections stay in force.

A valid stored snapshot can be reviewed while the device is offline. Enforcement and lease delivery still depend on the existing authenticated check-in and on-device verification. An offline status on its own does not refresh a snapshot.

## APK review and signer governance

Before this change, the form asked for four manual values and revealed trust errors only after submission. File selection now triggers analysis. The administrator sees metadata and approval status, and the upload button becomes available for a verified and approved signer.

- The server checks ZIP consistency and entry names, rejects traversal paths and encrypted entries, caps entry count and declared uncompressed size, and bounds manifest and resource sizes. SDK tools run with argument arrays and timeouts. The APK is never executed and no archive contents or icons are extracted.
- `aapt dump badging` resolves the default resource label. The package name is the fallback when the resource label is unavailable. `apksigner` verifies the package using the managed Android SDK floor and supplies the current certificate SHA-256. The catalog stores one exact current signer and does not inherit trust from a historical certificate. Multiple signers and SDK-dependent v3.1 signers are rejected as unsupported.
- An unapproved or revoked certificate is shown with its extracted fingerprint. Approval requires the existing organization-scoped permission, explicit certificate and organization confirmation, a separate independent identity attestation, and a reason. Approval and revocation remain audited. A valid signature alone confers no trust.
- Finalization accepts the reviewed bytes, recalculates the APK hash, reinspects the manifest and signature, and rechecks the current signer decision under the organization write lock. Uploaded files are stored privately only after validation. Preview uses PHP's request-scoped upload file and creates no persistent staging object. The existing authorized declaration-based endpoint is retained for compatibility and still independently checks its declarations against the actual file.
- Catalog commands and the private download endpoint continue to use the existing organization, package, signer, checksum, and result checks. QA trust is limited to disposable test configuration. No debug signing certificate was added to repository-wide or production signer configuration.

## Timezone

`config('app.timezone')` stays UTC for storage, query values, API timestamps, durations, scheduling, and expiry. `DASHBOARD_TIMEZONE` defaults to `Asia/Kolkata` and accepts an IANA timezone. The audit found no stored user or organization timezone preference to override it. Date-only fields, such as employment joining dates and inventory installation dates, keep their date semantics. Relative times still use elapsed time.

The audit covered policy versions and commands, deployment and signer history, inventory, device details and enrollment, online/offline records, browser and activity views, audit logs, Android kiosk compliance and recovery history, session reports, alerts, and Windows device activity. Absolute dashboard timestamps include a timezone abbreviation. Date filters use inclusive local start and exclusive next local midnight converted to UTC. API timestamps and CSV timestamp serialization retain their existing machine-readable representations. This change does not rewrite historical records.

## Database, configuration, and files

- `2026_12_30_000001_add_android_inventory_refresh_state.php` adds nullable fields for successful inventory sync, request ID, request time, and completion time to `android_management_enrollments`. No backfill touches existing device or inventory records.
- `.env.example`, `config/app.php`, `README.md`, and `docs/TESTING_GUIDE.md` document the dashboard timezone setting. The former `APP_TIMEZONE` setting is superseded for display. The production `.env` and server settings were untouched.
- `routes/web.php`, `AndroidAppController`, `DeviceEnrollmentController`, `SyncApplicationsRequest`, and `AndroidManagementEnrollment` implement scoped review, refresh, and capability negotiation. `AndroidKioskApplications`, `AndroidSignerTrust`, and `ApprovedAndroidApk` implement inventory eligibility and APK safeguards.
- `resources/js/app.js` imports the new `android-apk-upload.js`. The Android enterprise, kiosk picker and experience, policy history, and signer Blade views use new `android-apk-upload` and `android-inventory-status` partials.
- `app/Support/DashboardTime.php`, the audit, report, device, and screen-session controllers, and their Blade views centralize timestamp display and date filter behavior. Device browser, enrollment, remote support, and employee record timestamps use the same formatter.
- Android changes are in `AgentService.kt`, `Api.kt`, `SysInfo.kt`, the new `InventorySchedule.kt`, and `app/build.gradle.kts`. The new capability is outside the existing strict management object, so older servers can ignore it. Old clients may continue periodic uploads and existing workflows.
- Test changes are in `AndroidEnterpriseAppsTest`, `AndroidKioskInventoryTest`, `DashboardTimeTest`, `AdminLockUnlockRestartTest`, `Phase3FeaturesTest`, and `AndroidManagementAuthorizationTest`, plus `InventoryScheduleTest.kt`. Existing UTC date fixtures now explicitly select UTC. The provisioning expiry test freezes its clock to remove wall-clock timing variability.

## Verification

| Check | Baseline | Final |
|---|---|---|
| Laravel SQLite | 195 tests, 2,542 assertions, one failure because the default CLI PHP configuration lacked `intl`. The failing browser activity report passed on its own with `intl` enabled, with 18 assertions. | 201 tests, 2,666 assertions, zero failures or skips with `php -d extension=intl`. The real SDK integration test used the local Kiosk Lab 1 APK and Android Build Tools 35.0.0. |
| Android JVM | 24 tests, zero failures, using existing Gradle test results. | 26 tests, zero failures or skips. Debug and AndroidTest APKs assembled. |
| Windows Agent | 14 scripts passed across the npm suite and supplemental scripts. | 14 scripts passed in the repository's test order. An alphabetical run failed in the lock manager test. It passed in the declared npm order; Windows sources were untouched. |
| Frontend | Vite build passed, 62 modules. | Vite build passed, 63 modules. |
| Chromium dashboard | Earlier behavior inspected in source. | Authenticated Chromium session against a disposable HTTPS loopback Laravel dashboard and real SDK tools. Verified stale/offline inventory, automatic APK analysis, disabled upload for an unapproved signer, fingerprint prefill, independent verification and organization confirmation, reanalysis after approval, and final catalog upload. |
| SQLite migration | In-memory migration during baseline. | Fresh migration on a separate disposable SQLite file, rollback of the additive migration, and reapply passed. |
| MariaDB 10.4.32 | Historical baseline reports used explicit timestamp defaults. | Local loopback disposable instance with explicit defaults. Sixteen targeted tests and 257 assertions passed. Additive migration rollback and reapply passed. |
| Android native | Prior reports record local kiosk evidence. No new pre-edit instrumented run was performed. | The exact QA APK upgraded from 1.0.7 on a read-only disposable Android 14 AVD. Native single-app, multi-app, mixed-source, local recovery, kiosk Off, and the existing app restriction scenario passed. The first native run stopped at the recurring emulator System UI ANR. The suite passed after selecting Wait. |

Regression tests exercised valid and stale inventory, tenant boundaries, offline queueing, incomplete and expired refreshes, matching acknowledgments, missing and changed identity, policy publication and synchronization, rollback, recovery expiry and leases, catalog deployment, signer revocation, and device command result handling. The real SDK test checked signer extraction and rejection after tampering with signed dex bytes. The review test checked unapproved approval gating, file substitution, review expiry, cross-organization access, and absence of persistent preview files. Date coverage verified offsets, rollover, ordering, date filters, and preservation of UTC machine values.

## Local screenshots

![Stored inventory showing an offline device and stale snapshot](screenshots/dashboard-stale-inventory.png)

![Calculated APK metadata and disabled upload for an unapproved certificate](screenshots/dashboard-apk-review-unapproved.png)

![Approved certificate and enabled final validation after reanalysis](screenshots/dashboard-apk-review-approved.png)

![Application catalog after validated upload](screenshots/dashboard-apk-catalog.png)

![The Android System UI timeout seen during the first disposable emulator run](screenshots/android-system-ui-anr.png)

![Installed app running in single-app lock task on the successful retest](screenshots/KIOSK-AND-01_single_installed.png)

![Second installed app opened during multi-app kiosk regression](screenshots/KIOSK-AND-03_multi_second_app.png)

![Mixed-source launcher during the passing Android regression](screenshots/KIOSK-AND-05_mixed_launcher.png)

## QA APK and compatibility

| Item | Value |
|---|---|
| Build | `dist/DeviceAgent-1.0.8-inventory-refresh-qa-debug.apk` |
| Application | `com.company.deviceagent`, version `1.0.8`, version code `9`, SDK 26 minimum and 34 target. Managed kiosk still requires SDK 31 or later. |
| APK SHA-256 | `674d3c88d284f56173bf7fac135c445f322517db6f481246daeaa711056861fc` |
| Signing certificate | `CN=Android Debug, O=Android, C=US`, SHA-256 `5880c8c49a0d98c9190cf8349ffe0a60e71dfe2035901c37292ffc5e734b14d2` |
| QA origin | Reserved `https://qa.example.test`, built with `-PSERVER_URL_DEBUG=https://qa.example.test` |
| Upgrade | `adb install -r` succeeded from 1.0.7 code 8 on the disposable Device Owner emulator. Native tests verified Device Owner still active. A production build requires the existing authorized signer, intended HTTPS origin, and a version code above the installed release. |

Backend and frontend deployment suffice for APK review, timezone display, and clearer kiosk eligibility on devices already reporting valid identity. On-demand refresh and package-change-driven inventory require Android 1.0.8. Agents lacking identity evidence also require an update before they can authorize installed-app kiosk selections.

## Prerequisites, deployment, and rollback

1. Obtain deployment approval. Record current release, Android signing identity, configured behavior, and database backups. Confirm existing timestamps are UTC before deploying the display change. No historical timestamp rewrite is needed for the audited UTC deployment.
2. Install compatible Android SDK Build Tools on the server. Local verification used 35.0.0 `aapt` and `apksigner` with Java. Set `ANDROID_AAPT`, `ANDROID_APKSIGNER`, and `ANDROID_APKSIGNER_JAVA` to service-accessible tools. Enable PHP ZIP and process execution, and keep `intl` enabled for existing report formatting. Configure PHP and reverse proxy body limits for the 100 MiB APK limit plus multipart overhead, and preserve private upload storage permissions.
3. Deploy the backend and built dashboard assets together. Run the additive migration, rebuild the configuration cache, and confirm applicable Android management feature flags and `DASHBOARD_TIMEZONE`. MariaDB testing used `explicit_defaults_for_timestamp=ON`, which is also needed by earlier migrations in this project.
4. In staging, verify both older-agent periodic uploads and a supported Device Owner upgrade. Build the production or staging agent with the authorized signer and proper HTTPS origin. Do not distribute the debug QA APK to production or treat its certificate as a production catalog signer.
5. Roll back by reverting application code and built assets to the prior release. Keep the additive columns during rollback so refresh evidence remains available. Restore the prior dashboard timezone configuration only if intended. Leave valid catalog records and signer audit history in place. Before any agent rollback, return a test kiosk to Off and confirm recovery. Android usually requires the prior behavior to be rebuilt with a higher version code and the same signer for an in-place rollback.

## Manual acceptance still required

| Scenario | Procedure and expected result |
|---|---|
| Offline and periodic inventory | On an authorized staging Device Owner, record heartbeat and sync timestamps. Disconnect, request fresh inventory, and verify waiting or expiry while the existing sync time stays unchanged. Reconnect within five minutes and check the completed request, then leave the device running for a 15-minute periodic refresh. |
| Package change | Install, upgrade, disable, and uninstall an approved harmless QA app through authorized staging workflows. Confirm inventory tracks the package and identity changes without manual policy reassignment. Check app removal from the picker, missing metadata behavior, and a mismatched signer on a separately provisioned fixture. |
| Eligibility and kiosk | Use one fresh supported installed app, two installed apps, and a mixed selection with a separately deployed catalog app. Confirm Lock Task and protected package behavior. Change or remove a chosen package, verify authorization is withheld, and exercise administrator exit, lease expiry, recovery expiry, and rollback. |
| APK and trust | Analyze a signed app with a resource-based label, a corrupt APK, an unsigned or tampered APK, and fixtures with unsupported signer arrangements. Verify the expected messages and review state. Approve a disposable fingerprint only after independent confirmation, upload it, revoke it, and verify an open review can no longer finalize. |
| Previously accepted management flows | On staging, repeat camera disable/enable, install, block, unblock, uninstall, blocklist apply/remove, and automatic synchronization after policy publication without reassignment. Exercise durable delivery through a mid-command connection loss. Verify same-organization success and foreign-organization denial. |
| Display and platform checks | Compare policy, audit, device and report timestamps around midnight, then check filters and exports. Exercise QR Device Owner provisioning and the Windows Agent's affected device and reports screens. On an authorized representative physical device, verify OEM-supported package eligibility and background refresh after idle or reboot. |

On-device package-broadcast-to-Laravel synchronization over staging HTTPS, the live Device ID 17 cause, and the HONOR Pad 9 run remain pending. Automated scheduling and backend ingestion were verified independently. The Android System UI ANR limits native emulator usability conclusions.

## Production safety

All verification used local processes, isolated SQLite and MariaDB databases, QA APK fixtures, and the separate read-only Android emulator. The live server, configuration, signer approvals, Device ID 17, HONOR Pad 9, policies, applications, and production records were untouched. No commits were pushed, no branch was merged, and no pull request was created.
