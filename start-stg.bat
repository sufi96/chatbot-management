@echo off
REM ============================================================
REM  Chatbot Management Hub - intranet (staging) starter
REM
REM  Same services as start-dev.bat, but bound to every network
REM  interface so other PCs can reach them:
REM    Admin portal   http://<this machine's IP>:8080
REM    API + widget   http://<this machine's IP>:8000
REM
REM  Like start-dev, it fetches the latest code from GitHub
REM  before it starts (fast-forward only; offline, or local
REM  changes in the way, it warns and starts with what is here).
REM
REM  Double-click to run. Stop it with stop-dev.bat, or Ctrl+C
REM  in the window this one opens.
REM ============================================================
setlocal

REM 0.0.0.0 = listen on every interface (start-dev.ps1 reads this).
set "STG_HOST=0.0.0.0"

REM The TTS server is optional. Delete this line to include it
REM (the first run with TTS downloads ~1-2 GB of PyTorch).
set "SKIP_TTS=1"

REM Composer for the admin portal (harmless if PATH already has it).
set "PATH=%PATH%;%LOCALAPPDATA%\Composer"

cd /d "%~dp0"

REM Update the code from GitHub first, so this machine runs what
REM was pushed last. Fast-forward only: it never makes a merge
REM commit. Offline, or with local changes in the way, it says so
REM and starts with the code already here.
where git >nul 2>nul
if %errorlevel%==0 (
    git pull --ff-only
    if errorlevel 1 (
        echo.
        echo       WARNING: git pull failed - offline, or local changes in the way.
        echo       Starting with the code already on this machine.
    )
) else (
    echo.
    echo       git is not on PATH. Starting with the code already here.
)

powershell -NoProfile -ExecutionPolicy Bypass -File "%~dp0start-stg.ps1"

echo.
pause