# Informe de auditoría de cumplimiento de ADR – Estilo Cliente-Servidor

| | |
|---|---|
| **Proyecto** | Sistema de Gestión de Gimnasio (PHP MVC + PostgreSQL) |
| **Versión auditada** | `main` en el commit 47f3ea0 (PR #4: módulos nuevos, accesos por usuarios y roles, despliegue en dos equipos) |
| **Fecha** | 14-12-2026 |
| **ADR de referencia** | Tabla "Decisiones típicas del estilo" del docente, redactada en [`docs/adr/`](../docs/adr/README.md) (CS-001 … CS-007) |
| **Herramienta** | [`auditoria/auditar_adrs.php`](auditar_adrs.php): proceso automático y repetible (ver [README](README.md)) |
| **Criterio** | **Estricto**: un ADR cumple solo si pasan *todas* sus verificaciones; si falla una, no cumple |

## 1. Resultado

**La solución cumple todos los ADR del estilo Cliente-Servidor. Pasan las 55 verificaciones evaluadas y no falla ninguna.**

| ADR | Decisión típica | Catálogo | Veredicto | Verificaciones |
|---|---|---|---|---|
| CS-001 | Cliente delgado (SSR/MPA) | ADR-01 | 🟢 Cumple en código (la prueba en vivo del nodo CLIENTE se hace con los dos equipos, sección 5) | 6 pasan · 0 fallan |
| CS-002 | Contrato y protocolo: HTTP con formularios | ADR-02 · ADR-04 | 🟢 Cumple | 14 pasan · 0 fallan |
| — | Correlación de peticiones (en CS-002) | ADR-09 | 🟢 Cumple | 4 pasan · 0 fallan |
| CS-003 | Sesión en el servidor | ADR-08 | Reemplazado por CS-004 (comprobado: no se usan sesiones) | incluido en CS-004 |
| CS-004 | Servidor sin estado con tokens y escalado | ADR-08 · ADR-11 | 🟢 Cumple | 16 pasan · 0 fallan |
| CS-005 | El servidor es la autoridad de la validación | ADR-03 | 🟢 Cumple | 8 pasan · 0 fallan |
| CS-006 | Inferencia de IA | ADR-12 · ADR-14 · ADR-15 | ⚪ No aplica: documentado y sin IA en el cliente | 2 pasan · 0 fallan |
| — | Modo sin conexión y sincronización | ADR-03 · ADR-04 | ⚪ No se desarrolla (ejercicio propuesto); es coherente con el cliente delgado | 1 pasa · 0 fallan |
| CS-007 | Riesgos aceptados en laboratorio | — | 🟢 Cumple | 4 pasan · 0 fallan |

Versión en Word para entregar: [`Informe_Auditoria_ADR_ClienteServidor.docx`](Informe_Auditoria_ADR_ClienteServidor.docx).

Detalle de cada verificación: [`resultados/auditoria_20261214_prueba_dos_replicas.md`](resultados/auditoria_20261214_prueba_dos_replicas.md).

## 2. Alcance: módulos auditados

| Módulo | Controlador(es) |
|---|---|
| Servicios | `ServiceController` |
| Gestionar casilleros | `LockerController` |
| Gestionar rutinas de ejercicios | `RoutineController`, `ExerciseController`, `AssignmentController`, `WorkoutController` |
| Gestionar alimentación (dieta semanal) | `DietController` |
| Gestionar accesos | `AuthController`, `UserController` |
| Gestionar productos del gym | `ProductController` |
| Base (miembros, clases, pagos) | `MemberController`, `ClassController`, `PaymentController` |

## 3. Proceso de auditoría

1. **Revisión estática (40 reglas).** El script revisa los controladores, las vistas, el esquema SQL, el
   JavaScript, la configuración de Nginx, el `Dockerfile` y los `docker-compose`. Por ejemplo, detecta por
   análisis de código las **50 acciones que escriben en la base** y comprueba que todas exigen POST y un
   token CSRF. También verifica que los **41 formularios POST** lleven ese token.
2. **Pruebas en ejecución.** El script hace peticiones HTTP reales a **dos réplicas** del SERVIDOR, que
   comparten una base PostgreSQL. Pruebas con sesión iniciada y escritura:
   - Un GET que borra recibe 403.
   - Un POST sin CSRF recibe 403.
   - Una ruta inexistente recibe 404.
   - Las entradas inválidas no producen errores 500 ni revelan detalles internos.
   - El token de la réplica 1 vale en la réplica 2.
   - Al cerrar sesión, una copia del token deja de valer.
   - Un pago enviado con `amount=0.01` se guarda con el precio real de la membresía ($50.00).
   - El `X-Request-ID` enviado vuelve igual.
   - El puerto 5432 está cerrado.
3. **Control de la auditoría.** Para comprobar que el proceso detecta incumplimientos, en una copia del
   proyecto se introdujeron **10 violaciones a propósito**. La auditoría marcó las 10 como FALLA, cada una en
   su ADR:

   | Violación introducida | ADR afectado |
   |---|---|
   | `session_start()` | CS-003/CS-004 |
   | Enlace GET que borra | CS-002 |
   | Cabecera CORS | CS-002 |
   | `fetch` y cálculo de un total en el JavaScript | CS-001 |
   | Acción que escribe sin POST | CS-002 |
   | Pago que lee `amount` del navegador | CS-005 |
   | `upstream` con una sola réplica | CS-004 |
   | PostgreSQL publicado en la red | CS-007 |
   | `echo $e->getMessage()` | CS-005 |
   | Formulario sin CSRF | CS-002 |

## 4. Evidencia por ADR

| ADR | Dónde se cumple |
|---|---|
| CS-001 | El HTML lo generan los controladores con `views/**`. No hay `index.html`, `fetch` ni lógica de montos en `public/assets/js/main.js`. El nodo CLIENTE (`docker/dos-equipos/cliente`) es solo Nginx: sirve `/assets/` y hace `proxy_pass` al SERVIDOR. |
| CS-002 | `SecureController::requireValidPost()` en todas las acciones que cambian datos. Las acciones de borrar son formularios POST. `AppLog::fail(403/404/500)`. Sin CORS ni otros protocolos. El contrato está en `README.md`. |
| ADR-09 | Nginx usa `proxy_set_header X-Request-ID $request_id` y lo registra en su `log_format`. PHP lo maneja con `AppLog::requestId()` en la respuesta y en cada error. Apache lo registra con su `LogFormat`. |
| CS-004 | Sin `session_start` ni `$_SESSION`. Token HMAC-SHA256 (`config/Token.php`) en cookie HttpOnly con SameSite=Strict. Revocación con `token_version`. `Permissions::can` se aplica antes del controlador. `servidor` y `servidor-replica` reciben el reparto del `upstream` del CLIENTE, con `max_fails` y `proxy_next_upstream`. Chequeo de salud con `/health.php` y `HEALTHCHECK`. |
| CS-005 | Validaciones `toInt`, `isText`, `isDate` y `toMoney`. El monto del pago sale de `membership_types.price`. Los precios de productos y servicios salen del catálogo. PDO preparado. El CLIENTE solo ve mensajes genéricos. La base tiene 37 `CHECK`, 19 FK, 12 `UNIQUE` y 3 `EXCLUDE`. |
| CS-006 | Documentado en `docs/adr/CS-006-inferencia-ia.md`. No hay IA en el navegador; si se agrega, irá en el SERVIDOR. |
| CS-007 | PostgreSQL está en una red interna de Docker, sin puerto publicado. `DB_PASS` es obligatoria. El firewall del SERVIDOR solo admite la IP del CLIENTE. HTTP sin TLS se acepta solo en el laboratorio. |

## 5. Ejecución en los dos equipos

En la demostración se repite la auditoría con la arquitectura real. El compañero es el SERVIDOR y Carlos el
CLIENTE. Ese escenario agrega las pruebas del nodo CLIENTE:

- `/assets` lo entrega Nginx sin pasar por el SERVIDOR.
- El `X-Request-ID` lo genera Nginx.
- Las peticiones se reparten entre las dos réplicas.

En el equipo de Carlos basta con doble clic en `docker\dos-equipos\cliente\arrancar-cliente.cmd` y luego en
`auditar-dos-equipos.cmd`. Ya se comprobó que el contenedor Nginx del CLIENTE alcanza al SERVIDOR
(`ok 2e399bfdb3ec`) y que el puerto 5432 del SERVIDOR está cerrado.

Comando equivalente:

```powershell
docker run --rm -v "${PWD}:/app" -w /app php:8.1-cli php auditoria/auditar_adrs.php `
  --network gimnasio-cliente_cliente ... --cliente=http://cliente `
  --servidor=http://IP_SERVIDOR:8000,http://IP_SERVIDOR:8001 `
  --usuario=admin --clave='SU_CLAVE' --escritura
```

El informe de esa ejecución queda en `auditoria/resultados/`.

### Evidencia de la ejecución en dos equipos

![Nodo CLIENTE levantado: llega a los puertos 8000/8001 y Nginx alcanza al SERVIDOR](evidencias/01_nodo_cliente.png)

![Log del SERVIDOR: peticiones del CLIENTE (cliente=10.88.0.1) repartidas entre servidor-1 y servidor-replica-1, cada una con su req=<ID>](evidencias/02_log_nodo_servidor.png)

