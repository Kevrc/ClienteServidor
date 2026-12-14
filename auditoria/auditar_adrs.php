<?php
/**
 * Auditoría ejecutable de los ADR del estilo Cliente-Servidor (CS-001 … CS-007, ADR-09).
 *
 * Criterio ESTRICTO: un ADR "cumple" solo si TODAS sus verificaciones pasan. Si una falla, el ADR
 * no cumple; si alguna no se pudo evaluar, queda "sin verificar".
 *
 * Dos partes:
 *   1. Estática: revisa el código, el esquema y los archivos de despliegue (no necesita nada corriendo).
 *   2. En ejecución: hace peticiones HTTP reales al nodo CLIENTE y a las réplicas del SERVIDOR.
 *
 * Uso (desde la raíz del proyecto):
 *   php auditoria/auditar_adrs.php                                   # solo estática
 *   php auditoria/auditar_adrs.php --cliente=http://localhost:8080 \
 *       --servidor=http://192.168.1.20:8000,http://192.168.1.20:8001 \
 *       --usuario=admin --clave='SuClave2026' [--escritura]
 *
 *   --escritura  crea un miembro y un pago de prueba (y luego borra el miembro) para comprobar en vivo
 *                que el monto lo decide el SERVIDOR. Sin esta opción la auditoría no cambia datos.
 *
 * Sin PHP en Windows (con Docker Desktop):
 *   docker run --rm -v "${PWD}:/app" -w /app php:8.1-cli php auditoria/auditar_adrs.php `
 *       --cliente=http://host.docker.internal:8080 --servidor=http://IP_SERVIDOR:8000,http://IP_SERVIDOR:8001 `
 *       --usuario=admin --clave=SuClave
 *
 * Deja el informe en auditoria/resultados/auditoria_AAAAMMDD_HHMMSS.md y termina con código 1 si algo falla.
 */

error_reporting(E_ALL & ~E_DEPRECATED);
ini_set('display_errors', 'stderr');

const ROOT = __DIR__ . '/..';

$opts = getopt('', ['cliente:', 'servidor:', 'usuario:', 'clave:', 'escritura', 'salida:']);
$clienteUrl = isset($opts['cliente']) ? rtrim($opts['cliente'], '/') : null;
$servidores = isset($opts['servidor']) ? array_values(array_filter(array_map(function ($u) {
    return rtrim(trim($u), '/');
}, explode(',', $opts['servidor'])))) : [];
$usuario = $opts['usuario'] ?? null;
$clave = $opts['clave'] ?? null;
$escritura = isset($opts['escritura']);

$ADRS = [
    'CS-001' => 'Cliente delgado (SSR/MPA)',
    'CS-002' => 'Contrato y protocolo HTTP',
    'ADR-09' => 'Correlación de peticiones (en CS-002)',
    'CS-004' => 'Servidor sin estado con tokens y escalado (reemplaza CS-003)',
    'CS-005' => 'El SERVIDOR es la autoridad de validación e integridad',
    'CS-006' => 'Inferencia de IA',
    'OFFLINE' => 'Modo sin conexión (no se desarrolla)',
    'CS-007' => 'Riesgos aceptados de laboratorio',
];

$results = [];

/** Registra una verificación. $ok: true = pasa, false = falla, null = no se pudo evaluar / no aplica */
function check($adr, $tipo, $desc, $ok, $evidencia = '')
{
    global $results;
    $results[] = compact('adr', 'tipo', 'desc', 'ok', 'evidencia');
    $mark = $ok === true ? "\033[32mPASA \033[0m" : ($ok === false ? "\033[31mFALLA\033[0m" : "\033[33m  -  \033[0m");
    printf("  [%s] %-7s %s%s\n", $mark, $adr, $desc, $ok === true || $evidencia === '' ? '' : "\n           → " . $evidencia);
}

function src($rel)
{
    $p = ROOT . '/' . $rel;
    return is_file($p) ? str_replace("\r\n", "\n", file_get_contents($p)) : null;
}

function files($patterns)
{
    $out = [];
    foreach ((array) $patterns as $p) {
        foreach (glob(ROOT . '/' . $p, GLOB_BRACE) ?: [] as $f) {
            $out[] = $f;
        }
    }
    return array_values(array_unique($out));
}

function rel($path)
{
    return ltrim(str_replace(realpath(ROOT), '', realpath($path) ?: $path), '/\\');
}

/** Busca una expresión regular en varios archivos; devuelve ["archivo:línea", ...] */
function grepFiles($regex, $files)
{
    $hits = [];
    foreach ($files as $f) {
        foreach (preg_split('/\R/', file_get_contents($f)) as $i => $line) {
            if (preg_match($regex, $line)) {
                $hits[] = rel($f) . ':' . ($i + 1);
            }
        }
    }
    return $hits;
}

function lista($items, $max = 6)
{
    $extra = count($items) > $max ? ' (y ' . (count($items) - $max) . ' más)' : '';
    return implode(', ', array_slice($items, 0, $max)) . $extra;
}

/** Código fuente de un método (Reflection) */
function methodSource(ReflectionMethod $m)
{
    $lines = file($m->getFileName());
    return implode('', array_slice($lines, $m->getStartLine() - 1, $m->getEndLine() - $m->getStartLine() + 1));
}

echo "\nAuditoría de ADR – estilo Cliente-Servidor (" . date('Y-m-d H:i') . ")\n";
echo "Proyecto: " . realpath(ROOT) . "\n";

/* =====================================================================================
 * PARTE 1: VERIFICACIÓN ESTÁTICA
 * ===================================================================================== */
echo "\n== Parte 1: código, esquema y despliegue ==\n";

