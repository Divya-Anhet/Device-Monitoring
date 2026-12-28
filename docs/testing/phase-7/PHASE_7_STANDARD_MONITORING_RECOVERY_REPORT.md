# Phase 7 — Return to Standard Monitoring

## Recovery workflow

The old Reset Enrollment action redirected every Android record with an organization management binding to the Fully Managed ticket page. The standard enrollment API rejected all such records, even when the tablet had never enrolled as Device Owner.

The new HTTPS dashboard action records `standard_monitoring` on the retained Android management record. It verifies a Super Admin membership in that organization, requires explicit confirmation that the tablet is not Device Owner and provisioning is not underway, and rechecks eligibility in the credential rotation transaction. It preserves the device record and organization binding, asset code, employee assignment, hardware binding, policy and kiosk records, telemetry, and existing audits. No schema migration is needed.

The transaction invalidates outstanding management tickets, cancels queued and dispatched commands for the old enrollment, rotates the old credentials and generates the existing 48-hour, one-time Standard Monitoring code. The enrollment API accepts the code on the same retained record and still checks the device's hardware binding, platform, token expiry and pending state. Once in Standard Monitoring, **Reset Enrollment** issues a standard code and the management ticket endpoint refuses requests. **Authorize Fully Managed Android again** is a distinct, audited action in the same organization. The device must then go through the existing ticket and Device Owner checks.

## Safety and data retention

- A device in a managed enrollment, a record with a managed identity or check-in, a report showing Device Owner, or a record with issued kiosk lease evidence cannot take this transition. Locked and fully revoked devices and devices with open screen-view or legacy remote-control sessions are also blocked. The server does not infer physical Device Owner status from the absence of a report, so the operator must check the tablet. On-device policies are never removed through this action.
- Preserved device and group assignments are dormant during Standard Monitoring. New management assignments for the device and kiosk operations are blocked. A future explicit Fully Managed authorization can resume the existing assignments after Device Owner check-in.
- On HTTP 401, the updated Android Agent invalidates its current credentials and suspends browser reporting. It keeps queued Work Browser and Shared Downloads events and pending Work Browser download metadata. A browser-key rejection or a changed reporting assignment also suspends reporting and keeps the queue. A late 401 for replaced credentials cannot clear the newer enrollment.
- Browser reporting remains opt-in. The server returns a reporting scope derived from the authenticated device and employee assignment. After credential recovery, the employee can enable reporting with a fresh dashboard browser key. The agent resumes delivery of matched reports only for the same HTTPS server, UID and assignment scope. The server rejects a stale uploaded scope before writing the events, and deduplication still uses their existing event IDs.
- An upgraded agent can learn the scope of an existing queue through a successful upload with its still-valid browser key. If the queued data cannot be matched to the new authorization, the agent holds one encrypted, bounded batch separately from new reporting. Held events are not replayed automatically. If that local hold already contains a batch, another unverified batch stays in the queue and reporting stays paused. Older agents can enroll with the standard code but lack this queue-preservation behavior. Reports already discarded by an old build cannot be reconstructed.

## Source and API changes

- [AndroidManagementAuthorization.php](../../../app/Services/AndroidManagementAuthorization.php), [AndroidManagementEnrollment.php](../../../app/Models/AndroidManagementEnrollment.php) and [Device.php](../../../app/Models/Device.php) implement the retained state, safety checks and standard credential issuance.
- [Admin enrollment controller](../../../app/Http/Controllers/Admin/AndroidManagementEnrollmentController.php), [device controller](../../../app/Http/Controllers/Admin/DeviceController.php), [policy controller](../../../app/Http/Controllers/Admin/AndroidPolicyController.php), [web routes](../../../routes/web.php) and the [enrollment view](../../../resources/views/admin/devices/android-management.blade.php) add the confirmation, reset routing and management guards. `POST /admin/devices/{device}/android-management/return-to-standard` requires `confirm_no_device_owner` and an authorized HTTPS session.
- The [device enrollment API](../../../app/Http/Controllers/Api/DeviceEnrollmentController.php) continues using its existing request and success response. The [browser activity API](../../../app/Http/Controllers/Api/BrowserActivityController.php) adds an optional `X-Browser-Queue-Scope` header for Android. Existing clients retain their response and request contract.
- [Android browser queue](../../../android-agent/app/src/main/java/com/company/deviceagent/BrowserEventQueue.kt), [browser UI](../../../android-agent/app/src/main/java/com/company/deviceagent/WorkBrowserActivity.kt), [Agent API](../../../android-agent/app/src/main/java/com/company/deviceagent/Api.kt), [enroller](../../../android-agent/app/src/main/java/com/company/deviceagent/Enroller.kt) and [encrypted store](../../../android-agent/app/src/main/java/com/company/deviceagent/Store.kt) handle credential rotation and queued reports.
- [Recovery and authorization tests](../../../tests/Feature/AndroidManagementAuthorizationTest.php), [browser integration tests](../../../tests/Feature/MobileBrowserActivityTest.php) and [Android queue tests](../../../android-agent/app/src/test/java/com/company/deviceagent/BrowserAndDownloadsUnitTest.kt) verify the new behavior. The [installed-app regression fixture](../../../tests/Feature/DeviceManagementTest.php) now reuses its existing employee to avoid a generated ID collision in the full suite.

