@echo off
REM Levanta el NODO CLIENTE apuntando al SERVIDOR del companero
cd /d "%~dp0..\..\.."
powershell -NoProfile -ExecutionPolicy Bypass -Command "Start-Transcript -Path docker\dos-equipos\cliente\arranque.log -Force | Out-Null; & .\docker\dos-equipos\levantar-cliente.ps1 -ServidorIp 172.17.164.236; Stop-Transcript | Out-Null"
pause
