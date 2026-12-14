# NODO CLIENTE (equipo de Carlos): deja todo listo y levanta Nginx apuntando al SERVIDOR.
# Uso (PowerShell, desde la carpeta del proyecto):
#   powershell -ExecutionPolicy Bypass -File docker\dos-equipos\levantar-cliente.ps1 -ServidorIp 172.17.164.236
param(
    [string]$ServidorIp = "172.17.164.236",
    [int]$PuertoCliente = 8080
)
$ErrorActionPreference = "Continue"
Set-Location (Join-Path $PSScriptRoot "cliente")

function Paso($t) { Write-Host "`n== $t" -ForegroundColor Cyan }
function Bien($t) { Write-Host "  OK  $t" -ForegroundColor Green }
function Mal($t)  { Write-Host "  !!  $t" -ForegroundColor Red }

Paso "1. Docker"
docker info *> $null
if ($LASTEXITCODE -ne 0) { Mal "Docker no responde. Abra Docker Desktop, espere 'Engine running' y repita."; exit 1 }
Bien "Docker Desktop esta corriendo"

Paso "2. Su IP (pasela a su companero para el firewall del SERVIDOR)"
$miIp = (Get-NetIPConfiguration | Where-Object { $_.IPv4DefaultGateway -and $_.NetAdapter.Status -eq "Up" } |
         Select-Object -First 1).IPv4Address.IPAddress
Write-Host "  Su IP: $miIp" -ForegroundColor Yellow
Write-Host "  IP del SERVIDOR: $ServidorIp"

Paso "3. Archivo .env del CLIENTE"
@"
SERVIDOR_IP=$ServidorIp
PUERTO_SERVIDOR=8000
PUERTO_SERVIDOR_2=8001
PUERTO_CLIENTE=$PuertoCliente
"@ | Set-Content -Encoding ASCII .env
Bien "docker\dos-equipos\cliente\.env -> SERVIDOR_IP=$ServidorIp"

Paso "4. Red: este equipo llega al SERVIDOR?"
$red = $true
foreach ($p in 8000, 8001) {
    if ((Test-NetConnection $ServidorIp -Port $p -WarningAction SilentlyContinue).TcpTestSucceeded) { Bien "${ServidorIp}:$p abierto" }
    else { Mal "${ServidorIp}:$p no responde"; $red = $false }
}
if (-not $red) {
    Write-Host @"
  Revise en el equipo SERVIDOR: Docker levantado (levantar-servidor.ps1), firewall abierto para $miIp
  y red Wi-Fi en perfil 'Privada'. Si la red de la universidad aisla equipos, usen el hotspot de un celular.
  El CLIENTE se levanta igual; cuando el SERVIDOR responda, solo recargue el navegador.
"@ -ForegroundColor Yellow
}

Paso "5. Levantar el nodo CLIENTE (Nginx)"
docker compose up -d --force-recreate
if ($LASTEXITCODE -ne 0) { Mal "docker compose fallo (revise si el puerto $PuertoCliente esta ocupado)"; exit 1 }
Start-Sleep -Seconds 2
Bien "Contenedor cliente arriba"

Paso "6. El contenedor llega al SERVIDOR?"
$desde = docker compose exec -T cliente wget -q -T 5 -O - "http://${ServidorIp}:8000/health.php" 2>$null
if ($desde -match "^ok") {
    Bien "Nginx alcanza al SERVIDOR: $desde"
} elseif ($red) {
    $bridge = docker network inspect bridge --format "{{(index .IPAM.Config 0).Subnet}}" 2>$null
    Mal "Su PC llega al SERVIDOR pero el contenedor no (red interna de Docker: $bridge)."
    Write-Host @"
  La IP $ServidorIp choca con la red interna de Docker. Solucion (una sola vez):
    Docker Desktop -> Settings -> Docker Engine -> agregue estas lineas dentro de las llaves { }:
      "bip": "10.200.0.1/24",
      "default-address-pools": [ { "base": "10.201.0.0/16", "size": 24 } ],
    Pulse 'Apply & restart' y vuelva a ejecutar este script.
"@ -ForegroundColor Yellow
} else {
    Mal "El SERVIDOR todavia no responde (vea el paso 4)."
}

Paso "7. Listo"
Write-Host "  Prueba del cliente:  http://localhost:$PuertoCliente/cliente-ok"
Write-Host "  Aplicacion:          http://localhost:$PuertoCliente   (admin / Admin2026! la primera vez)"
Write-Host "  Log del cliente:     docker compose -f docker\dos-equipos\cliente\docker-compose.yml logs -f"
Start-Process "http://localhost:$PuertoCliente"
