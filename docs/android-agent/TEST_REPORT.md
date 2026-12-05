# Android Agent — Test Report

**Test Environment:**
- Device: Honor Tablet (`HEY2_W09`, `HNHEY2-Q`), Android 14 (SDK 34), Device Admin active (`force-lock`), NOT Device Owner
- Backend: Laravel 12 local development server + PHPUnit automated test suite (`php artisan test`)
- Agent APK: `com.company.deviceagent` (Phase A debug build)

---

## Automated Backend Tests (`php artisan test`)
Latest executed run: **96 passed (724 assertions)** — 0 failures (`Tests\Feature\AndroidSupportTest` + all Windows regression tests).

---

## Live Hardware & Integration Test Matrix

| # | Test Case | Expected Behavior | Status | Notes / Evidence |
| :--- | :--- | :--- | :--- | :--- |
| 1 | **Enrollment** | Tablet enrolls via `ENROLL-*` token, receives `device_token`, shows Enrolled on dashboard | **Pass** | Verified device `DEV-PRRA3LEF` (`HONOR Pad 9`) enrolled and syncing in DB & dashboard. |
| 2 | **Heartbeat** | Agent posts `/heartbeat` every 30s (`HTTP 200`), device stays Online (`120s` threshold) | **Pass** | Observed `HTTP POST /heartbeat -> 200` and `next_interval=30s` in `adb logcat -s DeviceAgent`; verified in `AndroidSupportTest`. |
| 3 | **Lock** | Full-screen `OverlayLockManager` blocks device UI and locks display (`overlay+lockNow`) | **Pass** | Confirmed working on Honor tablet (`HEY2_W09`, Android 14); logcat recorded `OverlayLockManager: overlay added` and `mode=overlay+lockNow`. |
| 4 | **Power button / swipe-up / Recents while locked** | Overlay consumes touch/nav gestures; screen re-locks ~1s after power wake | **Pass** | Confirmed as part of Lock/Unlock validation on Honor tablet (`HEY2_W09`). |
| 5 | **Unlock** | Admin Unlock clears `admin_locked`, dismisses overlay, marks command `success` | **Pass** | Confirmed working on Honor tablet (`HEY2_W09`); command record logged `"Admin lock released"`. |
| 6 | **Unlock clears `Locked` badge** | Connectivity card drops `Locked` badge immediately after Unlock completes (`SysInfo` fix) | **Not tested after APK reinstall** | Cause identified and fixed in `SysInfo.kt` + `AgentService.kt`; backend flow passes in `AndroidSupportTest::test_unlock_clears_locked_badge_when_agent_reports_unlocked_state`; live APK reinstall & tablet re-test pending Task A completion. |
| 7 | **Lock persistence after force-close and reboot** | Overlay re-attaches after Recents swipe kill (`1.5s` alarm) and after device reboot (`BootReceiver`) | **Not tested** | Persisted lock re-attachment verified on app upgrade (`MY_PACKAGE_REPLACED` in logcat); explicit force-close wait and full hardware reboot tests remain to be run. |
| 8 | **Restart** | Device Owner reboots; non-Device-Owner reports clear failure without UI popup | **Not tested (TBD pending Task A)** | Previously triggered a blurred popup on tablet; root cause capture and fix queued in **Task A**. |
| 9 | **Current Activity** | Opening an app (e.g., Chrome) populates dashboard Current Activity card | **Not tested (end-to-end UI); API ingest Pass** | Observed `UsageCollector` scanning events and `HTTP POST /activities (2) -> 200` in logcat; interactive Chrome-to-dashboard verification pending. |
| 10 | **Offline on minimize** | Foreground service (`isForeground=true`) keeps heartbeats running after minimizing app | **Not tested (2+ min minimize); Service FGS Pass** | Verified `isForeground=true` (`types=40000000`) via `dumpsys activity services` and applied Honor `appops`/`standby-bucket active`; multi-minute minimized stability test pending. |
| 11 | **Screen View on Android** | UI button disabled (`Not supported on Android yet (Phase B)`); server rejects direct request | **Pass** | **Not supported (Phase B: planned)**. Verified via `AndroidSupportTest::test_screen_view_is_disabled_and_rejected_for_android_devices`. |
| 12 | **Provisioning QR hidden** | `ANDROID_SHOW_PROVISIONING_QR=false` hides QR block while showing `ENROLL-*` token | **Pass** | Verified via `AndroidSupportTest` (both `false` default and `true` override). |
