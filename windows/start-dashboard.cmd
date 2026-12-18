@echo off
rem SPDX-License-Identifier: CC-BY-ND-4.0
rem Drone Watch 1.1.0 (2026-11-27) - serve the dashboard on Windows with PHP's built-in server.
rem Open http://localhost:8080/ on this PC, or http://<this-pc-address>:8080/ from another device.
rem PHP must be on the PATH, with extension=pdo_sqlite enabled in php.ini (see README section 10).

if not exist "%ProgramData%\DroneWatch" mkdir "%ProgramData%\DroneWatch"
cd /d "%~dp0..\dashboard"
php -S 0.0.0.0:8080 -t . >> "%ProgramData%\DroneWatch\dashboard.log" 2>&1
