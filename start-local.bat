@echo off
rem Tries the portal on this computer at http://localhost:8080. Close the window to stop it.
setlocal
cd /d "%~dp0"
set "PORTAL_DATA_DIR=%~dp0local-data"
set "PORTAL_SKIP_SETUP_KEY=1"
set "PORTAL_ATTENDANCE_OPEN=1"
set "PHP="
for /d %%D in ("%APPDATA%\Local\lightning-services\php-8*") do if exist "%%D\bin\win64\php.exe" set "PHP=%%D\bin\win64"
if not defined PHP (
  echo PHP 8 was not found. It is part of the program "Local" from localwp.com.
  pause
  exit /b 1
)
start "" http://localhost:8080
"%PHP%\php.exe" -n -d extension_dir="%PHP%\ext" -d extension=pdo_sqlite -d extension=mbstring -d extension=zip -d upload_max_filesize=64M -d post_max_size=66M -d memory_limit=512M -S localhost:8080 -t "%CD%" tools\router.php
pause
