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

**La solución cumple todas las decisiones del estilo Cliente-Servidor de la tabla del docente y los seis módulos
pedidos. Ninguna verificación falla.**

| Decisión típica (tabla del docente) | Catálogo | Batería | Decisión tomada | Veredicto |
|---|---|---|---|---|
| Reparto de responsabilidades: ¿cliente delgado (SSR/MPA) o grueso (SPA)? | ADR-01 | CS-001 | Cliente delgado: el SERVIDOR genera el HTML; el nodo CLIENTE (Nginx) solo entrega CSS/JS y reenvía | 🟢 Cumple |
| Contrato y protocolo: ¿REST, gRPC, GraphQL, WebSocket/SSE? | ADR-02 · ADR-04 | CS-002 | HTTP con formularios: GET lee, POST cambia con CSRF; 403/404/500; sin CORS | 🟢 Cumple |
| Estado de la sesión: ¿sesión en el servidor o sin estado con tokens? | ADR-08 · ADR-11 | CS-003 (reemplazado), CS-004 | Sin estado: token HMAC-SHA256 en cookie HttpOnly; sin `$_SESSION` | 🟢 Cumple |
| Escalado del servidor: ¿cómo se replica ante picos? | ADR-11 | CS-004 | Dos réplicas; Nginx reparte (`upstream`, `max_fails`, `proxy_next_upstream`); `/health.php` | 🟢 Cumple |
| Validación e integridad: ¿quién es la autoridad? | ADR-03 | CS-005 | El SERVIDOR valida y decide precios y montos; la base refuerza con CHECK, FK, UNIQUE, EXCLUDE | 🟢 Cumple |
| Inferencia de IA: ¿cliente, servidor o ambos? | ADR-12 · ADR-14 · ADR-15 | CS-006 | No se usa IA; si se agrega, en el SERVIDOR | ⚪ No aplica (documentado) |
| Modo sin conexión y sincronización | ADR-03 · ADR-04 | No se desarrolla (ejercicio propuesto) | Sin Service Worker ni datos en el navegador | ⚪ Coherente |
| Correlación de peticiones | ADR-09 | Se menciona en CS-002 | `X-Request-ID` de Nginx, reenviado y registrado en Nginx, PHP y Apache | 🟢 Cumple |

CS-007 (riesgos de laboratorio) también cumple: PostgreSQL no se publica, `DB_PASS` es obligatoria y el firewall
del servidor solo admite al equipo cliente.

Versión en Word: [`Informe_Auditoria_ADR_ClienteServidor.docx`](Informe_Auditoria_ADR_ClienteServidor.docx).
Detalle de cada verificación: [`resultados/auditoria_20261214_codigo_y_dos_replicas.md`](resultados/auditoria_20261214_codigo_y_dos_replicas.md).

## 2. Módulos

| Módulo | Controlador | Cómo respeta el estilo | Veredicto |
|---|---|---|---|
| Servicios | `ServiceController` | Contratar/cancelar por POST + CSRF; precio desde el catálogo; sin contratos con fechas cruzadas (EXCLUDE) | 🟢 Cumple |
| Gestionar casilleros | `LockerController` | Alquilar/liberar por POST + CSRF; un alquiler activo por casillero y por miembro; no se alquila en mantenimiento | 🟢 Cumple |
| Gestionar rutinas de ejercicios | `RoutineController`, `ExerciseController`, `AssignmentController`, `WorkoutController` | Plan semanal, asignación sin cruces (EXCLUDE), registro de entrenamientos; validación en el SERVIDOR | 🟢 Cumple |
| Gestionar alimentación – dieta semanal | `DietController` | Comidas por día con UNIQUE (dieta, día, comida); asignación sin cruces; copiar día por POST + CSRF | 🟢 Cumple |
| Gestionar accesos | `AuthController`, `UserController` | Login con token sin sesión; roles admin/recepción/entrenador; bloqueo tras 5 intentos; bitácora | 🟢 Cumple |
| Gestionar productos del gym | `ProductController` | Venta con precio de la base (`RETURNING price`); stock nunca negativo (CHECK); POST + CSRF | 🟢 Cumple |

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

| | Nodo CLIENTE | Nodo SERVIDOR |
|---|---|---|
| Equipo | Carlos (Windows) | Compañero (macOS) |
| IP | 172.17.168.191 | 172.17.164.236 |
| Contenedores | `cliente` (Nginx) | `servidor`, `servidor-replica` (PHP + Apache), `db` (PostgreSQL, sin publicar) |

Comprobado en la ejecución real:

- El CLIENTE alcanza los puertos 8000 y 8001 del SERVIDOR, y Nginx llega a la réplica (`ok 2e399bfdb3ec`).
- Las peticiones del CLIENTE (`cliente=10.88.0.1`) llegan al SERVIDOR repartidas entre `servidor-1` y
  `servidor-replica-1`, cada una con su `req=<ID>`.
- El puerto 5432 del SERVIDOR está cerrado.

Para repetirlo: doble clic en `docker\dos-equipos\cliente\arrancar-cliente.cmd` (CLIENTE) y, para la
auditoría desde ese equipo, en `auditar-dos-equipos.cmd`.

### Evidencia de la ejecución en dos equipos

![Nodo CLIENTE levantado: llega a los puertos 8000/8001 y Nginx alcanza al SERVIDOR](evidencias/01_nodo_cliente.png)

![Log del SERVIDOR: peticiones del CLIENTE (cliente=10.88.0.1) repartidas entre servidor-1 y servidor-replica-1, cada una con su req=<ID>](evidencias/02_log_nodo_servidor.png)

