# Clean Windows VM and manual acceptance

## Create a disposable guest

1. Have IT approve and download the Windows 11 Enterprise x64 Evaluation ISO from the Microsoft Evaluation Center. Verify its SHA-256 against Microsoft's value for the exact release and language. If Windows 10 remains in the supported matrix, use approved Windows 10 Enterprise LTSC 2021 x64 evaluation media in a second guest, select Windows 10 (64-bit) in the VM wizard, and verify the exact ISO against its Microsoft SHA-256. [Windows 10 Evaluation Center](https://www.microsoft.com/en-us/evalcenter/evaluate-windows-10-enterprise) · [Microsoft Windows 10 evaluation ISO hashes](https://download.microsoft.com/download/c/1/1/c11d2ca5-967c-45c0-bc7d-2d9ca3f1fe07/Windows10Enterprise22H2HashValues.pdf) Follow the evaluation activation and sign-in requirements inside the guest. [Microsoft Windows 11 Enterprise evaluation](https://www.microsoft.com/en-us/evalcenter/download-windows-11-enterprise)
2. In VirtualBox 7, create a new Windows 11 (64-bit) VM with 4 virtual CPUs, 6 GB RAM, and an 80 GB dynamically allocated disk. Enable EFI, Secure Boot, I/O APIC and TPM 2.0. Mount the ISO and install inside the guest. Use distinct IT administrator and standard employee accounts. Leave the webOS VM and enrolled laptop outside the test. [Oracle VirtualBox VM configuration](https://docs.oracle.com/en/virtualization/virtualbox/7.0/user/BasicConcepts.html)
3. After intentional setup and activation, connect the guest to a dedicated VirtualBox Internal Network shared only with a QA backend VM, or run all fixtures on guest loopback. Block access to the live management origin. Transfer the packages via ISO or a read-only shared folder. Install approved Chrome and Edge, and snapshot the clean Windows guest.
4. Prepare an isolated Laravel instance with a disposable database, QA-only employee data and tickets, the companion GAP-21 migrations, and the scheduler running. Confirm trusted TLS for the lab URL, using an IT-approved QA certificate. HTTP loopback is available for a fixture hosted entirely in the guest. A QA instance must never share the live database or enrollment tickets.

## Build a QA variant

From the repository root, substitute the approved compiler path and isolated QA origin. The recipe emits a fresh Setup EXE, a separate upgrade ZIP and checksums under dist.

~~~powershell
.\agent-node\installer\build-fresh-release.ps1 -IsccPath 'C:\QA\Inno\ISCC.exe' -BuildId '20261231-enrollment1-qa01' -ServerUrl 'https://device-agent.qa.example.test'
Get-FileHash -Algorithm SHA256 -LiteralPath '.\dist\DeviceAgent-Setup-20261231-enrollment1-qa01-fresh-windows-x64.exe'
Get-AuthenticodeSignature -LiteralPath '.\dist\DeviceAgent-Setup-20261231-enrollment1-qa01-fresh-windows-x64.exe'
~~~

The live-origin Setup EXE may be checked in a separate disposable guest with production access blocked to verify the baked server displayed by its setup page. Use the QA-origin variant for every enrollment.

## Manual test sequence

1. Sign in as the guest employee test user, run the QA Setup EXE and have IT authorize UAC. Read and acknowledge the notice. Finish setup and open **DeviceAgent Enrollment** from the wizard or Start menu. The manual URL is http://127.0.0.1:7878/setup.
2. Before submitting a ticket, verify service and watchdog from IT's elevated guest PowerShell.

~~~powershell
Get-CimInstance Win32_Service -Filter "Name='DeviceMonitoringAgent'" | Select-Object Name,State,StartMode,StartName,PathName
Get-ScheduledTask -TaskName 'DeviceMonitoringAgentWatchdog' | Select-Object TaskName,State,Principal,Triggers,Actions
Get-Acl -LiteralPath 'C:\ProgramData\DeviceAgent' | Format-List Owner,AreAccessRulesProtected,AccessToString
Get-FileHash -Algorithm SHA256 -LiteralPath 'C:\Program Files\DeviceAgent\DeviceAgentService.exe'
(Get-Content -LiteralPath 'C:\Program Files\DeviceAgent\upgrade-build.json' -Raw | ConvertFrom-Json).build_id
~~~

Expected results are Running, Automatic, LocalSystem, the quoted Program Files service executable, and a SYSTEM watchdog with a five-minute repetition interval. The watchdog starts the matching stopped service and preserves its registration. A standard employee account should read the application files and receive Access Denied when listing the protected state directory.

3. Create a one-time QA enrollment ticket, confirm the QA URL on the page, acknowledge the notice and submit the ticket. Record the assigned Device UID and a fresh authenticated heartbeat. Enroll a second clean guest with different virtual hardware identifiers using another ticket and confirm a distinct UID. A repeated ticket, concurrent enrollment and a second registration for the same hardware must fail.
4. Verify the protected credentials and enrollment using the following safe local check. Avoid printing config.json or the DPAPI blob. Reboot, confirm automatic startup and the same UID reporting without another token.

~~~powershell
$data = 'C:\ProgramData\DeviceAgent'
$cfg = Get-Content -LiteralPath (Join-Path $data 'config.json') -Raw | ConvertFrom-Json
[pscustomobject]@{
    DeviceUid = $cfg.device_uid
    Enrolled = $cfg.enrolled
    HasPlaintextApiToken = ($cfg.PSObject.Properties.Name -contains 'api_token')
    HasDpapiStore = Test-Path -LiteralPath (Join-Path $data 'secrets.dpapi') -PathType Leaf
}
~~~

5. Run the same Setup EXE again. It must reject the existing service before copying files. Verify identity and config are preserved. On the disposable guest, stop the service and let the scheduled watchdog start it. Confirm the same UID reports afterward.
6. On the isolated QA backend, exercise Notepad, Calculator, and Chrome and verify the application name, title, and start timestamp. Request Screen View, verify the employee popup, click Allow and watch synthetic text change in a separate authorized admin browser. Verify first/latest frame times, heartbeat and activity, then stop and confirm the banner disappears and frame retrieval fails. Separately deny a new request and verify zero frames. Repeat with a helper interruption, dropped network, and session expiry.
7. Temporarily assign device-specific Chrome and Edge site restrictions in QA. Check acknowledgement and real enforcement. Restore the temporary QA assignments.
8. Use a separate guest snapshot with a previously released service already enrolled to the lab. Build the upgrade ZIP using the identical QA origin, follow the separate upgrade runbook, and verify that the original UID, LocalSystem DPAPI credentials, server configuration, queues, history and service registration persist. Run the file-only rollback and verify the same state. Keep the lab database and guest snapshots coordinated when repeating tests.

Record the guest edition/build, checksums, Device UID, timestamps, session IDs, frame progression, final consent and stop state, and post-reboot heartbeat. Use synthetic screen content. Actual SCM installation, reboot, native Windows capture, real foreground transitions and browser enforcement remain manual acceptance items.

## Fresh install rollback and local uninstall

Take a guest snapshot before installation. On a failed install, preserve the Inno log and consult IT if service or task rollback was incomplete. The installer tries to remove registrations it created while retaining the protected data folder. A retained directory intentionally blocks a fresh retry. Restore the clean guest snapshot to repeat a fresh test.

For uninstall, collect logs and protect the state snapshot, then use **Settings > Apps > Installed apps > Device Monitoring Agent > Uninstall** as IT. This stops and removes the local service and watchdog and removes installed files and shortcuts. ProgramData state and the backend device record are retained. Retire the separate QA backend record through the approved admin workflow. Use the file-only rollback runbook for an enrolled-machine upgrade.
