@echo off
setlocal
rem Self-elevating launcher for the WINDET smoke test on the WINDET_SMOKE ISO.
powershell.exe -NoProfile -ExecutionPolicy Bypass -Command "Start-Process -FilePath 'powershell.exe' -Verb RunAs -ArgumentList '-NoProfile','-ExecutionPolicy','Bypass','-File','%~dp0smoke.ps1'"
endlocal
