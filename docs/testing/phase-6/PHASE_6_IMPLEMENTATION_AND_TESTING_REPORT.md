# Phase 6 – Hardening, Alerting, Reporting, and Fleet Lifecycle Management

## Scope and baseline

Phase 1–5 functionality (Windows/Android monitoring, Device Owner enrollment & organization isolation, versioned Android policies, enterprise APK catalog & security restrictions, runtime permissions, and kiosk mode) remained intact before and after Phase 6 edits.

## Features implemented

1. **Windows Agent `401` Token-Reset Hardening**
   - Updated `clearEnrollmentStateFiles()` in `agent-node/agent.js` so `enrolled` is always cleared alongside `api_token`, `device_uid`, DPAPI secrets, `lock_state.json`, `offline_unlock_queue.json`, and `executed_commands.json` while preserving `build_config.json` and `agent.log`.
   - Added `agent-node/test_401_reset.js` (integrated into `agent-node/package.json` `npm test`) verifying live HTTP `401` -> `onUnauthorized` -> local credential wipe -> zero retry loops.

2. **Agent Uninstall/Deactivation & Prolonged-Offline Alerting**
   - Added `prolonged_offline` and `agent_uninstalled` alert types to `app/Models/SecurityAlert.php`.
   - Updated `DeviceEnrollmentController::uninstall()` to raise a `high`-severity `agent_uninstalled` `SecurityAlert`.
   - Updated `monitoring:detect-offline-devices` in `routes/console.php` to raise a deduplicated `high`-severity `prolonged_offline` `SecurityAlert` once enrolled devices exceed `monitoring.long_offline_hours` (default 24h) without an uninstall signal.

3. **Android Enterprise Compliance & Kiosk Audit Reporting (CSV Export)**
   - Added `ReportController::androidCompliance()` and `ReportController::androidKioskAudit()` with organization membership isolation (`android_management_memberships`) and streaming CSV export (`CsvExportService`).
   - Added routes `admin.reports.android-compliance` and `admin.reports.android-kiosk-audit`, Blade views `resources/views/admin/reports/android-compliance.blade.php` and `android-kiosk-audit.blade.php`, and sidebar navigation links in `resources/views/components/layouts/admin.blade.php`.

4. **Kiosk Lease Expiry & Renewal Status in Admin Dashboard**
   - Added migration `database/migrations/2026_12_24_000005_add_kiosk_lease_timestamps.php` adding `lease_issued_at` and `lease_expires_at` to `android_kiosk_recoveries`.
   - Updated `AndroidKioskRecovery::authorization()` to persist lease timestamps on issuance/renewal and `AndroidPolicySync::complianceFor()` to expose `kiosk_lease` (`active`, `expired`, `exited`, `not_issued`, timestamps, and 24-hour policy window expiry).
   - Updated `resources/views/admin/apps/android-experience.blade.php` to display per-device kiosk lease status and expiry.

5. **Unique Device Asset Codes & Dynamic Zones/Locations Management**
   - Verified existing `2026_12_10_000002_create_zone_and_location_masters.php`, `2026_12_11_000001_add_asset_code_to_devices_table.php`, `StoreDeviceRequest`, `DeviceController`, and `PlacementMasterController` (add/edit).
   - Completed full CRUD in `PlacementMasterController` (`destroyZone`, `destroyLocation`), `routes/web.php`, and `resources/views/admin/masters/placement.blade.php`, blocking deletion when zones/locations are referenced by child locations or devices, and auditing deletions.

## Test results

| ID | Scope | Expected result | Actual result and status |
|---|---|---|---|
| P601 | Windows `401` token-reset hardening (`agent-node/test_401_reset.js`) | HTTP `401` clears local enrollment/DPAPI files, preserves `build_config.json`/`agent.log`, stops dead-token retries. | **PASS.** Verified in `npm test` (`agent-node`) along with setup, activity, lock, screen, single-instance, and `test_remote_support_ipc.js`. |
| P602 | Uninstall & prolonged-offline alerting | `POST /api/v1/devices/uninstall` raises `agent_uninstalled` alert; `monitoring:detect-offline-devices` raises deduplicated `prolonged_offline` alert. | **PASS.** Verified in `tests/Feature/Phase6HardeningAndReportingTest.php`. |
| P603 | Android compliance & kiosk audit reports + CSV | Authorized Super Admin views/exports org-scoped compliance & kiosk audit CSV; foreign org returns `404`. | **PASS.** Verified in `tests/Feature/Phase6HardeningAndReportingTest.php`. |
| P604 | Kiosk lease expiry & renewal status | `AndroidKioskRecovery::authorization()` persists `lease_issued_at`/`lease_expires_at`; compliance reports `active` lease. | **PASS.** Verified in `tests/Feature/Phase6HardeningAndReportingTest.php`. |
| P605 | Dynamic Zones/Locations safe deletion & unique asset codes | Unused zones/locations delete cleanly with audit log; referenced zones/locations block deletion. | **PASS.** Verified in `tests/Feature/Phase6HardeningAndReportingTest.php`. |
| P606 | Full Phase 1–6 regression suites | Laravel PHPUnit, Android `testDebugUnitTest`, and Windows `agent-node` suites pass. | **PASS.** Laravel `168 tests, 2103 assertions`; Android `testDebugUnitTest` passed; Windows `agent-node` + IPC passed. |
| P607 | Physical-device acceptance (Honor Pad 9 provisioning, signed release APK, live Windows screen sharing, qualifying password complexity) | Deferred to physical-device acceptance phase. | **NOT TESTED.** |

