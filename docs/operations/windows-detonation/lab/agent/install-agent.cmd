@echo off
setlocal
rem Self-elevating launcher for the one-time WINDET QEMU guest agent install.
powershell.exe -NoProfile -ExecutionPolicy Bypass -Command "Start-Process -FilePath 'powershell.exe' -Verb RunAs -ArgumentList '-NoProfile','-ExecutionPolicy','Bypass','-File','%~dp0install-agent.ps1'"
endlocal
