@echo off
setlocal
cd /d "%~dp0" || exit /b 1
set "runtime=%~1"
if not defined runtime set "runtime=%USERPROFILE%\.cache\codex-runtimes\codex-primary-runtime\dependencies\python\python.exe"
if not exist "%runtime%" (
  echo Supply the full path to Python 3.12.16 as the first argument.
  exit /b 1
)
"%runtime%" -I -B -c "import platform,sys; sys.exit(platform.python_version() != '3.12.16')" || exit /b 1
if not exist ".venv\Scripts\python.exe" (
  "%runtime%" -I -B -m venv .venv || exit /b 1
)
".venv\Scripts\python.exe" -I -B -c "import platform,sys; sys.exit(platform.python_version() != '3.12.16')" || exit /b 1
".venv\Scripts\python.exe" -I -B -m pip install --disable-pip-version-check --only-binary=:all: -r requirements.txt || exit /b 1
".venv\Scripts\python.exe" -I -B -m pip check || exit /b 1
echo Environment ready.
