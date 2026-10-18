@echo off
chcp 65001 >nul
rem Starts Apache (127.0.0.1:8088) + Cloudflare tunnel hidden, then shows the live VHHub status board here.
powershell -NoProfile -ExecutionPolicy Bypass -File "%~dp0pc-server\vhhub-console.ps1"
