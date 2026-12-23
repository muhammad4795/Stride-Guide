@echo off
setlocal
cd /d "%~dp0" || exit /b 1
if not exist ".venv\Scripts\python.exe" (
  echo Candidate environment missing. See README.md.
  exit /b 1
)
".venv\Scripts\python.exe" -I -B verify.py
exit /b %errorlevel%
