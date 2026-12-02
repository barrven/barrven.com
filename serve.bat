@echo off
REM Start the site locally at a document root. Pass a port to override 8000:
REM   serve.bat 8080
REM
REM XAMPP's htdocs cannot serve this app from a subdirectory (every URL the
REM app builds is root-absolute), so this uses PHP's built-in server instead.

setlocal
cd /d "%~dp0"

set PHP=php
where php >nul 2>nul || set PHP=C:\xampp\php\php.exe

set PORT=%1
if "%PORT%"=="" set PORT=8000

echo Serving http://localhost:%PORT%/   (Ctrl+C to stop)
"%PHP%" -S localhost:%PORT% -t public dev-server.php
