# NODO SERVIDOR (equipo del companero): levanta PostgreSQL y dos replicas de Apache+PHP,
# y abre el firewall SOLO para el equipo CLIENTE.
# Uso (PowerShell COMO ADMINISTRADOR, desde la carpeta del proyecto):
#   powershell -ExecutionPolicy Bypass -File docker\dos-equipos\levantar-servidor.ps1 -IpCliente <IP de Carlos>
param(
    [Parameter(Mandatory = $true)][string]$IpCliente
)
$ErrorActionPreference = "Continue"
Set-Location (Join-Path $PSScriptRoot "servidor")

function Paso($t) { Write-Host "`n== $t" -ForegroundColor Cyan }
function Bien($t) { Write-Host "  OK  $t" -ForegroundColor Green }
function Mal($t)  { Write-Host "  !!  $t" -ForegroundColor Red }

$admin = ([Security.Principal.WindowsPrincipal][Security.Principal.WindowsIdentity]::GetCurrent()).IsInRole(
    [Security.Principal.WindowsBuiltInRole]::Administrator)

Paso "1. Docker"
docker info *> $null
if ($LASTEXITCODE -ne 0) { Mal "Docker no responde. Abra Docker Desktop, espere 'Engine running' y repita."; exit 1 }
Bien "Docker Desktop esta corriendo"

Paso "2. Archivo .env del SERVIDOR"
if (Test-Path .env) {
    Bien ".env ya existe (se conserva la clave de la base)"
} else {
    $clave = -join ((48..57) + (97..122) | Get-Random -Count 20 | ForEach-Object { [char]$_ })
    @"
DB_PASS=$clave
PUERTO_SERVIDOR=8000
PUERTO_SERVIDOR_2=8001
"@ | Set-Content -Encoding ASCII .env
    Bien ".env creado con una clave aleatoria para PostgreSQL"
}

Paso "3. Levantar base de datos y dos replicas (la primera vez tarda unos minutos)"
docker compose up -d --build
if ($LASTEXITCODE -ne 0) { Mal "docker compose fallo (puertos 8000/8001 ocupados? XAMPP?)"; exit 1 }
foreach ($p in 8000, 8001) {
    $ok = $false
    for ($i = 0; $i -lt 60 -and -not $ok; $i++) {
        try { $ok = (Invoke-WebRequest "http://localhost:$p/health.php" -UseBasicParsing -TimeoutSec 3).Content -match "^ok" } catch { }
        if (-not $ok) { Start-Sleep 5 }
    }
    if ($ok) { Bien "Replica en puerto $p responde" } else { Mal "La replica del puerto $p no responde: docker compose logs" }
}

Paso "4. Firewall: solo el equipo CLIENTE ($IpCliente) puede entrar a 8000-8001"
if ($admin) {
    Get-NetFirewallRule -DisplayName "Gimnasio SERVIDOR 8000-8001" -ErrorAction SilentlyContinue | Remove-NetFirewallRule
    New-NetFirewallRule -DisplayName "Gimnasio SERVIDOR 8000-8001" -Direction Inbound -Protocol TCP `
        -LocalPort 8000,8001 -RemoteAddress $IpCliente -Action Allow | Out-Null
    Bien "Regla de firewall creada"
    Get-NetConnectionProfile | Where-Object { $_.NetworkCategory -eq "Public" } |
        ForEach-Object { Set-NetConnectionProfile -InterfaceIndex $_.InterfaceIndex -NetworkCategory Private }
    Bien "Red en perfil Privado"
} else {
    Mal "Sin permisos de administrador: abra PowerShell como Administrador y repita para crear la regla."
}

Paso "5. Datos para Carlos"
$miIp = (Get-NetIPConfiguration | Where-Object { $_.IPv4DefaultGateway -and $_.NetAdapter.Status -eq "Up" } |
         Select-Object -First 1).IPv4Address.IPAddress
Write-Host "  IP de este SERVIDOR: $miIp" -ForegroundColor Yellow
Write-Host "  Usuario inicial: admin / Admin2026! (pide cambiar la clave)"
Write-Host "`n  Para la demo, deje el log abierto:"
Write-Host "    docker compose -f docker\dos-equipos\servidor\docker-compose.yml logs -f servidor servidor-replica"