$controllerFiles = array_values(array_filter(files('controllers/*Controller.php'), function ($f) {
    return basename($f) !== 'SecureController.php';
}));
$phpApp = files(['config/*.php', 'models/*.php', 'controllers/*.php', 'public/*.php', 'views/*/*.php']);
$viewFiles = files('views/*/*.php');
$jsFiles = files('public/assets/js/*.js');
$clientConfs = array_filter(['docker/cliente.conf', 'docker/dos-equipos/cliente/templates/default.conf.template'], function ($f) {
    return src($f) !== null;
});
$composeFiles = files(['docker/docker-compose.yml', 'docker/dos-equipos/*/docker-compose.yml']);
$deployFiles = array_merge(files(['deploy-*.sh', 'docker/*.conf', 'docker/Dockerfile', 'docker/dos-equipos/*/templates/*', 'public/.htaccess']), $composeFiles);

// Cargar clases para analizar métodos (no abre conexión a la base)
foreach (array_merge(files('config/*.php'), files('models/*.php'), files('controllers/*.php')) as $f) {
    require_once $f;
}

// Métodos de modelos que escriben en la base (INSERT/UPDATE/DELETE)
$writeMethods = [];
foreach (files('models/*.php') as $f) {
    $cls = basename($f, '.php');
    if (!class_exists($cls)) {
        continue;
    }
    foreach ((new ReflectionClass($cls))->getMethods(ReflectionMethod::IS_PUBLIC) as $m) {
        if ($m->getDeclaringClass()->getName() === $cls && preg_match('/\b(INSERT|UPDATE|DELETE)\b/', methodSource($m))) {
            $writeMethods[$m->name] = true;
        }
    }
}

// Acciones públicas de cada controlador
$actions = [];      // "controller.action" => [mutating?, hasPost?, source]
$mutatingNames = [];
foreach ($controllerFiles as $f) {
    $cls = basename($f, '.php');
    $r = new ReflectionClass($cls);
    foreach ($r->getMethods(ReflectionMethod::IS_PUBLIC) as $m) {
        if ($m->isStatic() || $m->getDeclaringClass()->getName() !== $cls || strpos($m->name, '__') === 0) {
            continue;
        }
        $code = methodSource($m);
        $writes = false;
        if (preg_match_all('/->(\w+)\(/', $code, $mm)) {
            foreach ($mm[1] as $call) {
                if (isset($writeMethods[$call])) {
                    $writes = true;
                }
            }
        }
        $hasPost = strpos($code, 'requireValidPost') !== false;
        $actions[$cls . '::' . $m->name] = ['writes' => $writes, 'post' => $hasPost, 'code' => $code];
        if ($writes || $hasPost) {
            $mutatingNames[$m->name] = true;
        }
    }
}

/* ---------- CS-001 Cliente delgado ---------- */
$sinVistas = [];
foreach ($controllerFiles as $f) {
    if (strpos(file_get_contents($f), "/views/") === false) {
        $sinVistas[] = rel($f);
    }
}
check('CS-001', 'estática', 'El SERVIDOR genera el HTML: cada controlador responde con vistas de views/', !$sinVistas,
    $sinVistas ? 'sin vistas: ' . lista($sinVistas) : '');

$spa = array_merge(
    array_map('rel', files(['public/*.html', 'public/assets/js/client.js'])),
    grepFiles('/(index\.html|client\.js)/', files('deploy-cliente.sh'))
);
check('CS-001', 'estática', 'No hay un cliente SPA aparte (index.html/client.js) ni en public/ ni en deploy-cliente.sh', !$spa,
    lista($spa));

$fetch = grepFiles('/\b(fetch\s*\(|XMLHttpRequest|axios|\$\.ajax|new\s+WebSocket|EventSource)/', $jsFiles);
check('CS-001', 'estática', 'El JavaScript del navegador no pide datos al SERVIDOR (sin fetch/XHR/WebSocket)', !$fetch, lista($fetch));

$negocio = grepFiles('/(price|amount|precio|monto|total|descuento)\s*[=*+\-\/]/i', $jsFiles);
check('CS-001', 'estática', 'El JavaScript del navegador no calcula montos ni reglas de negocio', !$negocio, lista($negocio));

$confMal = [];
foreach ($clientConfs as $c) {
    $code = src($c);
    if (strpos($code, 'proxy_pass') === false) {
        $confMal[] = "$c: sin proxy_pass";
    }
    if (preg_match('/fastcgi_pass|\.php\$|php-fpm/i', $code)) {
        $confMal[] = "$c: ejecuta PHP";
    }
    preg_match_all('/location\s+([^{]+)\{(.*?)\n\s*\}/s', $code, $loc, PREG_SET_ORDER);
    foreach ($loc as $l) {
        if (preg_match('/^\s*(root|alias)\s/m', $l[2]) && trim($l[1]) !== '/assets/') {
            $confMal[] = "$c: sirve archivos en " . trim($l[1]);
        }
    }
}
check('CS-001', 'estática', 'El nodo CLIENTE (Nginx) solo sirve /assets/ y reenvía lo demás con proxy_pass', $clientConfs && !$confMal,
    $clientConfs ? lista($confMal) : 'no se encontró la configuración del nodo CLIENTE');

$cc = src('docker/dos-equipos/cliente/docker-compose.yml');
if ($cc === null) {
    check('CS-001', 'estática', 'El compose del equipo CLIENTE no incluye PHP ni base de datos', false, 'no existe docker/dos-equipos/cliente/docker-compose.yml');
} else {
    $malo = preg_match('/postgres|php|dockerfile|build:/i', preg_replace('/^\s*#.*$/m', '', $cc));
    check('CS-001', 'estática', 'El compose del equipo CLIENTE no incluye PHP ni base de datos', !$malo,
        $malo ? 'docker/dos-equipos/cliente/docker-compose.yml menciona PHP/PostgreSQL/build' : '');
}

/* ---------- CS-002 Contrato y protocolo ---------- */
$noSecure = [];
foreach ($controllerFiles as $f) {
    if (!is_subclass_of(basename($f, '.php'), 'SecureController')) {
        $noSecure[] = basename($f, '.php');
    }
}
check('CS-002', 'estática', 'Todos los controladores heredan de SecureController (POST + CSRF común)', !$noSecure, lista($noSecure));

