' Hidden launcher for Device Monitoring Agent
Option Explicit

Dim fso, shell, installDir, nodeExe, agentJs, logFile, wmi, procs, proc, cmdLine

Set fso = CreateObject("Scripting.FileSystemObject")
Set shell = CreateObject("WScript.Shell")

installDir = fso.GetParentFolderName(WScript.ScriptFullName)
shell.CurrentDirectory = installDir
logFile = fso.BuildPath(installDir, "agent.log")

Sub WriteLauncherLog(level, message)
    On Error Resume Next
    Dim ts, stream
    ts = Year(Now) & "-" & Right("0" & Month(Now), 2) & "-" & Right("0" & Day(Now), 2) & "T" & _
         Right("0" & Hour(Now), 2) & ":" & Right("0" & Minute(Now), 2) & ":" & Right("0" & Second(Now), 2)
    Set stream = fso.OpenTextFile(logFile, 8, True)
    If Err.Number = 0 Then
        stream.WriteLine "[" & ts & "] [" & level & "] [Launcher] " & message
        stream.Close
    End If
    Err.Clear
    On Error GoTo 0
End Sub

nodeExe = fso.BuildPath(installDir, "node.exe")
If Not fso.FileExists(nodeExe) Then
    WriteLauncherLog "WARN", "Bundled node.exe missing in " & installDir & "; falling back to PATH node.exe."
    nodeExe = "node.exe"
End If

agentJs = fso.BuildPath(installDir, "agent.js")
If Not fso.FileExists(agentJs) Then
    WriteLauncherLog "ERROR", "agent.js not found at " & agentJs & "; cannot start agent."
    WScript.Quit 1
End If

' Single-instance check before spawning node.exe
On Error Resume Next
Set wmi = GetObject("winmgmts:\\.\root\cimv2")
If Err.Number = 0 Then
    Set procs = wmi.ExecQuery("SELECT CommandLine FROM Win32_Process WHERE Name = 'node.exe'")
    For Each proc In procs
        cmdLine = LCase(proc.CommandLine & "")
        If InStr(cmdLine, LCase(agentJs)) > 0 Or (InStr(cmdLine, LCase(installDir)) > 0 And InStr(cmdLine, "agent.js") > 0) Then
            WScript.Quit 0
        End If
    Next
Else
    Err.Clear
End If
On Error GoTo 0

' Start node.exe agent.js hidden (window style 0), non-blocking
On Error Resume Next
shell.Run """" & nodeExe & """ """ & agentJs & """", 0, False
If Err.Number <> 0 Then
    WriteLauncherLog "ERROR", "Failed to start node.exe agent.js: " & Err.Description & " (0x" & Hex(Err.Number) & ")"
    Err.Clear
    WScript.Quit 1
End If
On Error GoTo 0
