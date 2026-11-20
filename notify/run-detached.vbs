' Starts a program hidden and fully detached from the caller: WMI creates it, so it inherits none of the caller's
' handles (a Claude hook's output pipe stays free and the hook ends at once). Arguments: the program, then its arguments.
Option Explicit
Dim args, i, cmd, wmi, cfg, pid
Set args = WScript.Arguments
For i = 0 To args.Count - 1
    cmd = cmd & """" & args(i) & """ "
Next
Set wmi = GetObject("winmgmts:\\.\root\cimv2")
Set cfg = wmi.Get("Win32_ProcessStartup").SpawnInstance_
cfg.ShowWindow = 0
wmi.Get("Win32_Process").Create Trim(cmd), Null, cfg, pid
