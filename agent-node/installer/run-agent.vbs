' Hidden launcher for Device Monitoring Agent
Option Explicit

Dim fso, shell, installDir, nodeExe, agentJs, wmi, procs, proc, cmdLine

Set fso = CreateObject("Scripting.FileSystemObject")
Set shell = CreateObject("WScript.Shell")

installDir = fso.GetParentFolderName(WScript.ScriptFullName)
shell.CurrentDirectory = installDir

nodeExe = fso.BuildPath(installDir, "node.exe")
If Not fso.FileExists(nodeExe) Then
    nodeExe = "node.exe"
End If

agentJs = fso.BuildPath(installDir, "agent.js")
If Not fso.FileExists(agentJs) Then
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
End If
On Error GoTo 0

' Start node.exe agent.js hidden (window style 0), non-blocking
shell.Run """" & nodeExe & """ """ & agentJs & """", 0, False
