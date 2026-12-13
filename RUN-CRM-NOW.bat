@echo off
title Travel CRM
cd /d "%~dp0"
echo Starting Travel CRM...
echo.
echo This window must stay open while you use the CRM.
echo.
if not exist "C:\xampp\php\php.exe" (
    echo PHP was not found at C:\xampp\php\php.exe
    pause
    exit /b 1
)
start "" cmd /c "ping 127.0.0.1 -n 6 >nul && start http://127.0.0.1:8000"
"C:\xampp\php\php.exe" artisan serve --host=127.0.0.1 --port=8000
echo.
echo Server stopped.
pause
