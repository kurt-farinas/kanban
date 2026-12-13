' Runs one Claude inbox script hidden: inbox-boot.ps1 (login notice) or the one named as the first argument,
' e.g. inbox-open.ps1. Run by the "Claude inbox boot" and "Claude inbox open" scheduled tasks (see README).
' The scripts are in the bin folder of one setup: %USERPROFILE%\.claude-<setup>.
Set sh = CreateObject("WScript.Shell")
Set fso = CreateObject("Scripting.FileSystemObject")
name = "inbox-boot.ps1"
If WScript.Arguments.Count > 0 Then name = WScript.Arguments(0)
For Each f In fso.GetFolder(sh.ExpandEnvironmentStrings("%USERPROFILE%")).SubFolders
    script = f.Path & "\bin\" & name
    If Left(f.Name, 7) = ".claude" And fso.FileExists(script) Then
        sh.Run "powershell -NoProfile -File """ & script & """", 0, False
        Exit For
    End If
Next
