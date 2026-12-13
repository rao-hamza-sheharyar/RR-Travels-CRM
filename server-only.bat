@echo off
title Travel CRM Server
cd /d "%~dp0"
echo Starting Travel CRM at http://127.0.0.1:8000
echo Keep this window open.
echo.
"C:\xampp\php\php.exe" artisan serve --host=127.0.0.1 --port=8000
echo.
echo Server stopped. Press any key to close this window.
pause >nul
