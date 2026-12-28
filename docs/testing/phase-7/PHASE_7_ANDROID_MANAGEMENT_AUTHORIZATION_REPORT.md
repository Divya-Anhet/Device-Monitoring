# Phase 7 dashboard-based Android management authorization

## Result

The dashboard workflow is implemented and passed local qualification. The live deployment and physical Honor Pad 9 remain **NOT TESTED** for this change. The authorized APK, handset provisioning eligibility, and live HTTPS route still require acceptance. No production settings or data were changed.

## Root causes and flow

| Area | Before | After |
|---|---|---|
| New Android record | The device form always created a standard enrollment token. A trusted operator had to run the Android management authorization command as a separate step. | Select Android and choose Standard Monitoring or Fully Managed Android (Custom DPC). An organization member can provision directly into that organization. The managed device and authorization are created in one transaction and use a separate 15-minute ticket. |
| Existing Android record | The management link appeared only after a row existed in `android_management_enrollments` and the administrator belonged to its organization. | Open Devices, select the Android device and choose **Authorize Android management**. Existing management records display state, last Device Owner report and management check-in. Organization choices come exclusively from the signed-in Super Admin's memberships. |
| Ticket readiness | The controller returned a generic 503 if the request was insecure or the effective app URL, APK URL, signer checksum or package failed validation. The exact failing live setting could not be determined without inspecting the deployed runtime. | The enrollment page identifies each failing prerequisite by name. A stale tab submitting an invalid ticket request receives the same in-page explanation and HTTP 503. No ticket or audit issuance event is created. |
| Revocation and recovery | Full device revocation set management to revoked. The default management reset redirect did not offer an explicit authorization recovery step. | Management revocation requires confirmation, clears outstanding tickets and preserves the organization binding. **Reauthorize for recovery** requires separate confirmation from a member of the same organization. The old ticket and an old management heartbeat cannot reactivate management. A fresh ticket and authenticated Device Owner check-in are required. |

Management-only revocation keeps ordinary monitoring access for a currently enrolled device. Full device revocation still invalidates agent credentials. Recovering a fully revoked managed record prepares it as pending without issuing a general monitoring token or restoring old credentials. Previously enforced Android policies may remain on the device. Roll them back and confirm the result before planned revocation when the device is available.

Authorization is server-side approval. Android grants Device Owner only through supported provisioning. The existing hardware and enrollment identity checks still run. If a previously Standard Monitoring tablet changes its hardware identifier during a reset, the server can reject the first Fully Managed enrollment against that old record. Record the error and coordinate an approved device-record transition with IT if that occurs.

## Changed files

- [AndroidManagementAuthorization.php](../../../app/Services/AndroidManagementAuthorization.php) centralizes binding, membership verification, confirmation-driven recovery state changes and management audit events. The existing [console command](../../../app/Console/Commands/AuthorizeAndroidManagement.php) uses the same authorization logic and remains available for trusted, one-time organization and membership bootstrap.
- [DeviceController.php](../../../app/Http/Controllers/Admin/DeviceController.php), [StoreDeviceRequest.php](../../../app/Http/Requests/Admin/StoreDeviceRequest.php), the [provisioning form](../../../resources/views/admin/devices/create.blade.php) and the [device detail view](../../../resources/views/admin/devices/show.blade.php) add opt-in management and retain standard enrollment.
- [Admin enrollment controller](../../../app/Http/Controllers/Admin/AndroidManagementEnrollmentController.php), [provisioning validation](../../../app/Services/AndroidProvisioningService.php) and the [enrollment view](../../../resources/views/admin/devices/android-management.blade.php) add confirmed actions, ticket readiness, state and check-in details.
- [Web routes](../../../routes/web.php) add POST actions under `/admin/devices/{device}/android-management` for `authorize`, `reauthorize` and `revoke`. The existing GET page and POST `ticket` remain. The standard device form accepts optional `management_mode` and accepts `organization_id` only with `fully_managed`.
- [Enrollment model](../../../app/Models/AndroidManagementEnrollment.php) and the [device API controller](../../../app/Http/Controllers/Api/DeviceEnrollmentController.php) reject revoked ticket state and accept a Device Owner check-in only after a managed enrollment has reached that stage. The device API routes and request format are unchanged.
- [Authorization feature tests](../../../tests/Feature/AndroidManagementAuthorizationTest.php) cover transaction rollback, authorization, role and organization isolation, idempotency, revocation, recovery and readiness. No new migration or agent binary is required for this workflow.

