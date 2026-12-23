@echo off
setlocal
title Stride Guide
powershell.exe -NoLogo -NoProfile -ExecutionPolicy Bypass -File "%~dp0tools\start_stride.ps1" %*
if errorlevel 1 (
  pause
  exit /b 1
)
