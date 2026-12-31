# GAP-20 and GAP-21 incident evidence request

**Device:** ID 7, UID DEV-VRILEXJF, Windows service build 20261231-0917-svc1. **Screen View session:** 23. **Range:** 31 December 2026, 14:34:00–14:40:00 IST, or 09:04:00–09:10:00 UTC. If available, include one minute either side for boundary events. Agent startup was at 14:34:56 IST (09:04:56 UTC). Cadence returned to 5 seconds at 14:37:52 IST (09:07:52 UTC). The last observed agent log entry was 14:38:12 IST (09:08:12 UTC).

## Log files and records

- **Windows Agent:** C:\ProgramData\DeviceAgent\agent.log, agent.log.1 and service.log. Retain heartbeat completion/failure, HTTP status or timeout, child start/exit, pipe and helper state, and session 23 capture/upload metadata. Preserve these before any restart.
- **Laravel:** storage/logs/laravel.log for the single channel or storage/logs/laravel-2026-12-31.log for the daily channel. For a deployed LOG_CHANNEL that forwards elsewhere, obtain the matching application records from that sink. Retain exceptions and controller route/time/request ID.
- **Ingress or reverse proxy:** use configured HTTP access and error logs for the management vhost. Common paths are /var/log/nginx/access.log and /var/log/nginx/error.log, /var/log/apache2/access.log and /var/log/apache2/error.log, or the configured vhost log files. For IIS use %SystemDrive%\inetpub\logs\LogFiles\W3SVC… or the configured W3C path. Include matching load balancer, CDN or WAF records if those systems front the app.
- **Scheduler:** existing service, journal or task stdout for monitoring:maintain-screen-sessions, especially activity for session 23.
- **Read-only application records:** screen_sessions row 23 and audit events screen.request, screen.allow, screen.deny, screen.stop and screen.end. Include status, requested/responded/started/ended times, last_frame_at, frame_count, end_reason and audit correlators. Also confirm the deployed backend release identifier, configured frame size limit and proxy timeouts, and whether upload and retrieval workers shared the same private frame storage. The current last_seen_at value alone cannot establish historic delivery.

## Request filters

| Route | Fields to retain |
| --- | --- |
| POST /api/v1/devices/heartbeat | Start/end, status, proxy/upstream duration, request ID, and heartbeat_interval and screen_session.id/status if already available. |
| POST /api/v1/devices/activities | Status, timing and whether activity requests continued while heartbeats stopped. |
| POST /admin/devices/7/screen-sessions | Request timestamp, status and returned session ID. |
| POST /api/v1/devices/screen-sessions/23/acknowledge, /respond and /end | Status, latency and the recorded allow/deny or end reason. Acknowledge may be absent for Windows. |
| POST /api/v1/devices/screen-sessions/23/frame | Whether ingress and Laravel received a request, status (including 401, 403, 413, 422, 429 and 5xx where applicable), Content-Type, request length, duration, and validation or storage error class. |
| GET /admin/screen-sessions/23/status and /frame | Status and duration, frame_count, last_frame_at and has_frame if available. |
| POST /admin/screen-sessions/23/stop | Timestamp and terminal status/reason, if issued. |

Correlate device ID, session ID, UTC time and request IDs. Distinguish zero observed frame requests from sampling or unavailable logs. Keep request sizes and status codes. Redact headers carrying credentials, enrollment tokens, DPAPI files, cookies, request and response frame bodies, employee names and screen contents. Existing archived records suffice for this request. The reproducible local fixes and pending live attribution are documented in the [GAP-20/GAP-21 report](../windows-heartbeat-screen-view-fixes/IMPLEMENTATION_AND_TESTING_REPORT.md).
