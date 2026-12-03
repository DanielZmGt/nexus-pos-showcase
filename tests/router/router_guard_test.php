<?php
require_once __DIR__ . '/../../includes/router_guard.php';

$fails = 0;
function check(bool $c, string $m): void {
    global $fails;
    if (!$c) { $fails++; fwrite(STDERR, "FAIL: $m\n"); } else { echo "ok: $m\n"; }
}

echo "== rutas legitimas se sirven ==\n";
foreach ([
    '/css/app.css',
    '/js/pos.js',
    '/assets/logo.png',
    '/pages/pos.php',
    '/index.php',
    '/webfonts/fa-solid-900.woff2',
    '/favicon.ico',
] as $ruta) {
    check(nx_router_path_bloqueada($ruta) === false, "permite $ruta");
}

echo "== NTFS Alternate Data Stream ==\n";
foreach ([
    '/includes/db.php::$DATA',
    '/includes/venta_proceso.php::$DATA',
    '/data/proyecto.sqlite::$DATA',
    '/index.php:$I30:$INDEX_ALLOCATION',
] as $ruta) {
    check(nx_router_path_bloqueada($ruta) === true, "bloquea ADS $ruta");
}

echo "== Windows recorta punto y espacio finales ==\n";
foreach ([
    '/includes/db.php.',
    '/includes/db.php ',
    '/includes/functions.php. ',
    '/includes/impuestos.php ',
] as $ruta) {
    check(nx_router_path_bloqueada($ruta) === true, "bloquea sufijo recortable $ruta");
}

echo "== traversal ==\n";
foreach ([
    '/../includes/db.php',
    '/pages/../../includes/db.php',
] as $ruta) {
    check(nx_router_path_bloqueada($ruta) === true, "bloquea traversal $ruta");
}

echo "== backslash normalizado (Windows separa con '\\') ==\n";
check(nx_router_path_bloqueada('\\includes\\db.php::$DATA') === true, 'bloquea ADS con backslash');
check(nx_router_path_bloqueada('/includes\\..\\includes\\db.php') === true, 'bloquea traversal con backslash');

echo "== no rompe nombres validos con punto interior ==\n";
check(nx_router_path_bloqueada('/js/chart.min.js') === false, 'permite chart.min.js');
check(nx_router_path_bloqueada('/assets/logo.2x.png') === false, 'permite logo.2x.png');

echo ($fails === 0) ? "\nPASS\n" : "\nFAILED ($fails)\n";
exit($fails === 0 ? 0 : 1);
