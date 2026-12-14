# Proceso de auditoría de los ADR (estilo Cliente-Servidor)

`auditar_adrs.php` comprueba que la solución cumple **estrictamente** los ADR de `docs/adr/`
(CS-001 … CS-007 y ADR-09), que salen de la tabla "Decisiones típicas del estilo" del docente.
Un ADR **cumple** solo si pasan todas sus verificaciones; si falla una, **no cumple**.

| Parte | Qué revisa | Necesita |
|---|---|---|
| 1. Estática (40 reglas) | Código, vistas, esquema SQL, Nginx, Dockerfile y docker-compose | Solo el proyecto |
| 2. En ejecución (hasta 22 pruebas) | Peticiones HTTP reales al nodo CLIENTE y a las dos réplicas del SERVIDOR | Los dos equipos encendidos |

El script no instala nada (PHP puro). Termina con código 1 si algo falla y deja el informe en
`auditoria/resultados/auditoria_AAAAMMDD_HHMMSS.md`.

## Qué verifica cada ADR

| ADR | Ejemplos de verificaciones |
|---|---|
| CS-001 Cliente delgado | El HTML lo generan los controladores; no hay SPA (`index.html`, `fetch`); el JS no calcula montos; Nginx del CLIENTE solo sirve `/assets/` y hace `proxy_pass`; en vivo, `/assets` lo responde el CLIENTE y las páginas el SERVIDOR |
| CS-002 Contrato HTTP | Toda acción que escribe en la base exige POST + CSRF; ninguna vista borra con un enlace GET; todos los formularios POST llevan CSRF; 403/404/500 correctos; sin CORS ni otros protocolos; en vivo: GET que borra → 403, POST sin CSRF → 403, ruta inexistente → 404 |
| ADR-09 Correlación | Nginx genera y reenvía `X-Request-ID` y lo registra; PHP y Apache usan el mismo ID; en vivo: el ID enviado vuelve igual |
| CS-004 (reemplaza CS-003) | Sin `session_start`/`$_SESSION`; token HMAC-SHA256; cookies HttpOnly + SameSite=Strict; revocación; permisos por rol antes del controlador; 2 réplicas, balanceo y chequeo de salud; en vivo: el mismo token vale en ambas réplicas, el CLIENTE reparte entre ellas y cerrar sesión invalida copias del token |
| CS-005 Autoridad del SERVIDOR | Validación con `toInt/isText/isDate/toMoney`; monto del pago = `membership_types.price`; precios de ventas y servicios desde la base; SQL preparado; sin fugas de errores internos; `CHECK/FK/UNIQUE/EXCLUDE`; en vivo (`--escritura`): un pago enviado con `amount=0.01` se guarda con el precio real |
| CS-006 IA | Documentado; no hay inferencia en el navegador |
| Sin conexión | Sin Service Worker ni datos en el navegador (coherente con cliente delgado) |
| CS-007 Riesgos | PostgreSQL sin publicar (y en vivo, el 5432 cerrado); `DB_PASS` obligatoria; firewall por IP |

## Cómo ejecutarla

Desde la raíz del proyecto, en el equipo de **Carlos (CLIENTE)**, con los dos equipos ya levantados
según `GUIA_DOS_EQUIPOS.md`. Cambie `192.168.1.20` por la IP del compañero.

**Windows con Docker Desktop (sin instalar PHP):**

```powershell
docker run --rm -v "${PWD}:/app" -w /app php:8.1-cli php auditoria/auditar_adrs.php `
  --cliente=http://host.docker.internal:8080 `
  --servidor=http://192.168.1.20:8000,http://192.168.1.20:8001 `
  --usuario=admin --clave='SU_CLAVE' --escritura
```

**Con PHP instalado (macOS/Linux o XAMPP):**

```bash
php auditoria/auditar_adrs.php --cliente=http://localhost:8080 \
  --servidor=http://192.168.1.20:8000,http://192.168.1.20:8001 \
  --usuario=admin --clave='SU_CLAVE' --escritura
```

Solo la parte estática: `php auditoria/auditar_adrs.php` (o el mismo `docker run` sin opciones).

Notas:
- `--clave` es la contraseña **ya cambiada** del admin (la temporal `Admin2026!` obliga a cambiarla primero).
- `--escritura` crea un miembro y un pago de prueba y luego borra el miembro (y su pago). Sin esa opción la
  auditoría no modifica datos.
- Las pruebas de réplicas necesitan las dos (`servidor` y `servidor-replica`) encendidas.

## Cómo se comprobó que la auditoría detecta incumplimientos

En una copia del proyecto se introdujeron 10 violaciones a propósito (sesión PHP, enlace GET que borra,
cabecera CORS, `fetch` y cálculo de total en el JS, acción que escribe sin POST, pago que lee `amount`,
upstream con una sola réplica, PostgreSQL publicado, `echo $e->getMessage()` y un formulario sin CSRF).
La auditoría marcó las 10 como **FALLA** en el ADR correspondiente.
