# SPDX-License-Identifier: CC-BY-ND-4.0
# Drone Watch 1.1.0 (2026-11-27) - start the scanner and dashboard when you sign in to Windows.
#
# Run once in PowerShell, from the DroneWatch folder:
#   powershell -ExecutionPolicy Bypass -File windows\install-autostart.ps1
# Remove again with:
#   powershell -ExecutionPolicy Bypass -File windows\install-autostart.ps1 -Remove
#
# The tasks run as YOU, at sign-in, with no visible window. Windows' Bluetooth
# scanning needs a signed-in user session, so they stop when you sign out.

param([switch]$Remove)

$names = "DroneWatch Scanner", "DroneWatch Dashboard"
if ($Remove) {
    foreach ($n in $names) { Unregister-ScheduledTask -TaskName $n -Confirm:$false -ErrorAction SilentlyContinue }
    Write-Host "Removed the Drone Watch tasks."
    return
}

$here = Split-Path -Parent $MyInvocation.MyCommand.Path
$scripts = @{ "DroneWatch Scanner" = "start-scanner.cmd"; "DroneWatch Dashboard" = "start-dashboard.cmd" }
New-Item -ItemType Directory -Force -Path "$env:ProgramData\DroneWatch" | Out-Null

foreach ($n in $names) {
    $action   = New-ScheduledTaskAction -Execute "cmd.exe" -Argument "/c `"$here\$($scripts[$n])`""
    $trigger  = New-ScheduledTaskTrigger -AtLogOn -User $env:USERNAME
    $settings = New-ScheduledTaskSettingsSet -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries `
                  -ExecutionTimeLimit ([TimeSpan]::Zero) -RestartCount 999 -RestartInterval (New-TimeSpan -Minutes 1)
    $principal = New-ScheduledTaskPrincipal -UserId $env:USERNAME -LogonType Interactive -RunLevel Limited
    Register-ScheduledTask -TaskName $n -Action $action -Trigger $trigger -Settings $settings `
        -Principal $principal -Force | Out-Null
    Start-ScheduledTask -TaskName $n
    Write-Host "Installed and started: $n"
}
Write-Host "Dashboard: http://localhost:8080/   Logs: $env:ProgramData\DroneWatch\*.log"
