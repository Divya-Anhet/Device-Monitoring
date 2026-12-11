New Requirements — Verification & Plan (no code changes yet)

Date: 2026-12-11 Status: Verification only. Nothing in this document has been implemented. Confirm the open questions below, then this becomes the implementation ticket.

0. Already confirmed done (from the last Antigravity report)
Item	Status
StoreDeviceRequest → employee_id restricted to active employees	✅ Done (Rule::exists('employees','id')->where('status','active')), per report. No action needed.
Zone/location on enroll form + dashboard filter	✅ Done, 107 tests passing.
Fast heartbeat during screen session (5s idle / 3s active)	✅ Done.
Browser + download history admin page	✅ Already existed at /admin/devices/{id}/browser.
1. "Request View → don't ask employee permission"

Read as: when an admin clicks "View screen", skip the on-device consent prompt (screen_consent.ps1 / Android consent step) and start streaming directly.

Current behavior (confirmed in earlier summaries, not yet re-verified against latest code):

Admin requests a screen session → ScreenSession created with status requested.
Agent heartbeat picks it up, shows a consent prompt to the employee.
Only after the employee accepts does status move to active and frames start uploading.
ALLOW_FUTURE / "Pre-approved" mode already exists as a standing-approval setting, separate from a one-off bypass.

Gap: there is no path today for an admin to start a session without the consent step, other than the employee having pre-approved standing access.

