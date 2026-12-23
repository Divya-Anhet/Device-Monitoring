# ManageEngine MDM Cloud — API Verification Matrix

**Provider:** ManageEngine Mobile Device Manager Plus (MDM) Cloud  
**Reference Docs:** https://www.manageengine.com/mobile-device-management/help/api/cloud/api-index.html  
**Auth Mechanism:** Zoho OAuth 2.0 (`Authorization: Zoho-oauthtoken <access_token>`) via data-center accounts URL (`https://accounts.zoho.<tld>/oauth/v2/token` with `grant_type=refresh_token`).  
**Live Trial Status:** **Pending credentials** — `.env` does not yet contain `EMM_BASE_URL`, `EMM_ZOHO_ACCOUNTS_URL`, `EMM_ZOHO_CLIENT_ID`, `EMM_ZOHO_CLIENT_SECRET`, or `EMM_ZOHO_REFRESH_TOKEN`. Run `php artisan emm:check` once trial credentials are configured.

---

## Endpoint Verification Matrix

| # | Requirement | Method & Endpoint | OAuth Scope | Status | Notes / Limitations |
|---|---|---|---|---|---|
| 1 | List managed devices & sync status | `GET /api/v1/mdm/devices` | `MDMOnDemand.MDMDeviceMgmt.READ` | **Confirmed (Docs)** | Live response fields to be verified with `php artisan emm:check`. |
| 2 | Create profile | `POST /api/v1/mdm/profiles` | `MDMOnDemand.MDMDeviceMgmt.CREATE` | **Confirmed (Docs)** | Creates container profile before adding payloads. |
| 3 | Passcode policy payload | `POST /api/v1/mdm/profiles/{id}/payloads/androidpasscodepolicy` | `MDMOnDemand.MDMDeviceMgmt.CREATE` | **Confirmed (Docs)** | Enforces PIN/password complexity, min length, max failed attempts, auto-lock. |
| 4 | Restrictions policy payload (camera, mic, unknown sources) | `POST /api/v1/mdm/profiles/{id}/payloads/androidrestrictionspolicy` | `MDMOnDemand.MDMDeviceMgmt.CREATE` | **Confirmed (Docs)** | Exact JSON field names for Honor Pad 9 / Fully Managed mode must be verified in live trial (`GET .../payloads/androidrestrictionspolicy/payloaditems/{payload_id}`). |
| 5 | Kiosk mode payload (single / multi-app) | `POST /api/v1/mdm/profiles/{id}/payloads/androidkioskpolicy` | `MDMOnDemand.MDMDeviceMgmt.CREATE` | **Confirmed (Docs)** | Exit procedure supported via profile disassociation (`DELETE /api/v1/mdm/devices/{id}/profiles/{profile_id}`) or admin exit passcode. |
| 6 | Publish profile | `POST /api/v1/mdm/profiles/{id}/publish` | `MDMOnDemand.MDMDeviceMgmt.CREATE` | **Confirmed (Docs)** | Must be called before assigning profile to devices. |
| 7 | Assign / remove profile on device | `POST /api/v1/mdm/devices/{id}/profiles` / `DELETE .../profiles/{profile_id}` | `MDMOnDemand.MDMDeviceMgmt.CREATE` / `DELETE` | **Confirmed (Docs)** | Also supports `GET /api/v1/mdm/devices/{id}/profiles` for compliance status. |
| 8 | App install / uninstall | `POST /api/v1/mdm/devices/{id}/apps` / `DELETE /api/v1/mdm/devices/{id}/apps` | `MDMOnDemand.MDMDeviceMgmt.CREATE` / `DELETE` | **Confirmed (Docs)** | Requires Managed Google Play / Enterprise app catalog IDs in ManageEngine. |
| 9 | App blocklist (blacklist) | `POST /api/v1/mdm/blacklist/devices`, `POST /api/v1/mdm/blacklist/groups`, `GET /api/v1/mdm/blacklist/status` | `MDMOnDemand.MDMInventory.CREATE` / `READ` | **Confirmed (Docs)** | Requires `resource_ids` and `app_group_ids` (ManageEngine app group IDs). |
| 10 | Remote lock | `POST /api/v1/mdm/devices/{id}/actions/lock` | `MDMOnDemand.MDMDeviceMgmt.CREATE` | **Confirmed (Docs)** | Never auto-retried on failure. |
| 11 | Remote wipe / deprovision | `POST /api/v1/mdm/devices/{id}/actions/{action_name}` (`GET .../actions` to inspect) | `MDMOnDemand.MDMDeviceMgmt.CREATE` | **Unconfirmed (Docs) / Gated** | Exact action name (`corporate_wipe` vs `complete_wipe`) and payload must be verified via `GET /api/v1/mdm/devices/{id}/actions` in live trial. Disabled by default (`EMM_WIPE_ENABLED=false`). |
| 12 | Per-app runtime permissions (camera/mic/location) | `androidrestrictionspolicy` / `app_permission` | `MDMOnDemand.MDMDeviceMgmt.CREATE` | **Unconfirmed (API Schema)** | Documented in ManageEngine Android Enterprise UI; exact REST payload keys unconfirmed without live trial inspection. Marked `Unsupported / Unconfirmed` in Policy Builder UI until verified. |
| 13 | Device Agent permissions (`PACKAGE_USAGE_STATS`, `MANAGE_EXTERNAL_STORAGE`) | N/A (OS restriction) | N/A | **Platform Limitation** | On Android 11+, `MANAGE_EXTERNAL_STORAGE` cannot be silently granted by Device Owner or EMM; requires manual user grant in Special App Access. |
