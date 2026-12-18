@echo off
rem SPDX-License-Identifier: CC-BY-ND-4.0
rem Drone Watch 1.1.0 (2026-11-27) - start the scanner on Windows (Bluetooth only).
rem Settings: C:\ProgramData\DroneWatch\drone_watch.conf   Data: C:\ProgramData\DroneWatch
rem Output is appended to C:\ProgramData\DroneWatch\scanner.log

cd /d "%~dp0.."
if not exist "%ProgramData%\DroneWatch" mkdir "%ProgramData%\DroneWatch"
set PYTHONUTF8=1
py -3 drone_watch.py --config "%ProgramData%\DroneWatch\drone_watch.conf" %* >> "%ProgramData%\DroneWatch\scanner.log" 2>&1
