# Chrome activity reporting

Apply the Laravel migrations, then open **Admin → Devices → your enrolled device → Chrome Activity** and generate a browser key. A new key replaces the previous key for that device. The key can only submit browser events, and device reassignment, reset, and revocation invalidate it.

In the employee's Chrome work profile, open `chrome://extensions`, turn on **Developer mode**, choose **Load unpacked**, and select this directory. Open **Chrome activity reporting** from the Extensions menu, click **Open setup**, enter the server URL, device ID, and browser key, then select **Enable reporting** and accept Chrome's permissions prompt. Wait for the setup tab to confirm the key and show **Enabled for** followed by the device ID. Pin the extension to keep the reporting badge visible. Use the loopback URL for Chrome running on the server computer, or an HTTPS URL for remote devices.

After enabling reporting, visit a website and complete a download. Allow up to a minute for the first batch to reach **Chrome Activity**. The Browser History and Download History tabs show the two event types. The employee can use **Stop reporting** in the extension popup. The admin can disable uploads immediately with **Revoke browser key**.

Reporting starts at opt-in. Visits include the website and path, with credentials, query strings, and fragments stripped. Completed downloads include the base file name and its final extension. Reporting excludes incognito and retains a local queue of up to 1,000 events during temporary connection failures. Events already uploaded remain visible after reporting stops.

## Android work-browser pilot

The Device Agent app does not collect Chrome history or scan shared Downloads. On Android, pilot this extension in a separate, authorized work browser. Vivaldi 8.2 or newer supports loading unpacked extensions. Consult [Vivaldi's Android instructions](https://help.vivaldi.com/android/android-tools/extensions-on-android/) and verify both event APIs on the exact browser build before rollout.

Enroll the Android device, open **Chrome Activity** for that device, and generate a browser key. In the work browser on the phone, load this extension, open setup, and enter the dashboard's HTTPS origin, device ID and key. Enable reporting. If the browser cannot supply both visit and completed-download APIs, setup shows a compatibility error. Test a fresh page visit and complete a small download after opting in, then check both history tabs. Capture proof after navigating away from the one-time key display.

Zone and location can be assigned in **Device Details**. For screen viewing, open an online Windows device and request screen access. The employee approves the session on the endpoint and can stop it there at any time.
