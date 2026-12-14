# Resultado de la auditoría de ADR – Cliente-Servidor

- **Fecha:** 2026-12-14 21:40:56
- **Comando:** `php auditoria/auditar_adrs.php --servidor=http://localhost:8000,http://localhost:8001 --usuario=admin --clave=*** --escritura`
- **Criterio:** estricto (un ADR cumple solo si pasan todas sus verificaciones)

## Veredicto

| ADR | Decisión | Veredicto | Pasan | Fallan |
|---|---|---|---|---|
| CS-001 | Cliente delgado (SSR/MPA) | 🟡 Cumple en código; falta verificar en ejecución | 6 | 0 |
| CS-002 | Contrato y protocolo HTTP | 🟢 Cumple | 14 | 0 |
| ADR-09 | Correlación de peticiones (en CS-002) | 🟢 Cumple | 4 | 0 |
| CS-004 | Servidor sin estado con tokens y escalado (reemplaza CS-003) | 🟢 Cumple | 16 | 0 |
| CS-005 | El SERVIDOR es la autoridad de validación e integridad | 🟢 Cumple | 8 | 0 |
| CS-006 | Inferencia de IA | ⚪ No aplica (documentado, sin IA en el cliente) | 2 | 0 |
| OFFLINE | Modo sin conexión (no se desarrolla) | ⚪ No se desarrolla (coherente) | 1 | 0 |
| CS-007 | Riesgos aceptados de laboratorio | 🟢 Cumple | 4 | 0 |

## Detalle

