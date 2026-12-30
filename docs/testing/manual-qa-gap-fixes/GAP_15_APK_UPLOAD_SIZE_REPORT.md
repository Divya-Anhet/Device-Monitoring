# GAP-15 Android Enterprise APK upload limit

## Incident and diagnosis

On 30 December 2026 at approximately 12:40 PM IST (07:10 UTC), the live dashboard showed “The APK exceeds the server upload limit” when `DeviceAgent-1.0.8-inventory-refresh-qa-debug.apk` was selected. The local artifact is **4,398,564 bytes (4.1948 MiB)**. Its SHA-256 is `674d3c88d284f56173bf7fac135c445f322517db6f481246daeaa711056861fc`.

| Layer | Evidence |
|---|---|
| Browser | At the audited starting revision `e620883f`, the quoted text was the generic HTTP 413 fallback when the response lacked usable JSON error text. The old browser code had no file-size precheck. The incident response status and deployed asset revision have not been independently captured. |
| Laravel file rule | Both APK endpoints used `max:102400` KiB (100 MiB). The reported file is below that cap. Laravel file-rule failures normally use HTTP 422 JSON. |
| PHP file parsing | A lower `upload_max_filesize` rejects the file with `UPLOAD_ERR_INI_SIZE`. The local default CLI values were `upload_max_filesize=200M` and `post_max_size=256M`. These are local values. The live worker values are unknown. |
| PHP request body | `post_max_size` applies to the complete multipart body. Laravel’s `ValidatePostSize` converts an over-limit `Content-Length` to HTTP 413 before route validation. The previous JSON renderer normally supplied a message, which an intermediary could replace. |
| Reverse proxy, web server or ingress | A request-body limit can return its own 413 before PHP sees the request. The checked-in EC2 deployment workflow builds and deploys application files but contains no proxy or PHP upload-limit directives. The live proxy configuration, logs and failing response were unavailable. |

**Live rejecting layer unconfirmed.** The repository evidence rules out the inspected 100 MiB Laravel file rule as the cause for these 4,398,564 bytes. The result does not distinguish a lower proxy/web-server ceiling from the PHP request-body ceiling or a rewritten upstream response. To establish the exact live layer, correlate the browser request path, timestamp, status, Content-Type and sanitized body with each proxy’s status and upstream status, then with PHP worker logs. A proxy-native body-limit log and no upstream request identify that proxy. A PHP `POST Content-Length … exceeds` warning or a Laravel `php_post_max_size` response identifies the PHP body ceiling. `UPLOAD_ERR_INI_SIZE` or `php_upload_max_filesize` identifies PHP per-file parsing. Share no cookies, credentials or tokens.

**Device Agent eligibility is separate from size.** The reported APK’s package is `com.company.deviceagent`, which is intentionally protected by the existing enterprise catalog policy. After passing the size checks, it is rejected as a protected package in both analysis and finalization. Updating Device Agent requires the authorized in-place upgrade procedure from the [pre-deployment readiness report](PRE_DEPLOYMENT_READINESS_REPORT.md).

## Implementation

- Application limit defaults to **200 MiB** for both analysis and final upload and is configurable with `ANDROID_APK_MAX_UPLOAD_MIB` (1–512 MiB). The effective file limit also respects the PHP file cap and the smaller of PHP’s body cap and any declared upstream body cap. The application reserves 64 KiB against those body caps for normal multipart overhead. Deploy with larger body headroom as specified below. `ANDROID_APK_PROXY_BODY_MAX_MIB` records a verified upstream limit. It does not configure or probe the proxy.
- The upload page displays the effective maximum before selection and rejects oversized files in the browser. Error messages show the selected file and maximum in both MiB and exact bytes. For an upstream 413 without a Laravel response, the browser reports the status and the dashboard’s advertised maximum without assigning the cause to PHP or the proxy.
- Both authenticated upload routes use the same byte-accurate validator. JSON 413 responses distinguish application file limits, PHP per-file limits, and PHP multipart body limits. The legacy form still uses validation feedback when a file reaches its validator. The generic PHP request-body exception behavior outside these two routes is retained.
- Preview and finalization are independently rate-limited. Finalization checks free space before writing to private storage and requires room for the APK plus the configured reserve. An unsuccessful private write is cleaned up. Temporary request files and edge buffers require separate quotas and monitoring because they may be written before Laravel runs.
- Current Android Agents stream and verify downloads up to **100 MiB**. The dashboard identifies this separate ceiling and the backend rejects larger install commands before they are queued. Catalog review and registration up to 200 MiB remain available. Block, unblock and uninstall operations do not download the APK.
- The existing ZIP entry-count, path, uncompressed size and metadata caps, SDK tool timeouts, SHA-256 review binding, signatures, signer approvals and revocations, organization scope, CSRF, authorization, private download, and audit behavior remain in force. No migration or Android Agent update is required for GAP-15.

## Verification

