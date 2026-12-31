#ifndef StageDir
  #error StageDir is required
#endif
#ifndef OutputDir
  #error OutputDir is required
#endif
#ifndef BuildId
  #error BuildId is required
#endif

[Setup]
AppId={{8D6E4A2C-9F3B-4E1C-B7D5-3A82F190E4D1}
AppName=Device Monitoring Agent
AppVersion=1.0.5
AppVerName=Device Monitoring Agent 1.0.5 ({#BuildId})
AppPublisher=Company IT
DefaultDirName={autopf}\DeviceAgent
DisableDirPage=yes
DisableProgramGroupPage=yes
UsePreviousAppDir=no
PrivilegesRequired=admin
ArchitecturesAllowed=x64os
ArchitecturesInstallIn64BitMode=x64os
MinVersion=10.0.17763
SetupMutex=Global\CompanyITDeviceAgentFreshSetup
OutputDir={#OutputDir}
OutputBaseFilename=DeviceAgent-Setup-{#BuildId}-windows-x64
VersionInfoProductTextVersion={#BuildId}
Compression=lzma2/normal
SolidCompression=yes
WizardStyle=modern
CloseApplications=no
UninstallDisplayIcon={app}\DeviceAgentService.exe

[Files]
Source: "{#StageDir}\fresh-service.ps1"; Flags: dontcopy
Source: "{#StageDir}\MONITORING_POLICY.txt"; Flags: dontcopy
Source: "{#StageDir}\*"; DestDir: "{app}"; Flags: ignoreversion recursesubdirs createallsubdirs

[Icons]
Name: "{commonprograms}\DeviceAgent Enrollment"; Filename: "http://127.0.0.1:7878/setup"

[Run]
Filename: "http://127.0.0.1:7878/setup"; Description: "Open DeviceAgent enrollment in your browser"; Flags: shellexec postinstall runasoriginaluser skipifsilent nowait

[Code]
var
  NoticePage: TWizardPage;
  NoticeAcknowledged: TNewCheckBox;

function InitializeSetup(): Boolean;
begin
  Result := not WizardSilent();
  if not Result then
    Log('Fresh setup requires interactive acknowledgment of the employee monitoring notice.');
end;

procedure InitializeWizard;
var
  Notice: TNewMemo;
  Policy: AnsiString;
begin
  ExtractTemporaryFile('MONITORING_POLICY.txt');
  if not LoadStringFromFile(ExpandConstant('{tmp}\MONITORING_POLICY.txt'), Policy) then
    RaiseException('The employee monitoring notice could not be opened.');

  NoticePage := CreateCustomPage(wpWelcome, 'Transparency and Privacy Notice',
    'Read the monitoring policy before installing the Agent.');
  Notice := TNewMemo.Create(NoticePage);
  Notice.Parent := NoticePage.Surface;
  Notice.Width := NoticePage.SurfaceWidth;
  Notice.Height := NoticePage.SurfaceHeight - ScaleY(36);
  Notice.ReadOnly := True;
  Notice.ScrollBars := ssVertical;
  Notice.Text := string(Policy);

  NoticeAcknowledged := TNewCheckBox.Create(NoticePage);
  NoticeAcknowledged.Parent := NoticePage.Surface;
  NoticeAcknowledged.Width := NoticePage.SurfaceWidth;
  NoticeAcknowledged.Top := Notice.Height + ScaleY(10);
  NoticeAcknowledged.Caption := 'I understand and acknowledge the monitoring notice.';
end;

function NextButtonClick(CurPageID: Integer): Boolean;
begin
  Result := (CurPageID <> NoticePage.ID) or NoticeAcknowledged.Checked;
  if not Result then
    MsgBox('Acknowledge the monitoring notice to continue.', mbInformation, MB_OK);
end;

function RunLifecycle(Script, Action: string): string;
var
  ResultCode: Integer;
  Diagnostic: AnsiString;
  DiagnosticPath: string;
begin
  Result := '';
  DiagnosticPath := ExpandConstant('{tmp}\deviceagent-setup-diagnostic.txt');
  if Exec(ExpandConstant('{sys}\WindowsPowerShell\v1.0\powershell.exe'),
    '-NoProfile -NonInteractive -ExecutionPolicy Bypass -File "' + Script +
    '" -Action ' + Action + ' -DiagnosticPath "' + DiagnosticPath + '"',
    '', SW_HIDE, ewWaitUntilTerminated, ResultCode) then
  begin
    if ResultCode <> 0 then
    begin
      if LoadStringFromFile(DiagnosticPath, Diagnostic) then
        Result := Trim(string(Diagnostic))
      else
        Result := 'The DeviceAgent ' + Action + ' step failed. Contact IT.';
    end;
  end
  else
    Result := 'Windows PowerShell could not be started for the DeviceAgent ' + Action + ' step.';
  DeleteFile(DiagnosticPath);
  if Result <> '' then Log(Result);
end;

function PrepareToInstall(var NeedsRestart: Boolean): string;
begin
  if CompareText(ExpandConstant('{app}'), ExpandConstant('{autopf}\DeviceAgent')) <> 0 then
  begin
    Result := 'DeviceAgent must be installed in the Windows Program Files DeviceAgent folder.';
    Exit;
  end;
  ExtractTemporaryFile('fresh-service.ps1');
  Result := RunLifecycle(ExpandConstant('{tmp}\fresh-service.ps1'), 'Check');
end;

procedure CurStepChanged(CurStep: TSetupStep);
var
  Failure: string;
begin
  if CurStep = ssPostInstall then
  begin
    Failure := RunLifecycle(ExpandConstant('{app}\fresh-service.ps1'), 'Install');
    if Failure <> '' then RaiseException(Failure);
  end;
end;

procedure CurUninstallStepChanged(CurUninstallStep: TUninstallStep);
var
  Failure: string;
begin
  if CurUninstallStep = usUninstall then
  begin
    Failure := RunLifecycle(ExpandConstant('{app}\fresh-service.ps1'), 'Remove');
    if Failure <> '' then RaiseException(Failure);
  end;
end;