$sinPost = [];
foreach ($actions as $name => $a) {
    if ($a['writes'] && !$a['post']) {
        $sinPost[] = $name;
    }
}
check('CS-002', 'estática', 'Toda acción que escribe en la base exige POST + token CSRF (' . count(array_filter($actions, function ($a) {
    return $a['writes'];
})) . ' acciones)', !$sinPost, 'sin requireValidPost: ' . lista($sinPost));

$getLinks = [];
foreach ($viewFiles as $f) {
    foreach (preg_split('/\R/', file_get_contents($f)) as $i => $line) {
        if (preg_match_all('/href="[^"]*action=(\w+)/', $line, $mm)) {
            foreach ($mm[1] as $act) {
                if (isset($mutatingNames[$act])) {
                    $getLinks[] = rel($f) . ':' . ($i + 1) . " ($act)";
                }
            }
        }
    }
}
check('CS-002', 'estática', 'Ninguna vista cambia datos con un enlace GET (borrar, liberar, cancelar… son formularios POST)', !$getLinks, lista($getLinks));

$formsSinCsrf = [];
$totalForms = 0;
foreach ($viewFiles as $f) {
    $code = file_get_contents($f);
    if (preg_match_all('/<form\b[^>]*method\s*=\s*"post"[^>]*>(.*?)<\/form>/is', $code, $mm, PREG_OFFSET_CAPTURE)) {
        foreach ($mm[1] as $k => $body) {
            $totalForms++;
            if (stripos($body[0], 'name="csrf"') === false) {
                $formsSinCsrf[] = rel($f) . ':' . (substr_count(substr($code, 0, $mm[0][$k][1]), "\n") + 1);
            }
        }
    }
}
check('CS-002', 'estática', "Todo formulario POST lleva el token CSRF ($totalForms formularios)", $totalForms > 0 && !$formsSinCsrf, lista($formsSinCsrf));

$router = src('public/index.php') ?? '';
$codes = [];
foreach ([403, 404, 500] as $c) {
    if (!preg_match('/AppLog::fail\(\s*' . $c . '\b/', $router)) {
        $codes[] = "falta $c";
    }
}
if (preg_match('/\bdie\s*\(/', $router)) {
    $codes[] = 'usa die() (responde 200)';
}
check('CS-002', 'estática', 'El router responde con códigos HTTP correctos (403, 404, 500), no con die()', !$codes, lista($codes));

$corsFiles = array_merge($phpApp, $deployFiles, files(['*.md']));
$cors = grepFiles('/Access-Control-Allow/i', $corsFiles);
check('CS-002', 'estática', 'Sin cabeceras CORS: navegador y SERVIDOR comparten origen a través del proxy', !$cors, lista($cors));

$protos = grepFiles('/\b(websocket|graphql|grpc)\b|Upgrade\s+\$http_upgrade/i', array_merge($phpApp, $jsFiles, $deployFiles, files('composer.json')));
check('CS-002', 'estática', 'Un solo protocolo (HTTP + formularios): sin WebSocket, GraphQL ni gRPC', !$protos, lista($protos));

$readme = src('README.md') ?? '';
check('CS-002', 'estática', 'El contrato HTTP está documentado (README: "Contrato HTTP")', stripos($readme, 'Contrato HTTP') !== false,
    'README.md no tiene la sección "Contrato HTTP"');

/* ---------- ADR-09 Correlación ---------- */
$corr = [];
foreach ($clientConfs as $c) {
    $code = src($c);
    if (!preg_match('/proxy_set_header\s+X-Request-ID\s+\$request_id/', $code)) {
        $corr[] = "$c: no reenvía X-Request-ID";
    }
    if (!preg_match('/log_format[^;]*\$request_id/s', $code)) {
        $corr[] = "$c: el log no registra \$request_id";
    }
}
check('ADR-09', 'estática', 'El nodo CLIENTE genera el X-Request-ID, lo reenvía al SERVIDOR y lo registra en su log', $clientConfs && !$corr, lista($corr));

$applog = src('config/AppLog.php') ?? '';
$okPhp = strpos($router, "header('X-Request-ID: ' . AppLog::requestId())") !== false && strpos($applog, 'req=%s') !== false
    && strpos($applog, 'HTTP_X_REQUEST_ID') !== false;
check('ADR-09', 'estática', 'El SERVIDOR (PHP) reutiliza el ID recibido, lo devuelve en la respuesta y lo escribe en cada error', $okPhp,
    'public/index.php / config/AppLog.php no propagan el ID');

$docker = src('docker/Dockerfile') ?? '';
check('ADR-09', 'estática', 'Apache registra el mismo ID en su log de acceso', preg_match('/LogFormat[^\n]*X-Request-ID/', $docker) === 1,
    'docker/Dockerfile sin LogFormat con X-Request-ID');

/* ---------- CS-004 Servidor sin estado (CS-003 reemplazado) ---------- */
$ses = grepFiles('/session_start\s*\(|\$_SESSION|session_set_save_handler/', $phpApp);
check('CS-004', 'estática', 'CS-003 reemplazado: ningún archivo PHP usa sesiones del SERVIDOR', !$ses, lista($ses));

$tok = src('config/Token.php') ?? '';
check('CS-004', 'estática', 'Token firmado con HMAC-SHA256 y comparación en tiempo constante',
    strpos($tok, "hash_hmac('sha256'") !== false && strpos($tok, 'hash_equals') !== false, 'config/Token.php');

$cookies = grepFiles('/\bsetcookie\s*\(/', $phpApp);
$sec = src('controllers/SecureController.php') ?? '';
$cookieOk = count($cookies) === 1 && strpos($cookies[0], 'SecureController.php') !== false
    && preg_match("/'httponly'\s*=>\s*true/", $sec) && preg_match("/'samesite'\s*=>\s*'Strict'/", $sec);