## Local evidence

The dashboard images use actual authenticated Laravel QA responses with synthetic records. The standard code is redacted.

![QA recovery confirmation](screenshots/standard-monitoring-recovery/STD01_Recovery_Confirmation.png)

![QA device after transition with code redacted](screenshots/standard-monitoring-recovery/STD02_Same_Device_Standard_Code_Redacted.png)

![QA organization binding retained](screenshots/standard-monitoring-recovery/STD03_Organization_Preserved.png)

![QA Device Owner report blocks transition](screenshots/standard-monitoring-recovery/STD04_Device_Owner_Blocked.png)


## Test results

| Test scope | Result |
|---|---|
| Complete Laravel suite on isolated SQLite | **PASS**, 186 tests and 2,366 assertions. |
| Focused standard and Fully Managed enrollment, authorization, and browser regressions on SQLite | **PASS**, 18 tests and 305 assertions. |
| Same focused suite on disposable MariaDB 10.4.32 | **PASS**, 18 tests and 305 assertions. |
| Android agent unit tests and debug APK | **PASS**, 22 tests and a successful debug build configured for the QA hostname. |
| Windows Agent and remote-support IPC | **PASS**, 13 test files run with isolated local data. |
| Dashboard fixture and frontend | **PASS**, four redacted captures from a fixture with 13 assertions, and a successful Vite build. |
| Physical Honor Pad 9, signed release approval, and production rollout | **NOT TESTED**. No production records or device settings changed. |

[Full Laravel](logs/standard-monitoring-recovery/laravel.txt) · [Focused tests](logs/standard-monitoring-recovery/focused.txt) · [MariaDB](logs/standard-monitoring-recovery/mariadb.txt) · [Android](logs/standard-monitoring-recovery/android.txt) · [Windows](logs/standard-monitoring-recovery/windows.txt) · [Vite](logs/standard-monitoring-recovery/frontend.txt) · [Dashboard fixture](logs/standard-monitoring-recovery/dashboard-fixture.txt)

An early focused test exceeded the generic dashboard write rate bucket because the fixture exercised several management actions in quick succession. The return action now has its own rate limit. An initial full suite hit a duplicate test-only employee number. The final suite passed after the installed-app test was corrected to use its already-created employee.

## Honor Pad 9 acceptance after rollout approval

1. Use an authorized Super Admin in the tablet's organization. In **Devices**, open record **16** and verify UID **DEV-YLYHYWCP**, asset code and employee. Confirm on the tablet that Device Agent is not Device Owner and that Setup Wizard or a management-ticket enrollment is not underway. Close viewing or remote support sessions.
2. If unsent browser reports may still exist, review the installed agent version with IT before rotating credentials. The updated queue handling requires an Android release signed with the organization's existing key. An older installed agent can redeem the standard enrollment code, but may clear its local browser queue when it receives HTTP 401.
3. On the HTTPS dashboard, open **Android management enrollment → Return to Standard Monitoring**. Read the confirmation, tick it and submit. If the page blocks recovery because of management evidence, use the existing managed recovery workflow and leave the record intact. Otherwise, confirm the existing UID is displayed with the one-time `ENROLL-…` code and **Pending Setup**. Keep the code out of screenshots.
4. Open the existing Device Agent on the tablet. Enter the standard code in **Enrollment code or management ticket**, accept the monitoring notice and click **Enroll device**. Verify the dashboard changes to **Enrolled**, telemetry resumes, and the same UID, asset and employee remain. Verify a different organization still cannot open the direct device URL.
5. With an updated signed agent, verify browser recovery using a dedicated QA account. After obtaining a new browser key for the same assignment, explicitly enable Work Browser reporting and verify any matched queued events arrive once. Verify held events from an unverified or changed assignment are not uploaded under the new key.