| ADR | Tipo | Verificación | Resultado | Evidencia |
|---|---|---|---|---|
| CS-001 | estática | El SERVIDOR genera el HTML: cada controlador responde con vistas de views/ | ✅ Pasa |  |
| CS-001 | estática | No hay un cliente SPA aparte (index.html/client.js) ni en public/ ni en deploy-cliente.sh | ✅ Pasa |  |
| CS-001 | estática | El JavaScript del navegador no pide datos al SERVIDOR (sin fetch/XHR/WebSocket) | ✅ Pasa |  |
| CS-001 | estática | El JavaScript del navegador no calcula montos ni reglas de negocio | ✅ Pasa |  |
| CS-001 | estática | El nodo CLIENTE (Nginx) solo sirve /assets/ y reenvía lo demás con proxy_pass | ✅ Pasa |  |
| CS-001 | estática | El compose del equipo CLIENTE no incluye PHP ni base de datos | ✅ Pasa |  |
| CS-002 | estática | Todos los controladores heredan de SecureController (POST + CSRF común) | ✅ Pasa |  |
| CS-002 | estática | Toda acción que escribe en la base exige POST + token CSRF (50 acciones) | ✅ Pasa | sin requireValidPost:  |
| CS-002 | estática | Ninguna vista cambia datos con un enlace GET (borrar, liberar, cancelar… son formularios POST) | ✅ Pasa |  |
| CS-002 | estática | Todo formulario POST lleva el token CSRF (41 formularios) | ✅ Pasa |  |
| CS-002 | estática | El router responde con códigos HTTP correctos (403, 404, 500), no con die() | ✅ Pasa |  |
| CS-002 | estática | Sin cabeceras CORS: navegador y SERVIDOR comparten origen a través del proxy | ✅ Pasa |  |
| CS-002 | estática | Un solo protocolo (HTTP + formularios): sin WebSocket, GraphQL ni gRPC | ✅ Pasa |  |
| CS-002 | estática | El contrato HTTP está documentado (README: "Contrato HTTP") | ✅ Pasa | README.md no tiene la sección "Contrato HTTP" |
| ADR-09 | estática | El nodo CLIENTE genera el X-Request-ID, lo reenvía al SERVIDOR y lo registra en su log | ✅ Pasa |  |
| ADR-09 | estática | El SERVIDOR (PHP) reutiliza el ID recibido, lo devuelve en la respuesta y lo escribe en cada error | ✅ Pasa | public/index.php / config/AppLog.php no propagan el ID |
| ADR-09 | estática | Apache registra el mismo ID en su log de acceso | ✅ Pasa | docker/Dockerfile sin LogFormat con X-Request-ID |
| CS-004 | estática | CS-003 reemplazado: ningún archivo PHP usa sesiones del SERVIDOR | ✅ Pasa |  |
| CS-004 | estática | Token firmado con HMAC-SHA256 y comparación en tiempo constante | ✅ Pasa | config/Token.php |
| CS-004 | estática | Las cookies (auth y csrf) se emiten en un solo lugar con HttpOnly y SameSite=Strict | ✅ Pasa | controllers/SecureController.php:82 |
| CS-004 | estática | Los tokens se pueden revocar (users.token_version comprobado en cada petición) | ✅ Pasa | falta token_version |
| CS-004 | estática | Autorización por rol en el SERVIDOR antes de ejecutar el controlador | ✅ Pasa | public/index.php no consulta Permissions::can antes del controlador |
| CS-004 | estática | Todas las réplicas comparten la clave de firma (APP_KEY o tabla app_keys) | ✅ Pasa | config/Token.php |
| CS-004 | estática | El SERVIDOR corre en 2 o más réplicas (equipo servidor) y sin IP fija (un equipo) | ✅ Pasa | réplicas en dos-equipos: 2 |
| CS-004 | estática | El CLIENTE reparte entre réplicas y deja fuera la que falla (upstream, max_fails, proxy_next_upstream) | ✅ Pasa |  |
| CS-004 | estática | Cada réplica tiene chequeo de salud (/health.php + HEALTHCHECK) | ✅ Pasa | falta health.php o HEALTHCHECK |
| CS-005 | estática | Los controladores que reciben datos los validan en el SERVIDOR (toInt, isText, isDate, toMoney…) | ✅ Pasa |  |
| CS-005 | estática | El monto del pago lo decide el SERVIDOR (membership_types.price), no el navegador | ✅ Pasa | PaymentController lee "amount" del CLIENTE o Payment::create no usa t.price |
| CS-005 | estática | Ventas de productos y contratos de servicios usan el precio del catálogo en la base | ✅ Pasa |  |
| CS-005 | estática | SQL siempre preparado: sin interpolar entradas del CLIENTE y sin emulación de prepares | ✅ Pasa |  |
| CS-005 | estática | El CLIENTE nunca recibe detalles internos (SQL, host): solo mensajes de negocio o genéricos | ✅ Pasa |  |
| CS-005 | estática | La base refuerza las reglas (CHECK=37, FOREIGN KEY=19, UNIQUE=12, EXCLUDE=3) | ✅ Pasa | database/schema.sql |
| CS-006 | estática | La decisión está documentada (docs/adr/CS-006) | ✅ Pasa | falta docs/adr/CS-006-inferencia-ia.md |
| CS-006 | estática | No hay inferencia de IA en el CLIENTE (si existiera, debe ir en el SERVIDOR) | ✅ Pasa |  |
| CS-006 | estática | Inferencia en el SERVIDOR: no se usa en esta versión | ➖ No evaluado / no aplica |  |
| OFFLINE | estática | Coherente con cliente delgado: sin Service Worker ni datos guardados en el navegador | ✅ Pasa |  |
| CS-007 | estática | PostgreSQL no se publica en la red (sin puerto 5432 en los compose) | ✅ Pasa |  |
| CS-007 | estática | La contraseña de la base es obligatoria (DB_PASS:?) y no está escrita en el código | ✅ Pasa |  |
| CS-007 | estática | El firewall del SERVIDOR solo admite al equipo CLIENTE (guía de dos equipos) | ✅ Pasa | GUIA_DOS_EQUIPOS.md sin regla de firewall por IP |
| CS-007 | estática | HTTP sin TLS: riesgo aceptado solo en laboratorio (documentado) | ➖ No evaluado / no aplica |  |
| CS-004 | ejecución | Réplica http://localhost:8000 responde a /health.php | ✅ Pasa | HTTP 200 ok replica-1 |
| CS-004 | ejecución | Réplica http://localhost:8001 responde a /health.php | ✅ Pasa | HTTP 200 ok replica-2 |
| ADR-09 | ejecución | El SERVIDOR conserva el ID que recibe y lo devuelve (mismo ID en ambos nodos) | ✅ Pasa | enviado auditoria-88d9b7e8aee0, devuelto auditoria-88d9b7e8aee0 |
| CS-002 | ejecución | Sin CORS: una petición con Origin ajeno no recibe Access-Control-Allow-Origin | ✅ Pasa | Access-Control-Allow-Origin= |
| CS-004 | ejecución | Sin token, el SERVIDOR redirige al inicio de sesión (autorización en el SERVIDOR) | ✅ Pasa | HTTP 302 → /index.php?controller=auth&action=login |
| CS-002 | ejecución | POST sin token CSRF es rechazado con 403 | ✅ Pasa | HTTP 403 |
| CS-004 | ejecución | El login entrega un token firmado en cookie HttpOnly; SameSite=Strict (sin sesión en el SERVIDOR) | ✅ Pasa | auth=eyJ1aWQiOjEsInZlciI6MiwiZXhwIjoxNzk3MzEzMjU2fQ.fbZ_7sMZlp1ornNHyMHzhoMHY1thI5Ek3syoJKW_n-0; expires=Tue, 15 Dec 2026 05:40:56 GMT; Max-Age=28800; path=/; HttpOnly; SameSite=Strict |
| CS-002 | ejecución | Ruta inexistente → 404 con mensaje genérico | ✅ Pasa | HTTP 404 |
| CS-002 | ejecución | Acción interna o inexistente → 404 | ✅ Pasa | HTTP 404 |
| CS-002 | ejecución | GET a una acción que borra es rechazado (403): GET solo lee | ✅ Pasa | HTTP 403 |
| CS-002 | ejecución | POST autenticado pero sin token CSRF es rechazado (403) | ✅ Pasa | HTTP 403 |
| CS-005 | ejecución | Entradas inválidas no producen errores 500 ni revelan detalles internos | ✅ Pasa |  |
| CS-004 | ejecución | El mismo token es aceptado por todas las réplicas sin volver a iniciar sesión | ✅ Pasa | replica-1:200, replica-2:200 |
| CS-004 | ejecución | Las réplicas son procesos distintos (X-Servidor distinto) | ✅ Pasa | replica-1:200, replica-2:200 |
| CS-005 | ejecución | Pago enviado con amount=0.01: el SERVIDOR guarda el precio de la membresía | ✅ Pasa | guardado: $50.00, precio: $50.00 |
| CS-004 | ejecución | Al cerrar sesión, una copia del token anterior deja de valer (revocación sin estado) | ✅ Pasa | HTTP 302 |
| CS-007 | ejecución | PostgreSQL no acepta conexiones en localhost:5432 desde este equipo | ✅ Pasa |  |
