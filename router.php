<?php
/**
 * Router para PHP built-in web server
 * Uso: php -S 0.0.0.0:8080 -t . router.php
 *
 * SEGURIDAD (Sprint 31): un archivo estático servido por `return false` NO pasa
 * por PHP, así que se salta TODA la cadena de guards (sesión, tunnel_guard,
 * licencia). El `.htaccess` que protege data/ solo aplica bajo Apache; `php -S`
 * lo ignora. Por eso bloqueamos aquí, antes de servir estáticos, los directorios
 * runtime y los archivos sensibles (la BD, los respaldos, logs, etc.). De lo
 * contrario `GET /data/proyecto.sqlite` por el túnel bajaría la BD completa.
 */

require_once __DIR__ . '/includes/nx_paths.php';
ini_set('error_log', pos_error_log_path());

require_once __DIR__ . '/includes/router_guard.php';

$uri  = (string) urldecode((string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH));
$norm = '/' . ltrim(str_replace('\\', '/', $uri), '/');
$low  = strtolower($norm);

/** Rechaza con 403 y corta. */
$deny = static function (): void {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo '403 Forbidden';
    exit;
};

// Traversal: ninguna URL legítima trae "..".
if (strpos($norm, '..') !== false || nx_router_path_bloqueada($uri)) {
    $deny();
}

// Directorios runtime / sensibles. Nunca como estáticos.
foreach (['/data/', '/respaldo/', '/backups/', '/tmp/'] as $dir) {
    if (strpos($low, $dir) === 0) {
        $deny();
    }
}

// Extensiones sensibles en cualquier ruta (BD, dumps, logs, marcadores, locks).
if (preg_match('/\.(sqlite(-journal|-wal|-shm)?|db|sql|log|ini|lock|stamp|htaccess|portable|bak)$/i', $low)) {
    $deny();
}

// Dotfiles y dot-directories (.git/, .env, .portable, etc.). Cualquier SEGMENTO
// que empiece con '.', no solo el basename: si no, /.git/config (basename
// "config") se serviría y filtraría el repo entero.
foreach (explode('/', $low) as $seg) {
    if ($seg !== '' && $seg[0] === '.') {
        $deny();
    }
}

$php_entrypoints = ['/index.php', '/dashboard.php', '/mobile_dashboard.php', '/logout.php'];
$php_servible = in_array($low, $php_entrypoints, true)
    || strpos($low, '/pages/') === 0
    || strpos($low, '/contabilidad/pages/') === 0
    || strpos($low, '/asistente/pages/') === 0;
if (substr($low, -4) === '.php' && !$php_servible) {
    $deny();
}

// Servir archivos estáticos directamente si existen (ya filtrados arriba).
$docroot = realpath(__DIR__);
$target  = realpath(__DIR__ . $uri);
if ($uri !== '/' && $docroot !== false && $target !== false
    && strpos($target, $docroot . DIRECTORY_SEPARATOR) === 0
    && is_file($target)) {
    if (substr($low, -4) !== '.php' && !nx_router_estatico_servible($low)) {
        $deny();
    }
    return false;  // Dejar que el servidor built-in sirva el archivo
}

// Página de inicio → index.php
if ($uri === '/' || $uri === '') {
    require __DIR__ . '/index.php';
    exit;
}

// Para cualquier ruta que no sea un archivo existente, 404
http_response_code(404);
echo '<h1>404 Not Found</h1>';