⚠️ Question before implementing (please confirm, don't skip this):

Should this apply to every admin, or only Super Admins?
Is this meant to replace consent entirely, or add a toggle (e.g. a checkbox "Request without prompting" visible only to roles you choose) so most sessions still ask, and silent viewing is an explicit, logged exception?
Should the on-device indicator (the recording/viewing badge) still show, even without a consent prompt? Removing both the prompt and the indicator is a bigger change than removing just the prompt — want to confirm which one you mean.
Any legal/HR sign-off needed on your end before this ships, given it removes a consent step from an employee-monitoring feature? (Not something I can judge for you — flagging so it's a deliberate decision, not a side effect of a code change.)

Planned implementation once confirmed:

Add a requires_consent flag on the screen-session request (default true), settable per request by an authorized role.
When false: server sets session straight to a "pending start" state agent can begin streaming from immediately, skips the consent timeout, but still writes the ALLOW_FUTURE-style audit log entry and (per your answer to Q3) still shows the on-screen indicator.
Audit log entry explicitly tagged consent_bypassed_by_admin for compliance traceability.
2. "Reassign employee → popup problem"

Status: need more detail — cannot plan a fix yet.

This is reported as a bug, but no description of what goes wrong (error message, blank popup, wrong data shown, popup doesn't close, wrong employee listed, validation error, etc.) and no repro steps.

⚠️ Question before implementing:

What exactly happens — screenshot or exact error text if there is one?
Which screen: device list "Reassign" action, or device details page?
Does it happen for every device, or only some (e.g. devices with an active screen session, or devices already assigned)?

Planned approach once details are provided:

Reproduce with the steps given.
Check the reassign endpoint/controller and the popup's Blade/JS for the actual cause (likely candidates: stale employee list not re-fetched, CSRF token expiring if the popup stays open, or a validation rule rejecting a valid reassignment — e.g. the same active-employee restriction from Section 0 blocking a reassignment to an employee who's valid but filtered out by a stricter query).
Fix and add a regression test for this specific flow.
3. "When employee uninstalls the agent (both platforms) → admin must get notified"

Current behavior: uninstalling the agent just stops heartbeats. The device falls offline after the configured offline_after_seconds window — same as a laptop being shut down or losing network. There is no way today to distinguish "uninstalled" from "temporarily offline," and no notification mechanism (email/in-app alert) exists for either case.

Gap confirmed — real feature work, not a quick fix.

⚠️ Question before implementing:

Notification channel — in-app banner/alert on the dashboard, email, or both?
Do you want to distinguish "uninstalled" from "just offline" at all? True uninstall detection needs an active signal:
Windows: an uninstaller hook (NSIS/MSI custom action) that calls a "goodbye" API endpoint before removing files — reliable, but only fires for a clean uninstall through the installer, not if the service/folder is just deleted by hand.
Android: register a PACKAGE_FULLY_REMOVED broadcast-style signal if possible under Device Admin mode (needs checking — Device Admin deactivation often fires before full removal, so there may be a detectable "admin deactivated" event even without a goodbye call).
Without this hook, the best you can do is "offline longer than N minutes/hours" — which will also fire for a dead battery, airplane mode, or network outage, so it's a heuristic, not a certainty.
If a heuristic ("offline too long") is acceptable, what threshold — same as current offline window, or a longer one (e.g. 24h) to reduce false alarms?

Planned implementation once confirmed:

Add an uninstall "goodbye" API endpoint; call it from the Windows uninstaller and (if feasible) from the Android Device Admin deactivation hook.
Add a device_status_logs entry type uninstalled written on that call.
Add a scheduled check (reusing maintain-screen-sessions's scheduler) that flags devices offline past a configurable threshold as possibly_uninstalled if no clean goodbye was received.
Notification: dashboard alert banner by default; email via Laravel notifications if you confirm channel in Q1.
4. Windows agent 401 handling — developer ticket only, not for demo

Per your instruction: this is tracked as a known gap, not shown in the demo, and answered honestly only if asked.

Current state: agent.js's handleUnauthorizedReset('heartbeat') already exists and is called on a 401 during heartbeat (seen in the heartbeat code reviewed earlier). What's unverified is whether it:

(a) fully clears config.json (device token/secret) on disk, and
(b) stops the agent process/service cleanly afterward, rather than looping retries against a dead token.

Action: ticket only — file as a developer task to verify/fix handleUnauthorizedReset does both (a) and (b), with a test that revokes a device's token server-side and confirms the local config.json is cleared and the agent exits or re-enters an "unenrolled" state rather than retrying forever. No demo mention; if asked in a meeting, answer honestly that it's a known open item being verified.

5. Admin should be able to add zones and locations (not just config file)

Current state: config/zones.php is a static PHP array. Adding a zone or location today means editing that file and deploying/clearing config cache — admins cannot do this from the UI.

Gap confirmed — needs a DB-backed admin screen, not a quick fix.

⚠️ Question before implementing:

Who can manage zones/locations — Super Admin only, or any admin role?
Should this be a dedicated "Manage Zones" admin page (list, add, rename, delete), or just an inline "+ Add new zone/location" option right inside the device enroll form's dropdowns?
If a zone or location is deleted while devices still reference it, what should happen — block the delete, or keep it on existing devices but hide it from the dropdown for new ones?
Should the 3 current sample zones (Chennai, Bengaluru, Coimbatore) and their locations be kept as the starting data, or do you have the real list to seed instead?

Planned implementation once confirmed:

New zones table (id, name, unique) and locations table (id, zone_id, name, unique per zone).
Migration to seed existing config/zones.php values into these tables (so nothing already in use breaks).
Admin CRUD screens (or inline add, per your answer to Q2) for zones and locations.
StoreDeviceRequest and DashboardController filter switch from reading config('zones') to querying the new tables.
zone-location.blade.php partial updated to load options from the DB instead of config('zones').
6. Add "Asset code" field when creating a device — must be unique

Current state: devices table has no asset-code / asset-tag column. StoreDeviceRequest has no such field, and create.blade.php has no input for it.

Gap confirmed.

⚠️ Question before implementing:

Format — plain free text, or a fixed pattern you use for physical asset tags (e.g. AST-00123)? If there's a company format, give it so validation can enforce it.
Required for every new device, or optional (nullable) so it doesn't break devices already enrolled before this field existed?
Editable later (e.g. if a physical tag is swapped), or fixed once set at enrollment?

Planned implementation once confirmed:

Migration: add asset_code (string, nullable unless you confirm required) with a unique index on devices.
StoreDeviceRequest: add 'asset_code' => ['required'|'nullable', 'string', 'max:50', 'unique:devices,asset_code'] (pattern rule added if you give one in Q1).
create.blade.php: add the Asset Code input field (likely next to Device Name).
Show asset_code on the device details page and in the dashboard device table.
Suggested order once questions are answered
Reassign-employee bug (once repro steps are in) — likely small, fix first.
Asset code field (Section 6) — small, self-contained, can go out quickly once format is confirmed.
Dynamic zones/locations (Section 5) — do this before or alongside the asset code field, since both touch the enroll form.
Consent-bypass toggle for Request View (Section 1) — needs your policy answers first.
Uninstall detection + notification (Section 3) — biggest piece, needs channel/threshold decisions.
Windows 401 cleanup — developer ticket, independent of the above, can run in parallel.

Nothing above has been coded. Reply with answers to the ⚠️ questions (or "go with your suggested default" for any of them) and this plan becomes the implementation brief for Antigravity.