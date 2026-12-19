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

## RustDesk launch prerequisites

- Establish the production HTTPS hostname and obtain the AWS change approval for the relay. Self-host RustDesk ID and relay services on the approved EC2 instance and configure both clients with that relay and its public key. For native clients, RustDesk documents TCP 21115–21117 and UDP 21116. Open WebSocket ports only when the planned web-client setup needs them. See [RustDesk self-hosting](https://rustdesk.com/docs/en/self-host/).
- On each target model, have the employee grant RustDesk screen capture and optional input access and confirm an attended incoming connection. Validate touch and typing and stop behavior. See [RustDesk Android setup](https://rustdesk.com/docs/en/client/android/).
- Choose a supported provider integration with verifiable connection and disconnect events before persisting `remote_sessions`. Use provider connection IDs, device, admin, request/approval/start/end times, and status. Keep connection passwords out of the Laravel table and logs. RustDesk's Android client supports its own one-time password or interactive acceptance. A Laravel-generated password would have no authority in that client. See [RustDesk client connection modes](https://rustdesk.com/docs/en/client/).
- Enable the remote control capability only after the configured provider can verify the client, enforce attended approval, and confirm session lifecycle events. The dashboard invitation, provider launch, and audit should use those verified events.
