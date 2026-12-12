' Login notice for the Claude inbox, run hidden by the "Claude inbox boot" scheduled task (see README).
' The scripts are in the bin folder of one setup: %USERPROFILE%\.claude-<setup>.
Set sh = CreateObject("WScript.Shell")
Set fso = CreateObject("Scripting.FileSystemObject")
For Each f In fso.GetFolder(sh.ExpandEnvironmentStrings("%USERPROFILE%")).SubFolders
    script = f.Path & "\bin\inbox-boot.ps1"
    If Left(f.Name, 7) = ".claude" And fso.FileExists(script) Then
        sh.Run "powershell -NoProfile -File """ & script & """", 0, False
        Exit For
    End If
Next