## Local testing and evidence

| Scope | Result |
|---|---|
| Complete Laravel suite, disposable SQLite | **PASS**, 183 tests and 2,301 assertions. |
| Focused authorization and enrollment suite | **PASS**, 12 tests and 182 assertions. Includes expired, consumed and replaced tickets, membership checks, no-Device-Owner rejection, explicit recovery and credential rotation. |
| Disposable MariaDB 10.4.32 | **PASS**, 12 focused tests and 182 assertions. |
| Windows Agent regression | **PASS**, all 13 test files. |
| Android Agent unit regression | **PASS**, 21 tests. |
| Authenticated dashboard QA capture fixture | **PASS**, one fixture with 14 assertions. Captured six local dashboard states using synthetic records. |
| Frontend asset build | **PASS**, Vite production asset build. |
| Physical Android provisioning or live deployment | **NOT TESTED**. No real reset, device enrollment or live configuration validation was performed. |

[Laravel suite](logs/android-authorization/laravel.txt) · [Focused tests](logs/android-authorization/focused.txt) · [MariaDB](logs/android-authorization/mariadb.txt) · [Frontend build](logs/android-authorization/assets.txt) · [Windows regression](logs/android-authorization/windows.txt) · [Android regression](logs/android-authorization/android.txt) · [Dashboard fixture](logs/android-authorization/dashboard-fixture.txt)

Two early runs of the recovery test omitted existing required fields in the synthetic heartbeat and enrollment requests. The final run includes those fields and passes. The first screenshot fixture stopped before capture because the QR redaction matcher missed the SVG wrapper. The final fixture asserted successful redaction before rendering the ticket page.

![Provisioning modes and organization selector](screenshots/android-authorization/AUTH01_Provisioning_Modes.png)

![Existing Android device authorization](screenshots/android-authorization/AUTH02_Existing_Device_Authorization.png)

![Authorized enrollment readiness and check-in details](screenshots/android-authorization/AUTH03_Authorized_And_Ready.png)

![Issued ticket with QR and token redacted](screenshots/android-authorization/AUTH04_Issued_Ticket_Redacted.png)

![Specific missing prerequisites on the enrollment page](screenshots/android-authorization/AUTH05_Ticket_Readiness_Error.png)

![Revoked enrollment and explicit recovery](screenshots/android-authorization/AUTH06_Revoked_And_Recovery.png)


## Team lead deployment checklist

Perform these steps on staging first. Apply them to the live server only after rollout approval.