## Final Technical Audit

### Audit test cases and results

| Audit ID | Area | Verification scope & actual result | Status |
|---|---|---|---|
| A601 | Database & Migrations | Ran full `migrate --force`, `migrate:rollback --step=1 --force`, and `migrate --force` on in-memory SQLite (`2026_12_24_000005_add_kiosk_lease_timestamps` included). Clean up/down/up with all foreign keys and indexes intact. | **PASS** |
| A602 | RBAC & Organization Isolation | Verified non-`super_admin` users receive HTTP `403` on `android-compliance`, `android-kiosk-audit`, and `masters.*`; verified Super Admin cannot query foreign organization IDs (`404`) and non-member Super Admin sees zero rows. | **PASS** |
| A603 | Duplicate Alert Prevention | Verified `POST /api/v1/devices/uninstall` raises `agent_uninstalled` and repeated `monitoring:detect-offline-devices` runs raise exactly one `prolonged_offline` alert per unacknowledged episode. | **PASS** |
| A604 | Kiosk Lease States | Verified `not_issued`, `active` (persisting `lease_issued_at` and `lease_expires_at`), and `expired` states in `AndroidPolicySync::complianceFor()`. | **PASS** |
| A605 | Empty & Large (>500 rows) CSV Exports | Verified `android-kiosk-audit?export=csv` streams 551 CSV lines (header + 550 rows) via `chunk(500)` and empty/unauthorized orgs return empty results cleanly. | **PASS** |
| A606 | Asset Code Uniqueness & Zone/Location Safe Delete | Verified duplicate `asset_code` update is rejected via `assetCode` error bag; verified referenced Zones/Locations block deletion and unreferenced ones delete with audit logs. | **PASS** |
| A607 | Windows Agent `401` Lifecycle & IPC | Verified valid token (`200 OK`) -> revoked token (`401`) -> credential/DPAPI cleanup -> zero retry loops -> `build_config.json` & `agent.log` preserved -> re-enrollment (`200 OK`), plus `test_remote_support_ipc.js`. | **PASS** |
| A608 | Physical-Device Acceptance | Honor Pad 9 QR provisioning, signed release APK, live Windows screen sharing, qualifying password complexity credential. | **NOT TESTED** |

### Issues discovered and fixes applied during audit

- **`audit_logs` column/relationship mismatch (`A605`):** `ReportController::androidKioskAudit()` and `resources/views/admin/reports/android-kiosk-audit.blade.php` initially referenced `metadata->organization_id`, `$log->actor`, and `$log->metadata`. The `audit_logs` schema uses `user_id` (`AuditLog::user()`) and `meta`. Fixed both controller and Blade view, and verified with the 550-row chunked CSV export test.
- **Asset code validation error bag (`A606`):** Confirmed `DeviceController::updateAssetCode()` validates into the `assetCode` error bag (`validateWithBag('assetCode', ...)`), and verified uniqueness enforcement in `Phase6HardeningAndReportingTest`.

### Remaining limitations

- Physical-device acceptance testing (Honor Pad 9 QR provisioning, signed release APK verification, live Windows screen sharing, and password complexity acceptance with a qualifying credential) remains **NOT TESTED** until physical hardware is connected.
- Windows `401` reset was verified against a local loopback HTTP test harness in `agent-node/test_401_reset.js`; live Windows LocalSystem service restart behavior is outside the unit harness.

## Phase 1–6 overall technical completion summary

| Phase | Scope | Status |
|---|---|---|
| Phase 1–2 | Core Windows/Android agents, Chrome extension, Device Owner enrollment, org isolation | **Complete (automated + emulator)** |
| Phase 3 | Versioned Android policies, device/group assignments, compliance, rollback | **Complete (automated + emulator)** |
| Phase 4 | Enterprise APK catalog, signed APK validation, security restrictions | **Complete (automated + emulator)** |
| Phase 5 | Runtime permissions (`grant`/`deny`/`default`), single/multi-app Lock Task kiosk, offline/remote/reboot recovery | **Complete (automated + emulator)** |
| Phase 6 | Windows `401` reset hardening, uninstall/prolonged-offline alerts, Android compliance & kiosk audit CSV, lease expiry UI, asset codes & Zone/Location CRUD | **Complete (automated + audited)** |

No production configuration or database was modified. No changes were committed, pushed, merged, or deployed. Phase 7 remains paused pending approval.
