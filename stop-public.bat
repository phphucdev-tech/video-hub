@echo off
chcp 65001 >nul
rem Stops only the VHHub Apache instance and the vh-pc tunnel; XAMPP's own Apache service keeps running.
powershell -NoProfile -ExecutionPolicy Bypass -File "%~dp0pc-server\vhhub-console.ps1" -Stop
