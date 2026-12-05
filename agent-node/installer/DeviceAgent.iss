#ifndef MyAppVersion
  #define MyAppVersion "1.0.0"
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

[Setup]
AppId={{8D6E4A2C-9F3B-4E1C-B7D5-3A82F190E4D1}}
AppName=Device Monitoring Agent
AppVersion={#MyAppVersion}
AppPublisher=Company IT
DefaultDirName={localappdata}\DeviceAgent
DisableProgramGroupPage=yes
PrivilegesRequired=lowest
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

procedure StopRunningAgentProcesses(AppDir: string);
var
  ResultCode: Integer;
  PsCmd: string;
begin
  Exec('schtasks.exe', '/End /TN "DeviceMonitoringAgent"', '', SW_HIDE, ewWaitUntilTerminated, ResultCode);

  if DirExists(AppDir) then
  begin
    PsCmd := '-NoProfile -ExecutionPolicy Bypass -Command "' +
      'Get-CimInstance Win32_Process | Where-Object { ' +
      '($_.Name -match ''powershell|pwsh'') -and ($_.CommandLine -like ''*lock_overlay.ps1*'' -or $_.CommandLine -like ''*screen_consent.ps1*'' -or $_.CommandLine -like ''*screen_indicator.ps1*'' -or $_.CommandLine -like ''*screen_capture.ps1*'') ' +
      '} | ForEach-Object { Stop-Process -Id $_.ProcessId -Force -ErrorAction SilentlyContinue }; ' +
      'Get-CimInstance Win32_Process | Where-Object { ' +
      '$_.Name -eq ''node.exe'' -and ($_.CommandLine -like ''*agent.js*'' -or $_.CommandLine -like ''*DeviceAgent*'') ' +
      '} | ForEach-Object { Stop-Process -Id $_.ProcessId -Force -ErrorAction SilentlyContinue }"';
    Exec('powershell.exe', PsCmd, AppDir, SW_HIDE, ewWaitUntilTerminated, ResultCode);
    DeleteFile(AddBackslash(AppDir) + 'unlock.signal');
    DeleteFile(AddBackslash(AppDir) + 'agent.lock');
  end;
end;

procedure LogUninstallToAgentLog(AppDir: string);
var
  LogFile: string;
  Line: AnsiString;
begin
  LogFile := AddBackslash(AppDir) + 'agent.log';
  Line := '[' + GetDateTimeString('yyyy/mm/dd"T"hh:nn:ss', '-', ':') + '] [INFO] Device Monitoring Agent uninstall initiated.' + #13#10;
  SaveStringToFile(LogFile, Line, True);
end;

procedure CreateAndStartScheduledTask(AppDir: string);
var
  ResultCode: Integer;
  VbsPath: string;
  PsTaskCmd: string;
begin
  VbsPath := AddBackslash(AppDir) + 'run-agent.vbs';

  Exec('schtasks.exe', '/Create /F /TN "DeviceMonitoringAgent" /SC ONLOGON /RL LIMITED /TR "wscript.exe \"' + VbsPath + '\""', '', SW_HIDE, ewWaitUntilTerminated, ResultCode);

  PsTaskCmd := '-NoProfile -ExecutionPolicy Bypass -Command "' +
    'try { ' +
    '$settings = New-ScheduledTaskSettingsSet -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries -ExecutionTimeLimit ([TimeSpan]::Zero) -RestartCount 3 -RestartInterval (New-TimeSpan -Minutes 1) -StartWhenAvailable; ' +
    'Set-ScheduledTask -TaskName ''DeviceMonitoringAgent'' -Settings $settings | Out-Null ' +
    '} catch {}"';
  Exec('powershell.exe', PsTaskCmd, AppDir, SW_HIDE, ewWaitUntilTerminated, ResultCode);

  Exec('schtasks.exe', '/Run /TN "DeviceMonitoringAgent"', '', SW_HIDE, ewWaitUntilTerminated, ResultCode);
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
  EnrollNoteLabel.Caption := 'Enrollment token is provided by your IT administrator. If this is a fresh install, setup will open http://127.0.0.1:7878/setup in your browser.';
  EnrollNoteLabel.Visible := False;
end;

function NextButtonClick(CurPageID: Integer): Boolean;
begin
  Result := True;
  if CurPageID = TransparencyPage.ID then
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
  ConfigExists: Boolean;
  ErrCode: Integer;
begin
  if CurStep = ssPostInstall then
  begin
    AppDir := ExpandConstant('{app}');
    CreateAndStartScheduledTask(AppDir);

    ConfigExists := FileExists(AddBackslash(AppDir) + 'config.json');
    if not ConfigExists then
    begin
      EnrollNoteLabel.Visible := True;
      if not WizardSilent() then
      begin
        Sleep(1500);
        ShellExec('open', 'http://127.0.0.1:7878/setup', '', '', SW_SHOWNORMAL, ewNoWait, ErrCode);
      end;
    end;
  end;
end;

procedure CurUninstallStepChanged(CurUninstallStep: TUninstallStep);
var
  AppDir: string;
  ResultCode: Integer;
  ShouldDeleteState: Boolean;
begin
  AppDir := ExpandConstant('{app}');

  if CurUninstallStep = usUninstall then
  begin
    LogUninstallToAgentLog(AppDir);
    StopRunningAgentProcesses(AppDir);
    Exec('schtasks.exe', '/Delete /F /TN "DeviceMonitoringAgent"', '', SW_HIDE, ewWaitUntilTerminated, ResultCode);
  end
  else if CurUninstallStep = usPostUninstall then
  begin
    if UninstallSilent() then
      ShouldDeleteState := True
    else
      ShouldDeleteState := (MsgBox('Do you also want to delete saved configuration and local agent state data (config.json, logs, queued data)?', mbConfirmation, MB_YESNO or MB_DEFBUTTON1) = IDYES);

    if ShouldDeleteState then
    begin
      DeleteFile(AddBackslash(AppDir) + 'config.json');
      DeleteFile(AddBackslash(AppDir) + 'lock_state.json');
      DeleteFile(AddBackslash(AppDir) + 'executed_commands.json');
      DeleteFile(AddBackslash(AppDir) + 'offline_queue.json');
      DeleteFile(AddBackslash(AppDir) + 'rejected_activities.json');
      DeleteFile(AddBackslash(AppDir) + 'agent.log');
      DeleteFile(AddBackslash(AppDir) + 'agent.log.1');
      DeleteFile(AddBackslash(AppDir) + 'agent.lock');
      DeleteFile(AddBackslash(AppDir) + 'unlock.signal');
      DeleteFile(AddBackslash(AppDir) + 'emergency_unlock.txt');
      RemoveDir(AppDir);
    end;
  end;
end;
