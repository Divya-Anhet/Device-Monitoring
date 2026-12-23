#ifndef MyAppVersion
  #define MyAppVersion "1.0.5"
#endif
#ifndef StageDir
  #define StageDir "..\..\dist\stage"
#endif
#ifndef OutputDir
  #define OutputDir "..\..\dist"
#endif
#ifndef OutputBaseFilename
  #define OutputBaseFilename "DeviceAgent-Setup-" + MyAppVersion
#endif
#ifndef DefaultServerUrl
  #define DefaultServerUrl "https://monitor.araza.co.in"
#endif

[Setup]
AppId={{8D6E4A2C-9F3B-4E1C-B7D5-3A82F190E4D1}}
AppName=Device Monitoring Agent
AppVersion={#MyAppVersion}
AppPublisher=Company IT
DefaultDirName={autopf}\DeviceAgent
DisableProgramGroupPage=yes
PrivilegesRequired=admin
ArchitecturesAllowed=x64compatible
ArchitecturesInstallIn64BitMode=x64compatible
OutputDir={#OutputDir}
OutputBaseFilename={#OutputBaseFilename}
Compression=lzma2/normal
SolidCompression=yes
WizardStyle=modern
CloseApplications=no
UninstallDisplayIcon={app}\node.exe

[Files]
Source: "{#StageDir}\*"; DestDir: "{app}"; Flags: ignoreversion recursesubdirs createallsubdirs; Excludes: "config.json,lock_state.json,executed_commands.json,offline_queue.json,rejected_activities.json,*.log,agent.lock,unlock.signal,emergency_unlock.txt"

[Code]
var
  TransparencyPage: TWizardPage;
  AcceptCheck: TNewCheckBox;
  EnrollNoteLabel: TNewStaticText;

procedure AppendAgentLog(AppDir, Level, Msg: string);
var
  LogFile: string;
  Line: AnsiString;
begin
  if not DirExists(AppDir) then
    ForceDirectories(AppDir);
  LogFile := AddBackslash(AppDir) + 'agent.log';
  Line := '[' + GetDateTimeString('yyyy-mm-dd"T"hh:nn:ss', '-', ':') + '] [' + Level + '] [Installer] ' + Msg + #13#10;
  SaveStringToFile(LogFile, Line, True);
end;

function RunAndCaptureLog(AppDir, StepLabel, FileName, Params: string): Integer;
var
  OutFile: string;
  CmdParams: string;
  RawOut: AnsiString;
  LogLevel: string;
begin
  OutFile := ExpandConstant('{tmp}\inst_cmd_out.txt');
  DeleteFile(OutFile);

  // Use cmd.exe /C to capture stdout + stderr reliably into a temp file for agent.log
  CmdParams := '/C "' + FileName + ' ' + Params + ' > "' + OutFile + '" 2>&1"';
  if not Exec(ExpandConstant('{cmd}'), CmdParams, AppDir, SW_HIDE, ewWaitUntilTerminated, Result) then
  begin
    Result := -1;
    AppendAgentLog(AppDir, 'ERROR', StepLabel + ' could not be launched (' + FileName + ').');
    Exit;
  end;

  RawOut := '';
  if FileExists(OutFile) then
  begin
    LoadStringFromFile(OutFile, RawOut);
    DeleteFile(OutFile);
  end;

  if Result = 0 then
    LogLevel := 'INFO'
  else
    LogLevel := 'WARN';

  if Trim(string(RawOut)) <> '' then
    AppendAgentLog(AppDir, LogLevel, StepLabel + ' exited with code ' + IntToStr(Result) + ': ' + Trim(string(RawOut)))
  else
    AppendAgentLog(AppDir, LogLevel, StepLabel + ' exited with code ' + IntToStr(Result) + '.');
end;

procedure StopRunningAgentProcesses(AppDir: string);
var
  ResultCode: Integer;
  PsCmd: string;
begin
  Exec('schtasks.exe', '/Change /TN "DeviceMonitoringAgentWatchdog" /Disable', '', SW_HIDE, ewWaitUntilTerminated, ResultCode);
  Exec('schtasks.exe', '/End /TN "DeviceMonitoringAgentWatchdog"', '', SW_HIDE, ewWaitUntilTerminated, ResultCode);
  Exec('schtasks.exe', '/Change /TN "DeviceMonitoringAgent" /Disable', '', SW_HIDE, ewWaitUntilTerminated, ResultCode);
  Exec('schtasks.exe', '/End /TN "DeviceMonitoringAgent"', '', SW_HIDE, ewWaitUntilTerminated, ResultCode);
  Exec('sc.exe', 'stop DeviceMonitoringAgent', '', SW_HIDE, ewWaitUntilTerminated, ResultCode);

  if DirExists(AppDir) then
  begin
    SaveStringToFile(AddBackslash(AppDir) + 'unlock.signal', 'installer-stop', False);

    PsCmd := '-NoProfile -ExecutionPolicy Bypass -Command "' +
      'Get-CimInstance Win32_Process | Where-Object { ' +
      '(($_.Name -match ''powershell|pwsh'') -and ($_.CommandLine -like ''*lock_overlay.ps1*'' -or $_.CommandLine -like ''*screen_consent.ps1*'' -or $_.CommandLine -like ''*screen_indicator.ps1*'' -or $_.CommandLine -like ''*screen_capture.ps1*'' -or $_.CommandLine -like ''*remote_consent.ps1*'' -or $_.CommandLine -like ''*remote_banner.ps1*'')) -or ' +
      '($_.Name -eq ''wscript.exe'' -and $_.CommandLine -like ''*run-agent.vbs*'') -or ' +
      '($_.Name -eq ''node.exe'' -and ($_.CommandLine -like ''*agent.js*'' -or $_.CommandLine -like ''*session_helper_agent.js*'' -or $_.CommandLine -like ''*DeviceAgent*'' -or $_.ExecutablePath -like ''*DeviceAgent*'')) ' +
      '} | ForEach-Object { Stop-Process -Id $_.ProcessId -Force -ErrorAction SilentlyContinue }; ' +
      'for ($i = 0; $i -lt 40; $i++) { ' +
      '  $remaining = @(Get-CimInstance Win32_Process | Where-Object { ' +
      '    (($_.Name -match ''powershell|pwsh'') -and $_.CommandLine -like ''*lock_overlay.ps1*'') -or ' +
      '    ($_.Name -eq ''wscript.exe'' -and $_.CommandLine -like ''*run-agent.vbs*'') -or ' +
      '    ($_.Name -eq ''node.exe'' -and ($_.CommandLine -like ''*agent.js*'' -or $_.CommandLine -like ''*DeviceAgent*'' -or $_.ExecutablePath -like ''*DeviceAgent*'')) ' +
      '  }); ' +
      '  if ($remaining.Count -eq 0) { break }; ' +
      '  Start-Sleep -Milliseconds 200 ' +
      '}"';
    Exec('powershell.exe', PsCmd, AppDir, SW_HIDE, ewWaitUntilTerminated, ResultCode);
    DeleteFile(AddBackslash(AppDir) + 'unlock.signal');
    DeleteFile(AddBackslash(AppDir) + 'agent.lock');
  end;
end;

procedure CreateScheduledTask(AppDir: string);
var
  VbsPath: string;
  ScriptPath: string;
  PsScript: string;
  PsExit: Integer;
  SchtasksExit: Integer;
begin
  VbsPath := AddBackslash(AppDir) + 'run-agent.vbs';
  ScriptPath := ExpandConstant('{tmp}\create_task.ps1');

  // Scope AtLogOn + Principal to current user so standard non-admin accounts can register when policy permits
  PsScript :=
    'param([string]$AppDir)' + #13#10 +
    '$ErrorActionPreference = ''Stop''' + #13#10 +
    '$taskName = ''DeviceMonitoringAgent''' + #13#10 +
    '$vbsPath = Join-Path $AppDir ''run-agent.vbs''' + #13#10 +
    '$userId = [System.Security.Principal.WindowsIdentity]::GetCurrent().Name' + #13#10 +
    '$action = New-ScheduledTaskAction -Execute ''wscript.exe'' -Argument (''"'' + $vbsPath + ''"'') -WorkingDirectory $AppDir' + #13#10 +
    '$trigger = New-ScheduledTaskTrigger -AtLogOn -User $userId' + #13#10 +
    '$principal = New-ScheduledTaskPrincipal -UserId $userId -LogonType Interactive -RunLevel Limited' + #13#10 +
    '$settings = New-ScheduledTaskSettingsSet -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries -ExecutionTimeLimit ([TimeSpan]::Zero) -RestartCount 3 -RestartInterval (New-TimeSpan -Minutes 1) -StartWhenAvailable' + #13#10 +
    'Register-ScheduledTask -TaskName $taskName -Action $action -Trigger $trigger -Principal $principal -Settings $settings -Force | Out-Null' + #13#10 +
    'Write-Output ("Registered scheduled task for user " + $userId)' + #13#10;

  SaveStringToFile(ScriptPath, PsScript, False);
  PsExit := RunAndCaptureLog(AppDir, 'Register-ScheduledTask DeviceMonitoringAgent', 'powershell.exe',
    '-NoProfile -ExecutionPolicy Bypass -File "' + ScriptPath + '" -AppDir "' + AppDir + '"');
  DeleteFile(ScriptPath);

  if PsExit <> 0 then
  begin
    // Explicit fallback attempt via schtasks.exe (captured into agent.log, never ignored silently)
    SchtasksExit := RunAndCaptureLog(AppDir, 'schtasks.exe /Create DeviceMonitoringAgent', 'schtasks.exe',
      '/Create /F /TN "DeviceMonitoringAgent" /SC ONLOGON /RL LIMITED /TR "wscript.exe \"' + VbsPath + '\""');
    if SchtasksExit <> 0 then
    begin
      AppendAgentLog(AppDir, 'WARN', 'Task Scheduler registration was blocked or failed for current user; HKCU\Software\Microsoft\Windows\CurrentVersion\Run will provide per-user autostart.');
    end;
  end;
  Exec('schtasks.exe', '/Change /TN "DeviceMonitoringAgent" /Enable', '', SW_HIDE, ewWaitUntilTerminated, SchtasksExit);
end;

function GetEffectiveServerUrl(): string;
begin
  Result := Trim(ExpandConstant('{param:SERVERURL|{#DefaultServerUrl}}'));
  if Result = '' then
    Result := '{#DefaultServerUrl}';
end;

procedure InitializeWizard;
var
  Memo: TNewMemo;
begin
  TransparencyPage := CreateCustomPage(
    wpWelcome,
    'Transparency & Privacy Notice',
    'Review what the Device Monitoring Agent collects before installation.'
  );

  Memo := TNewMemo.Create(TransparencyPage);
  Memo.Parent := TransparencyPage.Surface;
  Memo.Left := 0;
  Memo.Top := 0;
  Memo.Width := TransparencyPage.SurfaceWidth;
  Memo.Height := TransparencyPage.SurfaceHeight - ScaleY(36);
  Memo.ScrollBars := ssVertical;
  Memo.ReadOnly := True;
  Memo.Text :=
    'TRANSPARENCY NOTICE - CORPORATE IT DEVICE MONITORING' + #13#10 + #13#10 +
    'WHAT IS COLLECTED:' + #13#10 +
    ' - Device status, hardware metrics (RAM, Disk, Battery, Model, OS)' + #13#10 +
    ' - Active foreground application name and window title' + #13#10 +
    ' - App usage duration, user login/logout/lock/unlock events, and idle time' + #13#10 +
    ' - Installed applications inventory' + #13#10 +
    ' - Remote Lock, Unlock and Restart commands' + #13#10 +
    ' - Screen viewing ONLY when an administrator requests it AND you approve the on-screen prompt; a visible indicator is shown for the whole session and you can stop it at any time. Screen images are never recorded or saved.' + #13#10 + #13#10 +
    'WHAT IS NEVER COLLECTED (STRICT PRIVACY POLICY):' + #13#10 +
    ' - NO keystrokes or password logging' + #13#10 +
    ' - NO screenshots without your explicit approval, NO screen recording or saved screen images' + #13#10 +
    ' - NO webcam or microphone capture' + #13#10 +
    ' - NO clipboard contents or private message intercept';

  AcceptCheck := TNewCheckBox.Create(TransparencyPage);
  AcceptCheck.Parent := TransparencyPage.Surface;
  AcceptCheck.Left := 0;
  AcceptCheck.Top := Memo.Top + Memo.Height + ScaleY(10);
  AcceptCheck.Width := TransparencyPage.SurfaceWidth;
  AcceptCheck.Caption := 'I understand and acknowledge this monitoring notice';
  AcceptCheck.Checked := False;

  EnrollNoteLabel := TNewStaticText.Create(WizardForm);
  EnrollNoteLabel.Parent := WizardForm.FinishedPage;
  EnrollNoteLabel.Left := WizardForm.FinishedLabel.Left;
  EnrollNoteLabel.Top := WizardForm.FinishedLabel.Top + WizardForm.FinishedLabel.Height + ScaleY(18);
  EnrollNoteLabel.Width := WizardForm.FinishedLabel.Width;
  EnrollNoteLabel.WordWrap := True;
  EnrollNoteLabel.Caption := 'Enter only the ENROLL token provided by your IT administrator in http://127.0.0.1:7878/setup (Server URL is pre-configured: ' + GetEffectiveServerUrl() + ').';
  EnrollNoteLabel.Visible := False;
end;

function NextButtonClick(CurPageID: Integer): Boolean;
begin
  Result := True;
  if (CurPageID = TransparencyPage.ID) and (not WizardSilent()) then
  begin
    if not AcceptCheck.Checked then
    begin
      MsgBox('Please check "I understand" to acknowledge the monitoring notice before continuing.', mbInformation, MB_OK);
      Result := False;
    end;
  end;
end;

function PrepareToInstall(var NeedsRestart: Boolean): String;
begin
  Result := '';
  StopRunningAgentProcesses(ExpandConstant('{app}'));
end;

procedure CurStepChanged(CurStep: TSetupStep);
var
  AppDir: string;
  DataDir: string;
  BuildCfgFile: string;
  BuildCfgJson: AnsiString;
  ServiceExe: string;
  WatchdogPs: string;
begin
  if CurStep = ssPostInstall then
  begin
    AppDir := ExpandConstant('{app}');
    DataDir := ExpandConstant('{commonappdata}\DeviceAgent');
    if not DirExists(DataDir) then
      ForceDirectories(DataDir);

    BuildCfgFile := AddBackslash(AppDir) + 'build_config.json';
    BuildCfgJson := '{"server_url":"' + GetEffectiveServerUrl() + '"}' + #13#10;
    SaveStringToFile(BuildCfgFile, BuildCfgJson, False);
    AppendAgentLog(DataDir, 'INFO', 'Device Monitoring Agent v{#MyAppVersion} files installed to ' + AppDir + ' (server URL: ' + GetEffectiveServerUrl() + ').');

    // Migrate any legacy per-user installs across all user profiles (fresh token required for credential rotation)
    if FileExists(AddBackslash(AppDir) + 'migrate-legacy-agent.ps1') then
    begin
      RunAndCaptureLog(DataDir, 'migrate-legacy-agent.ps1', 'powershell.exe',
        '-NoProfile -ExecutionPolicy Bypass -File "' + AddBackslash(AppDir) + 'migrate-legacy-agent.ps1" -DataDir "' + DataDir + '" -DefaultServerUrl "{#DefaultServerUrl}"');
    end;

    // Lock down Program Files (Users RX) and ProgramData (SYSTEM & Administrators only)
    RunAndCaptureLog(DataDir, 'icacls Program Files', 'icacls.exe', '"' + AppDir + '" /inheritance:r');
    RunAndCaptureLog(DataDir, 'icacls Program Files grant', 'icacls.exe', '"' + AppDir + '" /grant "SYSTEM:(OI)(CI)F" "Administrators:(OI)(CI)F" "Users:(OI)(CI)RX"');
    RunAndCaptureLog(DataDir, 'icacls ProgramData', 'icacls.exe', '"' + DataDir + '" /inheritance:r');
    RunAndCaptureLog(DataDir, 'icacls ProgramData grant', 'icacls.exe', '"' + DataDir + '" /grant "SYSTEM:(OI)(CI)F" "Administrators:(OI)(CI)F"');

    // Install and start LocalSystem Windows Service with query-only user ACL (no deny ACEs)
    ServiceExe := AddBackslash(AppDir) + 'DeviceAgentService.exe';
    RunAndCaptureLog(DataDir, 'sc create/config', 'powershell.exe',
      '-NoProfile -ExecutionPolicy Bypass -Command "' +
      '$svc = ''DeviceMonitoringAgent''; $bin = ''\"' + ServiceExe + '\"''; ' +
      'if (-not (Get-Service -Name $svc -ErrorAction SilentlyContinue)) { ' +
      '  sc.exe create $svc binPath= $bin start= auto obj= LocalSystem DisplayName= \"Company Device Monitoring Agent\" | Out-Null ' +
      '} else { ' +
      '  sc.exe config $svc binPath= $bin start= auto obj= LocalSystem DisplayName= \"Company Device Monitoring Agent\" | Out-Null ' +
      '}; ' +
      'sc.exe failure $svc reset= 86400 actions= restart/5000/restart/10000/restart/30000 | Out-Null; ' +
      'sc.exe sdset $svc \"D:(A;;CCLCSWRPWPDTLOCRRC;;;SY)(A;;CCDCLCSWRPWPDTLOCRSDRCWDWO;;;BA)(A;;CCLCSWLOCRRC;;;IU)(A;;CCLCSWLOCRRC;;;SU)(A;;CCLCSWLOCRRC;;;BU)\" | Out-Null; ' +
      'sc.exe start $svc | Out-Null"');

    // Register SYSTEM watchdog Scheduled Task
    WatchdogPs :=
      '$svc = ''DeviceMonitoringAgent''; $bin = ''\"' + ServiceExe + '\"''; ' +
      '$cmd = "if (-not (Get-Service -Name ''$svc'' -ErrorAction SilentlyContinue)) { sc.exe create $svc binPath= ''$bin'' start= auto obj= LocalSystem }; Start-Service -Name ''$svc'' -ErrorAction SilentlyContinue"; ' +
      '$action = New-ScheduledTaskAction -Execute ''powershell.exe'' -Argument (''-NoProfile -ExecutionPolicy Bypass -Command "'' + $cmd + ''"''); ' +
      '$trigger = New-ScheduledTaskTrigger -Once -At (Get-Date) -RepetitionInterval (New-TimeSpan -Minutes 5); ' +
      '$principal = New-ScheduledTaskPrincipal -UserId ''SYSTEM'' -LogonType ServiceAccount -RunLevel Highest; ' +
      'Register-ScheduledTask -TaskName ''DeviceMonitoringAgentWatchdog'' -Action $action -Trigger $trigger -Principal $principal -Force | Out-Null';
    RunAndCaptureLog(DataDir, 'Register Watchdog', 'powershell.exe', '-NoProfile -ExecutionPolicy Bypass -Command "' + WatchdogPs + '"');

    if not FileExists(AddBackslash(DataDir) + 'config.json') then
    begin
      EnrollNoteLabel.Visible := True;
      AppendAgentLog(DataDir, 'INFO', 'No config.json found in ProgramData; service will open http://127.0.0.1:7878/setup for initial enrollment.');
    end
    else
    begin
      RunAndCaptureLog(
        DataDir,
        'UpdateConfigServerUrl',
        'powershell.exe',
        '-NoProfile -ExecutionPolicy Bypass -Command "' +
        '$p = ''' + AddBackslash(DataDir) + 'config.json''; ' +
        '$cfg = Get-Content -LiteralPath $p -Raw | ConvertFrom-Json; ' +
        '$cfg | Add-Member -NotePropertyName ''server_url'' -NotePropertyValue ''' + GetEffectiveServerUrl() + ''' -Force; ' +
        '[System.IO.File]::WriteAllText($p, ($cfg | ConvertTo-Json -Depth 10) + [Environment]::NewLine, [System.Text.UTF8Encoding]::new($false))' +
        '"'
      );
      AppendAgentLog(DataDir, 'INFO', 'Existing config.json preserved in ProgramData and server_url updated to {#DefaultServerUrl}.');
    end;
  end;
end;

procedure NotifyServerUninstall(AppDir: string);
var
  PsCmd: string;
begin
  if not FileExists(AddBackslash(AppDir) + 'config.json') then
    Exit;

  PsCmd := '-NoProfile -ExecutionPolicy Bypass -Command "' +
    'try { ' +
    '  $cfg = Get-Content ''' + AddBackslash(AppDir) + 'config.json'' -Raw | ConvertFrom-Json; ' +
    '  if ($cfg.server_url -and $cfg.api_token) { ' +
    '    $url = ($cfg.server_url.TrimEnd(''/'')) + ''/api/v1/devices/uninstall''; ' +
    '    Invoke-RestMethod -Uri $url -Method Post -Headers @{ Authorization = ''Bearer '' + $cfg.api_token; Accept = ''application/json'' } -TimeoutSec 4 | Out-Null ' +
    '  } ' +
    '} catch {}"';
  RunAndCaptureLog(AppDir, 'NotifyServerUninstall', 'powershell.exe', PsCmd);
end;

procedure CurUninstallStepChanged(CurUninstallStep: TUninstallStep);
var
  AppDir: string;
  DataDir: string;
  ShouldDeleteState: Boolean;
begin
  AppDir := ExpandConstant('{app}');
  DataDir := ExpandConstant('{commonappdata}\DeviceAgent');

  if CurUninstallStep = usUninstall then
  begin
    AppendAgentLog(DataDir, 'INFO', 'Device Monitoring Agent uninstall initiated.');
    RunAndCaptureLog(DataDir, 'schtasks.exe /Delete DeviceMonitoringAgentWatchdog', 'schtasks.exe', '/Delete /F /TN "DeviceMonitoringAgentWatchdog"');
    RunAndCaptureLog(DataDir, 'schtasks.exe /Delete DeviceMonitoringAgent', 'schtasks.exe', '/Delete /F /TN "DeviceMonitoringAgent"');
    NotifyServerUninstall(DataDir);
    StopRunningAgentProcesses(AppDir);
    RunAndCaptureLog(DataDir, 'sc.exe delete DeviceMonitoringAgent', 'sc.exe', 'delete DeviceMonitoringAgent');
  end
  else if CurUninstallStep = usPostUninstall then
  begin
    if UninstallSilent() then
      ShouldDeleteState := True
    else
      ShouldDeleteState := (MsgBox('Do you also want to delete saved configuration and local agent state data in ProgramData (config.json, DPAPI secrets, logs)?', mbConfirmation, MB_YESNO or MB_DEFBUTTON1) = IDYES);

    if ShouldDeleteState then
    begin
      DeleteFile(AddBackslash(DataDir) + 'config.json');
      DeleteFile(AddBackslash(DataDir) + 'secrets.dpapi');
      DeleteFile(AddBackslash(DataDir) + 'device_secret.dpapi');
      DeleteFile(AddBackslash(DataDir) + 'lock_state.json');
      DeleteFile(AddBackslash(DataDir) + 'executed_commands.json');
      DeleteFile(AddBackslash(DataDir) + 'offline_queue.json');
      DeleteFile(AddBackslash(DataDir) + 'offline_unlock_queue.json');
      DeleteFile(AddBackslash(DataDir) + 'rejected_activities.json');
      DeleteFile(AddBackslash(DataDir) + 'agent.log');
      DeleteFile(AddBackslash(DataDir) + 'agent.log.1');
      DeleteFile(AddBackslash(DataDir) + 'service.log');
      DeleteFile(AddBackslash(DataDir) + 'agent.lock');
      RemoveDir(DataDir);
      RemoveDir(AppDir);
    end;
  end;
end;
