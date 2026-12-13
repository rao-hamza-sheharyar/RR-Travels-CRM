@echo off
start "Travel CRM Server" "%~dp0server-only.bat"
ping 127.0.0.1 -n 5 >nul
start "" http://127.0.0.1:8000