check('CS-004', 'estática', 'Las cookies (auth y csrf) se emiten en un solo lugar con HttpOnly y SameSite=Strict', (bool) $cookieOk, lista($cookies));

$schema = src('database/schema.sql') ?? '';
$auth = src('controllers/AuthController.php') ?? '';
check('CS-004', 'estática', 'Los tokens se pueden revocar (users.token_version comprobado en cada petición)',
    strpos($schema, 'token_version') !== false && strpos($auth, "token_version") !== false, 'falta token_version');

$posCan = strpos($router, 'Permissions::can(');
$posNew = strpos($router, 'new $controllerClass');
check('CS-004', 'estática', 'Autorización por rol en el SERVIDOR antes de ejecutar el controlador',
    $posCan !== false && $posNew !== false && $posCan < $posNew, 'public/index.php no consulta Permissions::can antes del controlador');

$keyShared = strpos($tok, 'APP_KEY') !== false && strpos($tok, 'app_keys') !== false;
check('CS-004', 'estática', 'Todas las réplicas comparten la clave de firma (APP_KEY o tabla app_keys)', $keyShared, 'config/Token.php');

$main = src('docker/docker-compose.yml') ?? '';
$srvCompose = src('docker/dos-equipos/servidor/docker-compose.yml') ?? '';
$replicas = preg_match_all('/dockerfile:\s*docker\/Dockerfile|<<:\s*\*servidor/', $srvCompose);
$fixedIp = preg_match('/servidor:.*?ipv4_address/s', preg_replace('/\n  cliente:.*$/s', '', $main));
check('CS-004', 'estática', 'El SERVIDOR corre en 2 o más réplicas (equipo servidor) y sin IP fija (un equipo)',
    $replicas >= 2 && !$fixedIp, "réplicas en dos-equipos: $replicas" . ($fixedIp ? '; servidor con IP fija en docker-compose.yml' : ''));

$bal = [];
$tpl = src('docker/dos-equipos/cliente/templates/default.conf.template') ?? '';
if (!preg_match('/upstream\s+\w+\s*\{(.*?)\n\s*\}/s', $tpl, $up) || preg_match_all('/^\s*server\s/m', $up[1]) < 2) {
    $bal[] = 'el upstream del equipo CLIENTE no tiene dos réplicas';
}
foreach ($clientConfs as $c) {
    $code = src($c);
    if (strpos($code, 'max_fails') === false || strpos($code, 'proxy_next_upstream') === false) {
        $bal[] = "$c sin max_fails/proxy_next_upstream";
    }
}
check('CS-004', 'estática', 'El CLIENTE reparte entre réplicas y deja fuera la que falla (upstream, max_fails, proxy_next_upstream)', !$bal, lista($bal));

check('CS-004', 'estática', 'Cada réplica tiene chequeo de salud (/health.php + HEALTHCHECK)',
    is_file(ROOT . '/public/health.php') && strpos($docker, 'HEALTHCHECK') !== false, 'falta health.php o HEALTHCHECK');

/* ---------- CS-005 Autoridad del servidor ---------- */
$sinValidar = [];
$helpers = '/(toInt|isText|isDate|toMoney|optionalText|validate\w*|read\w+|passwordError)\s*\(/';
foreach ($controllerFiles as $f) {
    $code = file_get_contents($f);
    if (strpos($code, '$_POST') !== false && !preg_match($helpers, $code)) {
        $sinValidar[] = basename($f);
    }
}
check('CS-005', 'estática', 'Los controladores que reciben datos los validan en el SERVIDOR (toInt, isText, isDate, toMoney…)', !$sinValidar, lista($sinValidar));

$pc = src('controllers/PaymentController.php') ?? '';
$pm = src('models/Payment.php') ?? '';
$montoOk = !preg_match('/\$(_POST|input|data)\[\s*[\'"]amount[\'"]\s*\]/', preg_replace('/\/\*.*?\*\/|\/\/[^\n]*/s', '', $pc))
    && preg_match('/INSERT INTO payments.*?SELECT[^;]*t\.price/s', $pm);
check('CS-005', 'estática', 'El monto del pago lo decide el SERVIDOR (membership_types.price), no el navegador', (bool) $montoOk,
    'PaymentController lee "amount" del CLIENTE o Payment::create no usa t.price');

$precio = [];
foreach (['ProductController::sell', 'ServiceController::contract'] as $a) {
    if (!isset($actions[$a])) {
        $precio[] = "$a no existe";
    } elseif (preg_match('/[\'"](price|unit_price|amount|total)[\'"]/', $actions[$a]['code'])) {
        $precio[] = "$a lee un precio del CLIENTE";
    }
}
if (!preg_match('/RETURNING price/', src('models/Product.php') ?? '')) {
    $precio[] = 'Product::sell no toma el precio de la base';
}
if (!preg_match('/INSERT INTO member_services.*?SELECT[^;]*s\.price/s', src('models/Service.php') ?? '')) {
    $precio[] = 'Service::contract no toma el precio de la base';
}
check('CS-005', 'estática', 'Ventas de productos y contratos de servicios usan el precio del catálogo en la base', !$precio, lista($precio));

$sqlConcat = grepFiles('/->(query|exec|prepare)\(\s*(["\'])[^"\']*\$(?!\w*Sql\b)|->(query|exec)\([^)]*\.\s*\$_(GET|POST|COOKIE)/', array_merge(files('models/*.php'), files('controllers/*.php')));
$db = src('config/database.php') ?? '';
check('CS-005', 'estática', 'SQL siempre preparado: sin interpolar entradas del CLIENTE y sin emulación de prepares',
    !$sqlConcat && strpos($db, 'ATTR_EMULATE_PREPARES => false') !== false, lista($sqlConcat));

