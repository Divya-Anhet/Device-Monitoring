# Employee device setup

Use this guide on a work device approved by IT. Follow only the section for your device. If you have both a computer and a tablet, ask IT for two separate enrollment tokens.

## Before you start

You need an internet connection, the installation file from IT, the company monitoring notice and a private one-time token like `ENROLL-XXXX-XXXX-XXXX`. Keep the token out of screenshots, email threads and group chats.

**Check the server before entering the token.** It should show `https://deicemonitoring.duckdns.org`. If you see a different address, an unknown publisher warning or a blocked installation, stop and contact IT. Do not disable device protections.

The agent reports device status, installed apps and app usage. On Windows, activity reports can include window titles. IT can remotely lock the device. Review the notice before you enroll. If you have questions about monitoring or a personal device, speak to IT first.

## Windows laptop or desktop

**Requirements** — Windows 10 or 11 on an x64-compatible system, a browser and your usual work account. Check **Settings → System → About → System type**. Contact IT for an ARM or 32-bit PC. The installer includes Node.js and normally runs without administrator rights.

1. Sign in to Windows as the employee who will use the computer. The agent installs for that user.
2. Open the approved `DeviceAgent-Setup-<version>.exe`. Review the transparency notice, acknowledge it if you agree and finish installation.
3. Your browser should open the enrollment page. If it does not, open [the local setup page](http://127.0.0.1:7878/setup) on this same computer. This address opens the agent on your PC.
4. Check **Monitoring Server URL (Pre-configured)** against the company address above. The field is read-only.
5. Enter your **Enrollment Token**, review the monitoring statement, check the acknowledgment and select **Enroll Device**.
6. Wait for **Device Enrolled Successfully**. Close the browser. The agent starts automatically when you sign in.

**Already enrolled?** Use only the update IT provides. If the agent unexpectedly asks you to enroll again, contact IT before using another token.

## Android phone or tablet

**Requirements** — Android 8.0 or newer, internet access and permission from IT to install the company app and enable device management. Check **Settings → About phone/tablet → Android version**. These steps cover manual enrollment on an existing device. No factory reset is needed.

1. Open the signed APK provided through your company's approved installation channel. Tap **Install**, then open **Device Agent**. If Android blocks the installation, contact IT.
2. Check **Server** against the company address above. Enter your Android token, read the notice, check **I have read the notice below** and tap **Enroll device**.
3. Confirm the app shows **Enrolled** with a device ID and the correct server.
4. Open **Device Permissions Checklist**. For each permission authorized by your company, tap **Enable**, review the Android prompt, select **Device Agent** if asked, then return to the app.

| Setting | What it allows |
|---|---|
| Device Admin (force-lock) | Lets IT lock the device remotely |
| Display over other apps | Shows the company lock screen over other apps |
| Usage Access | Reports app activity |
| Battery unrestricted | Keeps the agent connected in the background |
| Notifications | Shows agent status and support requests |

On Honor tablets, open **Settings → Battery → App launch → Device Agent → Manage manually**. Enable **Auto-launch**, **Secondary launch** and **Run in background**. Menu names may vary.

**Remote support is separate.** RustDesk and its Accessibility Service can allow remote control. Set them up only with IT guidance under your company's remote support policy. Review any separate support notice. Approve screen sharing only for a support session you recognize.

## Confirm setup

Ask IT to confirm that your device appears **Online** under your name. If the token is rejected, ask IT to check the device assignment and issue a fresh token if needed. If the device stays offline, check internet access and reopen the Android app or sign back into Windows. Send IT the device model, OS version and error message with any token hidden.