1. Confirm the reviewed Laravel revision and frontend assets use this change. Build assets with `npm ci` and `npm run build` in your normal pipeline. From the deployed Laravel release directory run `php artisan migrate:status --no-interaction` and `php artisan route:list --path=android-management`. The existing `2026_12_23_000002_create_android_management_enrollments` migration must already be present, with the later management migrations where those features are enabled. Use the existing authorized migration process if the deployment is behind.
2. Use an APK from the approved Android release pipeline. Download the same APK that would be delivered to Setup Wizard and verify the package with `aapt dump badging device-agent.apk`. Verify the signing identity against the authorized current release. On the signing workstation, the following PowerShell uses the public certificate fingerprint printed by Android SDK Build Tools.

   ```powershell
   $apk = 'C:\QA\device-agent.apk'
   $signature = & apksigner verify --verbose --print-certs $apk
   if ($LASTEXITCODE -ne 0) { throw 'APK signature verification failed' }
   $matches = @($signature | Select-String 'certificate SHA-256 digest:\s+([a-fA-F0-9]{64})')
   if ($matches.Count -ne 1) { throw 'Confirm the release signer before choosing the certificate digest' }
   $hex = $matches[0].Matches[0].Groups[1].Value
   $bytes = [byte[]]@(for ($i = 0; $i -lt $hex.Length; $i += 2) {
       [Convert]::ToByte($hex.Substring($i, 2), 16)
   })
   [Convert]::ToBase64String($bytes).TrimEnd('=').Replace('+','-').Replace('/','_')
   ```

   Use the output for `ANDROID_AGENT_SIGNATURE_CHECKSUM`. It is the signer certificate fingerprint encoded for Android provisioning. Verify the download and certificate chain from an authorized Android test network. The server's local readiness check validates format and the request scheme. It does not contact the configured host or verify the actual APK contents. [Android apksigner reference](https://developer.android.com/tools/apksigner) · [Android provisioning constants](https://developer.android.com/reference/android/app/admin/DevicePolicyManager#EXTRA_PROVISIONING_DEVICE_ADMIN_SIGNATURE_CHECKSUM)
3. In the server's approved runtime configuration, set the following for the target environment. Preserve separate Android policy and app feature flags. This workflow uses Custom DPC and does not require enabling the legacy EMM module.

   ```dotenv
   ANDROID_MANAGEMENT_ENABLED=true
   APP_URL=https://deicemonitoring.duckdns.org
   ANDROID_AGENT_APK_URL=<approved-HTTPS-URL-to-the-signed-APK>
   ANDROID_AGENT_SIGNATURE_CHECKSUM=<unpadded-base64url-certificate-SHA-256>
   ```

   Ensure the web server exposes authenticated admin requests to Laravel as HTTPS. Setting `APP_URL` alone does not change the request scheme. If TLS terminates before Laravel, use your existing secured proxy/web-server configuration to pass the correct scheme from only trusted infrastructure. Rebuild configuration and refresh services using the approved release process, including `php artisan config:cache` when using cached configuration. Load the enrollment page over HTTPS and use its readiness panel if anything fails.
4. Confirm each operator is an existing **Super Admin** and a member of the intended Android management organization. The dashboard does not bootstrap organizations or let admins grant themselves membership. A trusted server operator may use the existing command to establish an initial organization or membership using a QA or already correctly bound record:

   ```text
   php artisan android-management:authorize "<approved organization>" "<authorized admin email>" "<approved Android device UID>"
   ```

   After bootstrap, authorized operators use the dashboard for each new device. Existing authorized organizations and members do not need to be recreated.
5. On staging with dedicated QA accounts, provision one **Standard Monitoring** device, one **Fully Managed Android** device and authorize an existing Android device from its detail page. Confirm a Super Admin from another organization cannot see or use the protected device. Verify the readiness page, issue a QA ticket, and confirm the 15-minute window and absence of plaintext in administrative audit records.

## Physical acceptance still pending

On first-time Fully Managed provisioning, use an approved spare Android 14 tablet already at Setup Wizard or obtain separate approval before resetting a physical device. Confirm the authorized production or QA DPC build and device provisioning eligibility with the release owner. Generate a fresh ticket only when ready. Scan the QR and complete the Android enterprise notice and consent, then check **Awaiting check-in**, **Enrolled**, **Device Owner**, device UID and last management check-in. Keep QR and ticket values out of screenshots. [Official QR provisioning flow](https://developers.google.com/android/work/play/emm-api/prov-devices)

For a QA device already provisioned as Device Owner, explicitly revoke the management authorization, confirm the old ticket fails, choose **Reauthorize for recovery**, and enter a fresh ticket through the existing Device Agent recovery screen. Verify the existing UID is retained and authenticated management check-in resumes. Record real screenshots and timestamps. The lab tests exercise the server contract with fixtures, so signed APK acceptance, device behavior, and the live server configuration are still open.
