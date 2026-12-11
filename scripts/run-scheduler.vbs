Option Explicit

Dim shell, fso, scriptDir, projectDir, phpPath, phpCmd, cmd, exitCode, logPath, ts, errDesc

Set shell = CreateObject("WScript.Shell")
Set fso = CreateObject("Scripting.FileSystemObject")

scriptDir = fso.GetParentFolderName(WScript.ScriptFullName)
projectDir = fso.GetParentFolderName(scriptDir)

phpPath = ""
If WScript.Arguments.Count > 0 Then
    If fso.FileExists(WScript.Arguments(0)) Then
        phpPath = WScript.Arguments(0)
    End If
End If

If phpPath <> "" Then
    phpCmd = """" & phpPath & """"
Else
    phpCmd = "php.exe"
End If

shell.CurrentDirectory = projectDir
cmd = phpCmd & " artisan schedule:run"

On Error Resume Next
' Window style 0 = completely hidden (no CMD window popup), True = wait until finished to avoid overlap
exitCode = shell.Run(cmd, 0, True)

If Err.Number <> 0 Then
    errDesc = Err.Description
    Err.Clear
    logPath = projectDir & "\storage\logs\scheduler-launcher.log"
    Set ts = fso.OpenTextFile(logPath, 8, True)
    If Err.Number = 0 Then
        ts.WriteLine Now & " [ERROR] Failed to execute: " & cmd & " (" & errDesc & ")"
        ts.Close
    End If
    Err.Clear
End If
On Error GoTo 0