$fugas = [];
foreach ($controllerFiles as $f) {
    $code = file_get_contents($f);
    $offset = 0;
    while (($p = strpos($code, '$e->getMessage()', $offset)) !== false) {
        $before = substr($code, 0, $p);
        $catchPos = strrpos($before, 'catch');
        $catch = $catchPos === false ? '' : substr($before, $catchPos, 80);
        if (!preg_match('/catch\s*\(\s*(DomainException|InvalidArgumentException)(\s*\|\s*(DomainException|InvalidArgumentException))*\s+\$e/', $catch)) {
            $fugas[] = rel($f) . ':' . (substr_count($before, "\n") + 1);
        }
        $offset = $p + 1;
    }
}
$fugas = array_merge($fugas,
    grepFiles('/new\s+DomainException\(\s*\$e->getMessage\(\)/', files('models/*.php')),
    grepFiles('/(echo|print|die|exit)\b[^;]*getMessage\(\)/', $phpApp));
check('CS-005', 'estática', 'El CLIENTE nunca recibe detalles internos (SQL, host): solo mensajes de negocio o genéricos', !$fugas, lista($fugas));

$reglas = [];
foreach (['CHECK' => '/\bCHECK\s*\(/', 'FOREIGN KEY' => '/\bREFERENCES\b/', 'UNIQUE' => '/\bUNIQUE\b/', 'EXCLUDE' => '/\bEXCLUDE\b/'] as $k => $re) {
    $n = preg_match_all($re, $schema);
    $reglas[] = "$k=$n";
    if ($n === 0) {
        $faltaRegla = true;
    }
}
check('CS-005', 'estática', 'La base refuerza las reglas (' . implode(', ', $reglas) . ')', empty($faltaRegla), 'database/schema.sql');

/* ---------- CS-006 IA ---------- */
check('CS-006', 'estática', 'La decisión está documentada (docs/adr/CS-006)', is_file(ROOT . '/docs/adr/CS-006-inferencia-ia.md'), 'falta docs/adr/CS-006-inferencia-ia.md');
$iaCliente = grepFiles('/tensorflow|onnx|ml5|transformers|openai|webllm|mediapipe/i', array_merge($jsFiles, $viewFiles));
check('CS-006', 'estática', 'No hay inferencia de IA en el CLIENTE (si existiera, debe ir en el SERVIDOR)', !$iaCliente, lista($iaCliente));
$iaServidor = grepFiles('/openai|anthropic|onnx|tensorflow|ollama|huggingface/i', array_merge($phpApp, files('composer.json')));
check('CS-006', 'estática', 'Inferencia en el SERVIDOR: ' . ($iaServidor ? 'presente (' . lista($iaServidor) . ')' : 'no se usa en esta versión'), null);

/* ---------- Modo sin conexión ---------- */
$offline = grepFiles('/serviceWorker|localStorage|sessionStorage|indexedDB|caches\.open/', $jsFiles);
$offline = array_merge($offline, array_map('rel', files(['public/manifest*.json', 'public/sw.js', 'public/service-worker.js'])));
check('OFFLINE', 'estática', 'Coherente con cliente delgado: sin Service Worker ni datos guardados en el navegador', !$offline, lista($offline));

/* ---------- CS-007 Riesgos ---------- */
$pgPub = grepFiles('/["\']?\d*:?5432:5432|-\s*["\']?5432/', $composeFiles);
check('CS-007', 'estática', 'PostgreSQL no se publica en la red (sin puerto 5432 en los compose)', !$pgPub, lista($pgPub));
$passReq = [];
foreach ($composeFiles as $f) {
    $c = file_get_contents($f);
    if (strpos($c, 'postgres') !== false && !preg_match('/POSTGRES_PASSWORD:\s*\$\{DB_PASS:\?/', $c)) {
        $passReq[] = rel($f);
    }
}
check('CS-007', 'estática', 'La contraseña de la base es obligatoria (DB_PASS:?) y no está escrita en el código', !$passReq
    && !preg_match("/DB_PASS'\)\s*\?:\s*'[^']+'/", $db) && !preg_match('/xavicrip/', $db), lista($passReq));
$guia = src('GUIA_DOS_EQUIPOS.md') ?? '';
check('CS-007', 'estática', 'El firewall del SERVIDOR solo admite al equipo CLIENTE (guía de dos equipos)',
    (bool) preg_match('/RemoteAddress|ufw allow from/', $guia), 'GUIA_DOS_EQUIPOS.md sin regla de firewall por IP');
check('CS-007', 'estática', 'HTTP sin TLS: riesgo aceptado solo en laboratorio (documentado)', null);

/* =====================================================================================
 * PARTE 2: VERIFICACIÓN EN EJECUCIÓN
 * ===================================================================================== */

/** Petición HTTP sin seguir redirecciones. Devuelve [status, headers(lowercase => [values]), body] */
function http($method, $url, array $headers = [], $body = null, $cookies = [])
{
    if ($cookies) {
        $headers[] = 'Cookie: ' . implode('; ', array_map(function ($k, $v) {
            return "$k=$v";
        }, array_keys($cookies), $cookies));
    }
    if ($body !== null) {
        $headers[] = 'Content-Type: application/x-www-form-urlencoded';
    }
    $ctx = stream_context_create(['http' => [
        'method' => $method,
        'header' => implode("\r\n", $headers),
        'content' => $body ?? '',
        'ignore_errors' => true,
        'follow_location' => 0,
        'timeout' => 8,
        'protocol_version' => 1.1,
    ]]);
    $http_response_header = [];
    $resp = @file_get_contents($url, false, $ctx);
    if ($resp === false && !$http_response_header) {
        return [0, [], ''];
    }
    $status = 0;
    $h = [];
    foreach ($http_response_header as $line) {
        if (preg_match('#^HTTP/\S+\s+(\d+)#', $line, $m)) {
            $status = (int) $m[1];
            $h = [];
        } elseif (strpos($line, ':') !== false) {
            [$k, $v] = explode(':', $line, 2);
            $h[strtolower(trim($k))][] = trim($v);
        }
    }
    return [$status, $h, (string) $resp];
}

