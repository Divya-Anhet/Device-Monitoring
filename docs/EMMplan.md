# EMM Integration: Implementation Plan

## Goal
Add an Android EMM module to the existing Laravel device-monitoring project. Admins create custom policies in our dashboard; Laravel applies them through a third-party EMM API (first candidate: ManageEngine MDM Cloud). Devices are company-owned, Fully Managed (Device Owner). Test device: Honor Pad 9, Android 14.

Out of scope: custom DPC, Windows policy management through EMM.

## Rules for the coding agent
1. Read the codebase first (routes, models, migrations, auth/roles, audit log, Android agent manifest). Report findings and a file-level plan before editing.
2. Work on branch `feature/emm-integration`. Do not push to `main` or deploy.
3. Additive only. Do not change existing monitoring behaviour.
4. Never invent API endpoints, fields or responses. Confirm each against official docs or a real trial response. If unconfirmed, stop and ask.
5. Secrets only in `.env`. Never log tokens.
6. Do one phase at a time. Stop after each for approval.
7. Run `php artisan test` after each phase. Tests use `Http::fake()`, never real devices.
8. Never run a real wipe or lock without explicit human approval.

## API reference (starting point)
Docs: https://www.manageengine.com/mobile-device-management/help/api/cloud/api-index.html

Auth: Zoho OAuth token (`Authorization: Zoho-oauthtoken <token>`). Base domain depends on the account's data centre.

| Purpose | Method and path |
|---|---|
| Devices | `GET /api/v1/mdm/devices` |
| Create profile | `POST /api/v1/mdm/profiles` |
| Passcode | `POST /api/v1/mdm/profiles/{id}/payloads/androidpasscodepolicy` |
| Restrictions | `POST /api/v1/mdm/profiles/{id}/payloads/androidrestrictionspolicy` |
| Kiosk | `POST /api/v1/mdm/profiles/{id}/payloads/androidkioskpolicy` |
| Publish | `POST /api/v1/mdm/profiles/{id}/publish` |
| Assign profile | `POST /api/v1/mdm/devices/{id}/profiles` |
| Install apps | `POST /api/v1/mdm/devices/{id}/apps` |
| Lock | `POST /api/v1/mdm/devices/{id}/actions/lock` |

**Unconfirmed:** wipe endpoint, per-app permission control (camera, microphone, location), unknown-sources setting, app blocklist request format.

## Phases

### Phase 1: API verification (human + agent)
- Human: create trial account and OAuth credentials.
- Agent: write `docs/emm-api-verification.md` covering every requirement: endpoint, request, response, status (Confirmed / Missing). Add a read-only `php artisan emm:check` command.
- Gate: every mandatory requirement has a confirmed API.

### Phase 2: Proof of concept on a spare Honor Pad 9
- Factory reset and enroll (this erases the tablet).
- Verify: agent install and re-enroll, app install/uninstall/block, camera/mic deny, kiosk and exit, lock, wipe, status sync.
- Check which agent permissions (Usage Access, All files access) still need manual grant.
- Check the current agent is not itself Device Owner.
- Gate: all pass. Otherwise evaluate Scalefusion and confirm it has a policy-create API.

### Phase 3: Foundation
- `config/emm.php`; flags `EMM_ENABLED=false`, `EMM_WIPE_ENABLED=false`.
- `EmmProvider` interface, `ManageEngineProvider`, token refresh, rate-limit handling, retries for safe requests only.
- Tables: `emm_devices` (linked to existing `Device`), `emm_policies`, `emm_policy_versions`, `emm_policy_assignments`, `emm_commands`.

### Phase 4: Policy Builder UI
Create, edit, version and assign policies to devices or groups. Super Admin only.

### Phase 5: Apps
Install, uninstall, allow/block.

### Phase 6: Security
Permissions, password rules, device restrictions, unknown app installs.

### Phase 7: Kiosk
Single and multiple app modes, with a tested exit procedure.

### Phase 8: Lock and wipe
Role check, typed confirmation, audit log, no automatic retry for wipe.

### Phase 9: Compliance
Applied / Pending / Failed per device, with error reason and last sync time.

### Phase 10: Pilot and rollout
Small pilot, written rollback and unenroll steps, then full rollout.

## Done means
- Each feature verified on a real device, not only by an API success response.
- Unsupported features are hidden or marked in the UI, never shown as Applied.
- All existing and new tests pass.