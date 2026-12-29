# Phase 7 Android MDM manual-test blockers

## APK upload fails during manifest inspection

The upload checks the declared digest first, then runs `aapt dump badging` from the PHP web process. The reported message came from the process wrapper. That wrapper previously used the same manifest error for tool lookup, startup, timeouts and an actual manifest rejection. The production web worker's exact failure is unverified. On the local Windows runtime, Symfony Process failed with the bare `aapt` command and parsed the same APK immediately using the absolute SDK executable path.

[ApprovedAndroidApk.php](../../../app/Services/ApprovedAndroidApk.php) now checks executable or JAR availability and reports unavailable SDK tools as HTTP 503 for API clients. The dashboard shows the message on the catalog form. Its server log records an inspection stage, reason and exit code without APK contents. It recognizes the Windows Android SDK signing launcher and uses its SDK JAR directly with a resolved Java binary. It can find one package record after a diagnostic preamble and continues to reject ambiguous, split, protected, or mismatched packages. Nonzero SDK exits still fail validation. Signature verification, the organization-specific signer allowlist and file checksum checks remain mandatory.

## Dashboard security policy update returns 500

A valid existing-policy form submits `catalog_form`. That branch preserves runtime permission and kiosk settings using `AndroidExperienceSettings::DEFAULTS`, but the controller omitted the service import. The new regression reproduced HTTP 500 and PHP's class-not-found error in `App\Http\Controllers\Admin\AndroidExperienceSettings`. The transaction stopped before the new version was inserted.

[AndroidPolicyController.php](../../../app/Http/Controllers/Admin/AndroidPolicyController.php) now imports the service from its actual namespace. The same dashboard form creates version 2 and stale edits are still rejected. No database migration or modification to version 1 is required.

## Signed QA fixtures

Both APKs are unchanged copies of the previously used Phase 5 fixtures. Each has one verified signer, version code **1**, and a distinct launcher activity ending in `.Sample`.

| APK | Package | APK SHA-256 |
|---|---|---|
| [Kiosk Lab 1](../../../dist/Android-MDM-QA-Kiosk-1-v1.apk) | `org.example.kiosklab1` | `3607cc3f6b9807636fa82aa75dcf49b7cfe171f17867e78b5bad1523d6711b2a` |
| [Kiosk Lab 2](../../../dist/Android-MDM-QA-Kiosk-2-v1.apk) | `org.example.kiosklab2` | `6c9c4251e9b28ec5ab5afb38e37a4a5b46025ff578aec5e61a75bb029120fb18` |

**Signing certificate SHA-256** `774640ae5255c6c0c75f91278539a21ae0a174f3c5064c05f41e2e7084a68cd1`. The [Phase 5 emulator transcript](../phase-5/logs/P503_native.txt) records approved installs for both packages. The live organization’s allowlist was not inspected. If this fingerprint is missing, the catalog must reject the upload until the signer is approved for that organization.

## Deployment checklist

1. Deploy the scoped Laravel changes through the normal approval process. Install or locate the official SDK Build Tools on the server's OS. Use `aapt` from that package and the same package's `lib/apksigner.jar`. [Android SDK Build Tools](https://developer.android.com/tools/releases/build-tools)
2. Configure the effective web release environment using absolute, server-local paths. For example, on Linux with the SDK in `/opt/android-sdk`:

   ```dotenv
   ANDROID_AAPT=/opt/android-sdk/build-tools/35.0.0/aapt
   ANDROID_APKSIGNER=/opt/android-sdk/build-tools/35.0.0/lib/apksigner.jar
   ANDROID_APKSIGNER_JAVA=/usr/bin/java
   ```

   On Windows use the equivalent paths to `aapt.exe`, the SDK JAR and `java.exe`. If the project uses a cached Laravel configuration, rebuild it after applying the approved environment changes. Confirm the actual PHP web worker can use `proc_open` under the server's execution policy, run both executables and read the SDK JAR and upload directory.
3. From the PHP service account and its deployment runtime, run the configured `aapt dump badging <QA-apk>` and `java -jar <apksigner.jar> verify --min-sdk-version 31 --print-certs <QA-apk>`. If the dashboard still reports a tool problem, look for `Android APK inspection unavailable` in Laravel's log and use the recorded stage and reason. [Android APK signer](https://developer.android.com/tools/apksigner)
4. Confirm the test signer is approved for the target organization before uploading. Enter the verified package, version and digest. Reopen the existing security policy in the dashboard before submitting so the form carries the current expected version. Confirm version history includes the old and new versions.

The live deployment, emulator device 17, and physical Honor Pad 9 were left untouched.


## Verification results

- Before the change, the new dashboard-form regression reproduced HTTP 500 with a missing-class error.
- After the change, the focused Android catalog, policy and experience suites passed **9 tests and 140 assertions**. The dashboard form created version 2 and the stale-edit check still passed.
- Laravel's actual SDK process runner parsed both QA manifests. It verified both signatures using the explicit SDK signing JAR and using the Windows SDK launcher path. No app catalog records were created during this inspection.
- The full SQLite regression suite passed **187 tests and 2,378 assertions** on the final run. One existing enrollment test failed in the initial full run and passed in isolation and on the final run.
- Production PHP process configuration, live policy updates, and APK installation on device 17 remain unverified.