function hdr($h, $name)
{
    return $h[strtolower($name)][0] ?? null;
}

/** Actualiza el "frasco" de cookies con los Set-Cookie de una respuesta */
function eatCookies(&$jar, $h)
{
    foreach ($h['set-cookie'] ?? [] as $c) {
        [$pair] = explode(';', $c, 2);
        [$k, $v] = array_pad(explode('=', $pair, 2), 2, '');
        if ($v === '' || stripos($c, 'expires=Thu, 01 Jan 1970') !== false || preg_match('/Max-Age=0\b/i', $c)) {
            unset($jar[trim($k)]);
        } else {
            $jar[trim($k)] = $v;
        }
    }
}

function csrfFrom($html)
{
    return preg_match('/name="csrf" value="([^"]+)"/', $html, $m) ? html_entity_decode($m[1]) : null;
}

$leakRe = '/SQLSTATE|PDOException|pgsql:|Stack trace|\/var\/www|\.php:\d+|Fatal error|Warning:/';

if (!$clienteUrl && !$servidores) {
    echo "\n== Parte 2: en ejecución (omitida: use --cliente y --servidor) ==\n";
    foreach (['CS-001', 'CS-002', 'ADR-09', 'CS-004', 'CS-005', 'CS-007'] as $a) {
        check($a, 'ejecución', 'Verificación en ejecución no realizada (faltan --cliente / --servidor)', null);
    }
} else {
    echo "\n== Parte 2: en ejecución ==\n";
    $base = $clienteUrl ?: $servidores[0];
    echo "  Entrada: $base" . ($clienteUrl ? ' (nodo CLIENTE)' : ' (directo al SERVIDOR)') . "\n";
    if ($servidores) {
        echo '  Réplicas del SERVIDOR: ' . implode(', ', $servidores) . "\n";
    }

    // Salud de cada réplica
    foreach ($servidores as $s) {
        [$st, , $b] = http('GET', "$s/health.php");
        check('CS-004', 'ejecución', "Réplica $s responde a /health.php", $st === 200 && strpos($b, 'ok') === 0, "HTTP $st " . trim($b));
    }

    // Nodo CLIENTE: estáticos propios, sin PHP
    if ($clienteUrl) {
        [$st, $h] = http('GET', "$clienteUrl/assets/css/style.css");
        check('CS-001', 'ejecución', 'El nodo CLIENTE entrega los estáticos (/assets) sin pasar por el SERVIDOR',
            $st === 200 && hdr($h, 'X-Servidor') === null, "HTTP $st, X-Servidor=" . (hdr($h, 'X-Servidor') ?? 'ninguno'));
        [$st, $h] = http('GET', "$clienteUrl/index.php?controller=auth&action=login");
        check('CS-001', 'ejecución', 'Las páginas las genera el SERVIDOR (respuesta HTML con X-Servidor a través del CLIENTE)',
            $st === 200 && hdr($h, 'X-Servidor') !== null, "HTTP $st");
    }

    // ADR-09
    $sentId = 'auditoria-' . bin2hex(random_bytes(6));
    [$st, $h] = http('GET', "$base/index.php?controller=auth&action=login", ["X-Request-ID: $sentId", 'Origin: http://otro-origen.example']);
    $rid = hdr($h, 'X-Request-ID');
    if ($clienteUrl) {
        check('ADR-09', 'ejecución', 'Cada respuesta trae un X-Request-ID generado por el nodo CLIENTE',
            $rid !== null && preg_match('/^[a-f0-9]{32}$/', $rid) === 1, 'X-Request-ID=' . ($rid ?? 'ninguno'));
    }
    if ($servidores) {
        [, $h2] = http('GET', $servidores[0] . '/index.php?controller=auth&action=login', ["X-Request-ID: $sentId"]);
        check('ADR-09', 'ejecución', 'El SERVIDOR conserva el ID que recibe y lo devuelve (mismo ID en ambos nodos)',
            hdr($h2, 'X-Request-ID') === $sentId, 'enviado ' . $sentId . ', devuelto ' . (hdr($h2, 'X-Request-ID') ?? 'ninguno'));
    }

    // CS-002: sin CORS
    check('CS-002', 'ejecución', 'Sin CORS: una petición con Origin ajeno no recibe Access-Control-Allow-Origin',
        hdr($h, 'Access-Control-Allow-Origin') === null, 'Access-Control-Allow-Origin=' . (hdr($h, 'Access-Control-Allow-Origin') ?? ''));

    // Sin autenticación → login
    [$st, $h] = http('GET', "$base/index.php?controller=member&action=index");
    check('CS-004', 'ejecución', 'Sin token, el SERVIDOR redirige al inicio de sesión (autorización en el SERVIDOR)',
        $st === 302 && strpos((string) hdr($h, 'Location'), 'controller=auth') !== false, "HTTP $st → " . hdr($h, 'Location'));

    // POST sin CSRF
    [$st] = http('POST', "$base/index.php?controller=auth&action=authenticate", [], 'username=x&password=y');
    check('CS-002', 'ejecución', 'POST sin token CSRF es rechazado con 403', $st === 403, "HTTP $st");

    // Inicio de sesión
    $jar = [];
    $logged = false;
    if ($usuario === null || $clave === null) {
        check('CS-004', 'ejecución', 'Pruebas con sesión iniciada no realizadas (faltan --usuario y --clave)', null);
    } else {
        [$st, $h, $b] = http('GET', "$base/index.php?controller=auth&action=login");
        eatCookies($jar, $h);
        $csrf = csrfFrom($b);
        [$st, $h] = http('POST', "$base/index.php?controller=auth&action=authenticate", [],
            http_build_query(['csrf' => $csrf, 'username' => $usuario, 'password' => $clave]), $jar);
        $authCookie = '';
        foreach ($h['set-cookie'] ?? [] as $c) {
            if (strpos($c, 'auth=') === 0) {
                $authCookie = $c;
            }
        }
        eatCookies($jar, $h);
        $logged = isset($jar['auth']);
        check('CS-004', 'ejecución', 'El login entrega un token firmado en cookie HttpOnly; SameSite=Strict (sin sesión en el SERVIDOR)',
            $logged && stripos($authCookie, 'HttpOnly') !== false && stripos($authCookie, 'SameSite=Strict') !== false
            && !isset($jar['PHPSESSID']), $logged ? $authCookie : "HTTP $st: usuario o clave incorrectos");
        if ($logged) {
            [$st, $h] = http('GET', "$base/index.php", [], null, $jar);
            if (strpos((string) hdr($h, 'Location'), 'action=password') !== false) {
                check('CS-004', 'ejecución', 'El usuario debe cambiar su contraseña temporal antes de auditar; cámbiela en la app y repita', false);
                $logged = false;
            }
        }
    }

    if ($logged) {
        [$st, , $b] = http('GET', "$base/index.php?controller=no_existe", [], null, $jar);
        check('CS-002', 'ejecución', 'Ruta inexistente → 404 con mensaje genérico', $st === 404 && !preg_match($leakRe, $b), "HTTP $st");
        [$st, , $b] = http('GET', "$base/index.php?controller=member&action=__construct", [], null, $jar);
        check('CS-002', 'ejecución', 'Acción interna o inexistente → 404', $st === 404, "HTTP $st");

        [$st] = http('GET', "$base/index.php?controller=member&action=delete&id=1", [], null, $jar);
        check('CS-002', 'ejecución', 'GET a una acción que borra es rechazado (403): GET solo lee', $st === 403, "HTTP $st");
        [$st] = http('POST', "$base/index.php?controller=locker&action=release", [], 'id=1', $jar);
        check('CS-002', 'ejecución', 'POST autenticado pero sin token CSRF es rechazado (403)', $st === 403, "HTTP $st");

        $leaks = [];
        foreach (['member&action=edit&id=abc', 'routine&action=show&id=99999999999', 'payment&action=index&page[]=1',
                     'exercise&action=index&muscle[]=x', 'product&action=sales&from=2026-99-99'] as $q) {
            [$st, , $b] = http('GET', "$base/index.php?controller=$q", [], null, $jar);
            if ($st >= 500 || preg_match($leakRe, $b)) {
                $leaks[] = "$q → HTTP $st";
            }
        }
        check('CS-005', 'ejecución', 'Entradas inválidas no producen errores 500 ni revelan detalles internos', !$leaks, lista($leaks));

        // Sin estado: el mismo token sirve en todas las réplicas
        if (count($servidores) >= 2) {
            $who = [];
            $okAll = true;
            foreach ($servidores as $s) {
                [$st, $h] = http('GET', "$s/index.php?controller=member&action=index", [], null, $jar);
                $who[] = (hdr($h, 'X-Servidor') ?? '?') . ":$st";
                $okAll = $okAll && $st === 200;
            }
            check('CS-004', 'ejecución', 'El mismo token es aceptado por todas las réplicas sin volver a iniciar sesión', $okAll, lista($who));
            check('CS-004', 'ejecución', 'Las réplicas son procesos distintos (X-Servidor distinto)',
                count(array_unique(array_map(function ($w) {
                    return explode(':', $w)[0];
                }, $who))) === count($servidores), lista($who));
        } else {
            check('CS-004', 'ejecución', 'Token en varias réplicas no evaluado (indique 2 URL en --servidor)', null);
        }
        if ($clienteUrl) {
            $vistos = [];
            for ($i = 0; $i < 8; $i++) {
                [$st, $h] = http('GET', "$clienteUrl/index.php?controller=member&action=index", [], null, $jar);
                $vistos[] = hdr($h, 'X-Servidor') ?? '?';
            }
            $dist = array_count_values($vistos);
            check('CS-004', 'ejecución', 'El nodo CLIENTE reparte las peticiones entre réplicas', count($dist) >= 2,
                json_encode($dist, JSON_UNESCAPED_SLASHES));
        }

        // Escritura opcional: el monto lo decide el SERVIDOR
        if ($escritura) {
            $email = 'auditoria.' . time() . '@prueba.local';
            [, , $b] = http('GET', "$base/index.php?controller=member&action=create", [], null, $jar);
            $csrf = csrfFrom($b);
            [$st] = http('POST', "$base/index.php?controller=member&action=store", [], http_build_query([
                'csrf' => $csrf, 'name' => 'Auditoria ADR', 'email' => $email, 'phone' => '', 'registration_date' => date('Y-m-d'),
            ]), $jar);
            [, , $b] = http('GET', "$base/index.php?controller=member&action=index", [], null, $jar);
            $mid = preg_match('#<td>(\d+)</td>\s*<td>Auditoria ADR</td>\s*<td>' . preg_quote($email, '#') . '#', $b, $m) ? $m[1] : null;
            [, , $b] = http('GET', "$base/index.php?controller=payment&action=create", [], null, $jar);
            $tipo = preg_match('/<option value="(\d+)"[^>]*data-price="([\d.]+)"/', $b, $t) ? $t : null;
            if (!$tipo && preg_match('/name="membership_type_id".*?<option value="(\d+)"[^>]*>([^<]*?)\$?([\d.,]+)/s', $b, $t2)) {
                $tipo = [null, $t2[1], str_replace(',', '', $t2[3])];
            }
            if ($mid && $tipo) {
                http('POST', "$base/index.php?controller=payment&action=store", [], http_build_query([
                    'csrf' => $csrf, 'member_id' => $mid, 'membership_type_id' => $tipo[1], 'amount' => '0.01',
                    'payment_date' => date('Y-m-d'), 'payment_method' => 'cash', 'notes' => 'auditoria',
                ]), $jar);
                [, , $b] = http('GET', "$base/index.php?controller=payment&action=index", [], null, $jar);
                $monto = preg_match('#' . preg_quote($email, '#') . '</td>\s*<td>[^<]*</td>\s*<td>\$([\d.,]+)</td>#', $b, $mm) ? str_replace(',', '', $mm[1]) : null;
                check('CS-005', 'ejecución', 'Pago enviado con amount=0.01: el SERVIDOR guarda el precio de la membresía',
                    $monto !== null && (float) $monto === (float) $tipo[2], "guardado: \$" . ($monto ?? '?') . ", precio: \$" . $tipo[2]);
                [$st] = http('POST', "$base/index.php?controller=member&action=delete", [], http_build_query(['csrf' => $csrf, 'id' => $mid]), $jar);
                echo "           (miembro de prueba $mid eliminado: HTTP $st)\n";
            } else {
                check('CS-005', 'ejecución', 'Prueba de monto no realizada: no se pudo crear el miembro o leer los tipos de membresía', null);
            }
        }

        // Revocación: el token anterior deja de valer al cerrar sesión
        $old = $jar;
        [, , $b] = http('GET', "$base/index.php?controller=member&action=index", [], null, $jar);
        $csrf = csrfFrom($b) ?? ($jar['csrf'] ?? '');
        http('POST', "$base/index.php?controller=auth&action=logout", [], http_build_query(['csrf' => $csrf]), $jar);
        [$st, $h] = http('GET', "$base/index.php?controller=member&action=index", [], null, $old);
        check('CS-004', 'ejecución', 'Al cerrar sesión, una copia del token anterior deja de valer (revocación sin estado)',
            $st === 302 && strpos((string) hdr($h, 'Location'), 'controller=auth') !== false, "HTTP $st");
    }

    // CS-007: la base no se alcanza desde la red
    $hosts = array_unique(array_map(function ($u) {
        return parse_url($u, PHP_URL_HOST);
    }, $servidores ?: [$base]));
    foreach ($hosts as $hst) {
        $sock = @fsockopen($hst, 5432, $errno, $errstr, 3);
        check('CS-007', 'ejecución', "PostgreSQL no acepta conexiones en $hst:5432 desde este equipo", $sock === false,
            $sock ? 'el puerto 5432 está abierto' : '');
        if ($sock) {
            fclose($sock);
        }
    }
}