| Check | Result |
|---|---|
| Laravel baseline and final | Baseline **201 tests, 2,666 assertions**. Final **206 tests, 2,729 assertions**, zero failures or skips, using disposable SQLite, PHP `intl`, and a signed fixture with real SDK tooling. Includes exact-byte boundaries, stage-specific errors, storage reserve, and the remote-install cap. |
| Real multipart upload over local HTTPS | Isolated Apache 2.4.58 and PHP 8.2.12 behind a local TLS proxy. A normal signed APK and a properly signed **209,715,200-byte** APK both returned **200 analysis / 201 final upload**. Both private files matched their reviewed SHA-256. |
| Oversize and rejection layers | **209,715,201 bytes** returned **413** on both endpoints with PHP capped at 200 MiB and again at the application boundary with a higher PHP file cap. For the original Device Agent APK, a local PHP 1 MiB file cap returned `php_upload_max_filesize`, PHP 2 MiB body cap returned `php_post_max_size`, and a simulated 1 MiB edge returned an HTML 413 with no upload forwarded upstream. These are controlled reproductions. |
| Device Agent APK | Returned 422 protected-package validation in both routes when the local size limits admitted it. This is the existing catalog restriction. |
| Chromium | Showed the 200 MiB maximum before selection, blocked the +1-byte file before any request, showed both sizes for an HTML 413, and completed signer approval and catalog upload for the normal fixture. |
| Other regression suites | Vite built **63 modules**. Existing Android JVM suite passed. Windows Agent **14 scripts passed** in their declared test order. |

The initial PHP development-server run reset its connection during the 200 MiB upload. The isolated Apache/PHP run passed the entire multipart matrix. No live acceptance or production concurrency test was run.

## Production configuration after authorization

1. Verify the existing rejection first using read-only records around **07:10 UTC**. In the proxy chain, obtain the failing request’s HTTP status and upstream status and inspect the matching location’s effective body limits. For NGINX, a `client intended to send too large body` entry and an empty upstream status identify a local rejection. In PHP-FPM or the active PHP SAPI, record the effective `file_uploads`, `upload_max_filesize`, `post_max_size`, and writable temporary directory. CLI `php -i` alone does not establish worker settings. Retain only sanitized evidence.
2. Approve capacity and security before selecting 200 MiB. Review the ingress cap, request concurrency, slow-upload timeouts, temporary-file quotas, private APK disk capacity and retention. A buffered final request can occupy roughly **620 MiB** across edge spool, PHP upload temp and the private copy before cleanup. Size and monitor each volume for the approved concurrent load. Keep finite ingress body limits and tune ingress rate/concurrency controls. The app reserve is a low-water check, not a filesystem quota.
3. Set the application configuration below in the approved environment. Record **the smallest verified upstream body cap** in `ANDROID_APK_PROXY_BODY_MAX_MIB`. If a CDN or ingress has a fixed smaller cap, use that supported capacity and verify the resulting lower displayed limit. An unset or zero declaration leaves the upstream cap unknown.

   ```dotenv
   ANDROID_APK_MAX_UPLOAD_MIB=200
   ANDROID_APK_PROXY_BODY_MAX_MIB=210
   ANDROID_APK_STORAGE_RESERVE_MIB=512
   ```

4. Configure the PHP worker serving both APK endpoints. `upload_max_filesize=200M` limits the actual file. `post_max_size=210M` gives **10 MiB** for multipart overhead. Confirm the actual upload temporary directory is writable and capacity-monitored. Tune `max_input_time`, `memory_limit` and process timeouts for the measured worker and network. Keep sensitive PHP errors out of response bodies and verify ZIP, `proc_open`, `aapt`, Java and `apksigner` from the worker context.

   ```ini
   file_uploads = On
   upload_max_filesize = 200M
   post_max_size = 210M
   ```

5. Give every web/edge hop at least **220,200,960 bytes** of request-body capacity on both `POST /admin/android-apps/{organization}/analyze` and `POST /admin/android-apps/{organization}`. In NGINX use `client_max_body_size 210m;` in the existing effective route scope. Verify the final PHP/front-controller location if the request is internally redirected. In Apache use `LimitRequestBody 220200960` in the existing matching virtual host or upload location scope. Apply the equivalent to a CDN, load balancer or other proxy. Do not raise limits on unrelated upload routes unnecessarily or set any limit to unlimited. Preserve the application’s JSON errors where the proxy forwards status responses.
6. Validate proxy configuration syntax with `nginx -t` or `apachectl configtest`, then reload the actual PHP/web service only within the approved change window. Build and deploy the matching Laravel and Vite assets, rebuild Laravel’s configuration cache with `php artisan config:cache`, and verify the active worker and dashboard show the intended settings. Test with an authorized non-protected signed fixture in staging below, at, and one byte above the limit. Confirm browser messaging, both endpoints, private reads, signer revocation, and successful finalization. For rollback, restore the prior application/assets and approved worker and proxy limits together.

References for limit semantics: [PHP upload settings](https://www.php.net/manual/en/ini.core.php), [PHP file-upload error codes](https://www.php.net/manual/en/features.file-upload.errors.php), [NGINX client body limit](https://nginx.org/en/docs/http/ngx_http_core_module.html#client_max_body_size), and [Apache LimitRequestBody](https://httpd.apache.org/docs/current/mod/core.html#limitrequestbody).

No production configuration was changed. No production upload, deployment, Git push, or remote device update was performed.
