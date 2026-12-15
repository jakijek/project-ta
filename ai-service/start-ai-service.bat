@echo off
setlocal
cd /d "%~dp0"

rem === BananaSense AI Service - single launcher ===
rem Creates .venv and installs dependencies on first run, then starts FastAPI.

if not exist ".venv\Scripts\python.exe" (
    echo [setup] Creating virtual environment .venv ...
    python -m venv .venv
    if errorlevel 1 (
        echo [error] Failed to create venv. Is Python installed and on PATH?
        pause
        exit /b 1
    )
)

rem Install dependencies only when they are missing (fast no-op check otherwise)
".venv\Scripts\python.exe" -c "import fastapi, uvicorn, ultralytics, torch, PIL, pydantic_settings, multipart" >nul 2>nul
if errorlevel 1 (
    echo [setup] Installing dependencies from requirements.txt ...
    ".venv\Scripts\python.exe" -m pip install -r requirements.txt
    if errorlevel 1 (
        echo [error] pip install failed.
        pause
        exit /b 1
    )
)

echo [run] Starting BananaSense AI service on http://127.0.0.1:8100 ...
echo [run] Health check: curl http://127.0.0.1:8100/health
".venv\Scripts\python.exe" -m uvicorn app.main:app --host 127.0.0.1 --port 8100

pause
