@echo off
setlocal
cd /d "%~dp0"

rem === BananaSense - start all services in separate windows ===
rem Each service runs in its own window; close a window (or press Ctrl+C) to stop that service.

echo Starting BananaSense services...

start "BananaSense - Laravel web :8000" cmd /k "php artisan serve --host=127.0.0.1 --port=8000"
start "BananaSense - Vite assets" cmd /k "npm run dev"
start "BananaSense - Queue worker" cmd /k "php artisan queue:work"
start "BananaSense - MQTT listener" cmd /k "php artisan mqtt:listen"
start "BananaSense - Reverb WebSocket :8080" cmd /k "php artisan reverb:start --host=127.0.0.1 --port=8080"
start "BananaSense - AI service :8100" cmd /k "ai-service\start-ai-service.bat"

echo.
echo All services launched:
echo   Web        http://127.0.0.1:8000
echo   AI health  http://127.0.0.1:8100/health
echo   Reverb     ws://127.0.0.1:8080
echo.
echo Optional (run manually in another terminal):
echo   python simulator\esp32_simulator.py
echo.
pause
