# Android screen viewing and remote support

## Deliver in this order

1. **Enrollment and assignment consent.** Store the device, employee, assignment, notice version, and server-recorded acceptance time. Show the notice in both Android enrollment paths and to existing employees when consent is missing. The notice describes optional RustDesk Accessibility input. Every capture still needs fresh Android approval.
2. **Live viewing.** Deliver the request through heartbeat, show the employee who requested it, and acknowledge that the device is awaiting consent. Use Android MediaProjection and the existing authenticated JPEG endpoint. Show an ongoing notification with a stop action. Keep only the latest frame and discard it when the session closes.
3. **Capability gates.** Each Android heartbeat reports whether HTTPS and screen sharing notifications are available. Laravel also requires current assignment consent. Older agents may continue telemetry and need an upgrade to turn on the Android viewing button. RustDesk controls remain unavailable until the provider integration is ready.
4. **Attended remote control.** Set up self-hosted RustDesk and validate real devices before enabling the control. Track invitations and actual provider sessions separately so approvals, connection times, and durations are accurate.

## Deployment and validation

- Apply the Laravel migration and deploy the updated dashboard. Build and sign the Android APK against the dashboard's verified HTTPS origin.
- On a physical phone or tablet, accept the enrollment notice and enable Android notifications. Request screen viewing and verify the dashboard progresses from requested to awaiting consent to active.
- Exercise deny, approval timeout, device lock, dropped network, and stop from each side. Verify the frame becomes unavailable and check the Screen Sessions report.
- Verify the Windows viewer separately. Android's default JPEG interval is 750 ms and can be configured using `ANDROID_SCREEN_FRAME_INTERVAL_MS` (minimum 500 ms). Measure server load and frame latency on the demo devices.

## Attended RustDesk setup and verification

The dashboard uses RustDesk for the actual remote connection. The application records requests, employee responses, handoffs, and dashboard closure. RustDesk prompts the employee again when the administrator connects. There is no stored RustDesk password and closing the dashboard request does not disconnect RustDesk.

1. Provision the approved RustDesk relay and configure both clients for it. Configure the controlled client for click confirmation and verify the required permissions with the device user. The Android agent detects the standard RustDesk Android app and notifications. The Windows agent detects RustDesk installed in the standard Program Files directory. Both agents require the dashboard's HTTPS URL for remote support.
2. Deploy the Laravel code and run its migrations. Leave `RUSTDESK_SUPPORT_ENABLED=false` until the organization has approved the native client settings and completed a manual attended connection on each target platform. Then set it to `true` and refresh the Laravel configuration cache.
3. Update both device agents. On the dashboard, open the device's **Remote Support setup and history** page and register its RustDesk ID. The device must be online, unlocked, and ready. Android also requires the assignment's support consent.
4. As an administrator, start a request. On the endpoint, approve or decline the Device Agent prompt. On Android, open the notification first. An approved request allows its requesting administrator to open the RustDesk handoff. Confirm the incoming connection again in RustDesk on the device. Test input and explicitly disconnect in RustDesk before closing the dashboard request.
5. To verify actual connect and disconnect times, an administrator can configure `RUSTDESK_AUDIT_URL` with the RustDesk Server Pro HTTPS origin and set a read-only Audit Logs API token through `RUSTDESK_AUDIT_TOKEN`. Use **Check RustDesk connection** with the controlling client's RustDesk ID. Laravel looks for one matching remote-desktop connection from those two peers within three minutes of the handoff, and records timestamps only when the provider returns matching evidence. Review the provider's log when there is no matching record or more than one candidate. See [RustDesk Server Pro audit logs](https://rustdesk.com/docs/en/self-host/rustdesk-server-pro/audit-logs/).

Test Deny, expiry, a different device's response, an offline device, closing before launch, and reconnecting after the employee disconnects. Native-device acceptance, relay readiness, and Server Pro response compatibility must be verified against the organization's actual installed versions before rollout.

## RustDesk launch prerequisites

- Establish the production HTTPS hostname and obtain the AWS change approval for the relay. Self-host RustDesk ID and relay services on the approved EC2 instance and configure both clients with that relay and its public key. For native clients, RustDesk documents TCP 21115–21117 and UDP 21116. Open WebSocket ports only when the planned web-client setup needs them. See [RustDesk self-hosting](https://rustdesk.com/docs/en/self-host/).
- On each target model, have the employee grant RustDesk screen capture and optional input access and confirm an attended incoming connection. Validate touch and typing and stop behavior. See [RustDesk Android setup](https://rustdesk.com/docs/en/client/android/).
- RustDesk's client handles incoming connection approval. Use click confirmation for attended support. No Laravel-generated credential is needed. See [RustDesk client connection modes](https://rustdesk.com/docs/en/client/).
