# IT checklist for employee device enrollment

**Release hold** — The requested endpoint is `https://deicemonitoring.duckdns.org`. The Windows 1.0.5 installer embeds `https://monitor.araza.co.in` for new installs and upgrades and has no Authenticode signature. The Android release artifact is named `app-release-unsigned.apk` and its DEX contains the Araza URL. The Android Gradle release default also points there. Keep these artifacts and debug APKs out of employee distribution. Confirm the intended host with the service owner before issuing tokens.

## Check compatibility

| Platform | Baseline | Deployment checks |
|---|---|---|
| Windows | Windows 10/11, x64-compatible, standard interactive work account | Browser, local loopback port 7878, Windows Script Host and PowerShell permitted by IT policy. Node.js is bundled. |
| Android | Android 8.0+ (API 26), phone or tablet | Company-approved APK installation, Device Admin, overlays, Usage Access, notifications and background execution. Check manufacturer restrictions. |

Use OS versions receiving security updates under company policy. The project specifies no minimum RAM, CPU speed or free-space threshold. The Windows staging files total about 99 MiB and the current Android release APK is about 3.1 MiB compressed. Allow additional space for installation, updates, logs and offline queues. Pilot on representative hardware before promising performance. Both platforms need DNS and outbound HTTPS to the approved server. The Windows enrollment page uses loopback only.

## Prepare and enroll

1. Verify the final signed EXE and signed release APK, publisher identities, checksums, embedded endpoints and displayed server against the approved deployment. Confirm the HTTPS certificate is trusted on both devices.
2. Pilot a fresh installation on each platform. Test a Windows upgrade separately and confirm the correct server, unchanged device identity and successful check-in. Never send existing API tokens to employees.
3. In the admin dashboard open **Employees → employee record → Provision New Device**. Verify the employee, enter the device details, choose **Windows** or **Android** and submit. Provision each device separately.
4. Send the matching installer, [employee guide](employee-device-setup.md), monitoring notice and support contact through approved channels. Deliver the one-time token privately. Keep any token out of shared tickets.
5. Check that the dashboard shows the correct employee, platform, recent check-in and online status. Verify Windows reconnects after sign-in and Android continues reporting with the screen off and after reboot. Check the Android permissions checklist.
6. For a failed enrollment, verify the endpoint, token status and employee assignment before issuing a replacement. Windows logs are at `%LOCALAPPDATA%\DeviceAgent\agent.log`. Review and redact sensitive data before sharing.

Manual Android enrollment uses Device Admin. It does not provide full Device Owner kiosk enforcement or silent reboot. Escalate those requirements to the managed-device team before deployment. Remote-control tooling requires a separate policy and approval process.
