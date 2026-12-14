@echo off
REM Auditoria de ADR en vivo: nodo CLIENTE (este equipo) y SERVIDOR 172.17.164.236
cd /d "%~dp0..\..\.."
docker run --rm --network gimnasio-cliente_cliente -v "%cd%:/app" -w /app php:8.1-cli php auditoria/auditar_adrs.php --cliente=http://cliente --servidor=http://172.17.164.236:8000,http://172.17.164.236:8001 > auditoria\resultados\consola_dos_equipos.txt 2>&1
type auditoria\resultados\consola_dos_equipos.txt
pause
