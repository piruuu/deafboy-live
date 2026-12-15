@echo off
setlocal
cd /d "%~dp0"
echo DEAFBOY LIVE - Diagnostico NTFS
echo Solo en una coleccion y usuario Windows de pruebas.
py -3 -c "import sys; sys.exit(0 if sys.version_info >= (3,10) else 1)" >nul 2>&1
if errorlevel 1 (
  echo Se necesita Python 3.10 o posterior con el lanzador py.
  echo https://www.python.org/downloads/windows/
  if /i not "%~1"=="--self-test" pause
  exit /b 2
)
if /i "%~1"=="--self-test" (
  py -3 "%~dp0ntfs_poc.py" --self-test
  exit /b
)
py -3 "%~dp0ntfs_poc.py" --method all
set "RC=%ERRORLEVEL%"
echo.
echo Codigo de salida: %RC%
echo Registros: %LOCALAPPDATA%\DeafboyResearch\logs
pause
exit /b %RC%
