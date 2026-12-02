@echo off
chcp 65001 >nul
cd /d "%~dp0.."
where php >nul 2>&1
if errorlevel 1 (
  echo [ERROR] PHP command not found in PATH.
  echo Please install PHP 8.3 or open a new terminal after installing PHP.
  pause
  exit /b 1
)
php "%~dp0start-server.php" %*
if errorlevel 1 pause
