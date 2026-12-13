@echo off
title Travel CRM Web Server
cd /d "%~dp0"
echo Starting Travel CRM Web at http://127.0.0.1:8000
echo Keep this window open while using the CRM.
echo.
start "" cmd /c "ping 127.0.0.1 -n 4 >nul && start http://127.0.0.1:8000"
"C:\xampp\php\php.exe" -S 127.0.0.1:8000 -t "%~dp0"
echo.
echo Server stopped.
pause