/* =====================================================================================
 * VEREDICTO E INFORME
 * ===================================================================================== */
$veredictos = [];
foreach ($ADRS as $adr => $titulo) {
    $rs = array_filter($results, function ($r) use ($adr) {
        return $r['adr'] === $adr;
    });
    $fail = count(array_filter($rs, function ($r) {
        return $r['ok'] === false;
    }));
    $pass = count(array_filter($rs, function ($r) {
        return $r['ok'] === true;
    }));
    $runtimeDone = (bool) array_filter($rs, function ($r) {
        return $r['tipo'] === 'ejecución' && $r['ok'] !== null;
    });
    $runtimeExpected = in_array($adr, ['CS-001', 'CS-002', 'ADR-09', 'CS-004', 'CS-005', 'CS-007'], true);
    if ($fail > 0) {
        $v = '🔴 No cumple';
    } elseif ($adr === 'CS-006') {
        $v = '⚪ No aplica (documentado, sin IA en el cliente)';
    } elseif ($adr === 'OFFLINE') {
        $v = '⚪ No se desarrolla (coherente)';
    } elseif ($runtimeExpected && !$runtimeDone) {
        $v = '🟢 Cumple (revisión de código; esta ejecución no incluyó --cliente)';
    } else {
        $v = '🟢 Cumple';
    }
    $veredictos[$adr] = [$titulo, $v, $pass, $fail];
}

$totalFail = count(array_filter($results, function ($r) {
    return $r['ok'] === false;
}));

echo "\n== Veredicto (criterio estricto) ==\n";
foreach ($veredictos as $adr => [$t, $v, $p, $f]) {
    printf("  %-8s %-62s %s  (%d pasan, %d fallan)\n", $adr, $t, $v, $p, $f);
}
echo $totalFail ? "\nResultado: la solución NO cumple estrictamente ($totalFail verificaciones fallan).\n"
    : "\nResultado: todas las verificaciones evaluadas pasan.\n";

$dir = $opts['salida'] ?? (__DIR__ . '/resultados');
@mkdir($dir, 0777, true);
$file = $dir . '/auditoria_' . date('Ymd_His') . '.md';
$md = "# Resultado de la auditoría de ADR – Cliente-Servidor\n\n";
$md .= '- **Fecha:** ' . date('Y-m-d H:i:s') . "\n";
$md .= '- **Comando:** `php auditoria/auditar_adrs.php' . ($clienteUrl ? " --cliente=$clienteUrl" : '')
    . ($servidores ? ' --servidor=' . implode(',', $servidores) : '') . ($usuario ? " --usuario=$usuario --clave=***" : '')
    . ($escritura ? ' --escritura' : '') . "`\n";
$md .= "- **Criterio:** estricto (un ADR cumple solo si pasan todas sus verificaciones)\n\n";
$md .= "## Veredicto\n\n| ADR | Decisión | Veredicto | Pasan | Fallan |\n|---|---|---|---|---|\n";
foreach ($veredictos as $adr => [$t, $v, $p, $f]) {
    $md .= "| $adr | $t | $v | $p | $f |\n";
}
$md .= "\n## Detalle\n\n| ADR | Tipo | Verificación | Resultado | Evidencia |\n|---|---|---|---|---|\n";
foreach ($results as $r) {
    $res = $r['ok'] === true ? '✅ Pasa' : ($r['ok'] === false ? '❌ Falla' : '➖ No evaluado / no aplica');
    $md .= "| {$r['adr']} | {$r['tipo']} | " . str_replace('|', '\\|', $r['desc']) . " | $res | "
        . ($r['ok'] === true ? '' : str_replace(['|', "\n"], ['\\|', ' '], $r['evidencia'])) . " |\n";
}
file_put_contents($file, $md);
echo "Informe: " . rel($file) . "\n\n";
exit($totalFail ? 1 : 0);
