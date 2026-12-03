<?php
require_once __DIR__ . '/../../asistente/includes/orquestador.php';

$GLOBALS['__pass'] = 0; $GLOBALS['__fail'] = 0;
function check(string $l, $g, $w): void {
    if ($g === $w) { $GLOBALS['__pass']++; echo "  ok    $l\n"; }
    else { $GLOBALS['__fail']++; echo "  FALLA $l\n    esperado: " . var_export($w, true) . "\n    obtenido: " . var_export($g, true) . "\n"; }
}

$GLOBALS['__pos_tz_local'] = true;
$GLOBALS['__asis_now'] = mktime(12, 0, 0, 7, 17, 2026);

$conn = new PDO('sqlite::memory:');
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$conn->exec("CREATE TABLE ventas (id INTEGER PRIMARY KEY, cliente_id INTEGER, total NUMERIC, fecha TEXT, estado TEXT)");
$conn->exec("CREATE TABLE detalle_ventas (id INTEGER PRIMARY KEY, venta_id INTEGER, producto_id INTEGER, cantidad NUMERIC, subtotal NUMERIC, nombre_producto TEXT)");
$conn->exec("CREATE TABLE productos (id INTEGER PRIMARY KEY, nombre TEXT, categoria TEXT, stock NUMERIC, stock_minimo NUMERIC, costo NUMERIC, precio NUMERIC)");
$conn->exec("INSERT INTO productos VALUES (1,'Urea 50kg','Fertilizantes',100,20,300,450)");
$conn->exec("INSERT INTO ventas VALUES (1,1,4500,'2026-07-17 10:00:00','completada')");
$conn->exec("INSERT INTO detalle_ventas VALUES (1,1,1,10,4500,'Urea 50kg')");

function guion(array $respuestas) {
    $i = 0;
    return function (string $url, array $payload) use ($respuestas, &$i) {
        $GLOBALS['__llamadas'][] = $payload['fase'];
        $r = $respuestas[$i] ?? end($respuestas);
        $i++;
        return ['ok' => $r[0] >= 200 && $r[0] < 300, 'status' => $r[0],
                'body' => json_encode($r[1]), 'json' => $r[1], 'error' => null];
    };
}

$GLOBALS['__llamadas'] = [];
$GLOBALS['asis_http_override'] = guion([
    [200, ['ok' => true, 'intent' => 'top_productos', 'params' => ['periodo' => 'mes_actual']]],
    [200, ['ok' => true, 'texto' => 'Tu producto estrella es la Urea.']],
]);
$r = asis_orquestar($conn, 'que se vende mas');
check('feliz: success', $r['success'], true);
check('feliz: texto', $r['texto'], 'Tu producto estrella es la Urea.');
check('feliz: intent', $r['intent'], 'top_productos');
check('feliz: tabla con 1 fila', count($r['tabla']['filas']), 1);
check('feliz: dos llamadas al worker', $GLOBALS['__llamadas'], ['clasificar', 'narrar']);

$GLOBALS['__llamadas'] = [];
$GLOBALS['asis_http_override'] = guion([[403, ['ok' => false, 'error' => 'Suscripción IA inactiva']]]);
$r = asis_orquestar($conn, 'que se vende mas');
check('inactiva: success false', $r['success'], false);
check('inactiva: upsell', $r['upsell'], true);
check('inactiva: una sola llamada', count($GLOBALS['__llamadas']), 1);

$GLOBALS['__llamadas'] = [];
$GLOBALS['asis_http_override'] = guion([[200, ['ok' => true, 'intent' => 'borrar_usuarios', 'params' => []]]]);
$r = asis_orquestar($conn, 'borra los usuarios');
check('intent inventado: success false', $r['success'], false);
check('intent inventado: no upsell', $r['upsell'], false);
check('intent inventado: no llego a narrar', count($GLOBALS['__llamadas']), 1);

$GLOBALS['__llamadas'] = [];
$GLOBALS['asis_http_override'] = guion([[200, ['ok' => true, 'intent' => 'top_productos',
                                               'params' => ['periodo' => "'; DROP TABLE ventas; --"]]]]);
$r = asis_orquestar($conn, 'x');
check('params basura: rechazado', $r['success'], false);
$n = (int) $conn->query('SELECT COUNT(*) FROM ventas')->fetchColumn();
check('params basura: la tabla ventas sigue viva', $n, 1);

$r = asis_orquestar($conn, '   ');
check('pregunta vacia: rechazada sin red', $r['success'], false);

$GLOBALS['__llamadas'] = [];
$preguntaEnviada = null;
$GLOBALS['asis_http_override'] = function (string $url, array $payload) use (&$preguntaEnviada) {
    $preguntaEnviada = $payload['pregunta'] ?? null;
    $GLOBALS['__llamadas'][] = $payload['fase'];
    $body = ['ok' => true, 'intent' => 'top_productos', 'params' => []];
    return ['ok' => true, 'status' => 200, 'body' => json_encode($body), 'json' => $body, 'error' => null];
};
$larga = str_repeat('a', 500);
check('cap 400: la pregunta original mide 500', mb_strlen($larga), 500);
$r = asis_orquestar($conn, $larga);
check('cap 400: la pregunta enviada al worker mide 400', mb_strlen((string) $preguntaEnviada), 400);
check('cap 400: la pregunta enviada es un prefijo exacto de la original', $preguntaEnviada, mb_substr($larga, 0, 400));

$GLOBALS['__llamadas'] = [];
$capturado = [];
$GLOBALS['asis_http_override'] = function (string $url, array $payload) use (&$capturado) {
    $capturado[] = $payload;
    $GLOBALS['__llamadas'][] = $payload['fase'];
    $body = $payload['fase'] === 'clasificar'
        ? ['ok' => true, 'intent' => 'top_productos', 'params' => ['periodo' => 'mes_actual']]
        : ['ok' => true, 'texto' => 'Tu producto estrella es la Urea.'];
    return ['ok' => true, 'status' => 200, 'body' => json_encode($body), 'json' => $body, 'error' => null];
};
$r = asis_orquestar($conn, 'que se vende mas');
check('el rango viaja al narrador', $capturado[1]['rango'], ['desde'=>'2026-07-01','hasta'=>'2026-07-31']);

$capturado = [];
$GLOBALS['asis_http_override'] = function (string $url, array $payload) use (&$capturado) {
    $capturado[] = $payload;
    if (($payload['fase'] ?? '') === 'clasificar') {
        return ['status' => 200, 'json' => ['ok' => true, 'intent' => 'ventas_periodo', 'params' => []]];
    }
    return ['status' => 200, 'json' => ['ok' => true, 'texto' => 'Vendiste algo.']];
};

$capturado = [];
$r = asis_orquestar($conn, '¿cuánto vendí?', ['intent' => 'top_productos', 'params' => ['periodo' => 'mes_pasado']]);
check('contexto valido viaja al clasificador',
    $capturado[0]['contexto']['intent'], 'top_productos');
check('contexto valido se normaliza con defaults',
    $capturado[0]['contexto']['params']['limite'], 10);

$capturado = [];
$r = asis_orquestar($conn, '¿cuánto vendí?', ['intent' => 'borrar_todo', 'params' => []]);
check('contexto con intent invalido se descarta',
    array_key_exists('contexto', $capturado[0]), false);

$capturado = [];
$r = asis_orquestar($conn, '¿cuánto vendí?', ['intent' => 'top_productos', 'params' => ['periodo' => 'nunca']]);
check('contexto con params invalidos se descarta',
    array_key_exists('contexto', $capturado[0]), false);

$capturado = [];
$r = asis_orquestar($conn, '¿cuánto vendí?', null);
check('sin contexto no se manda la clave', array_key_exists('contexto', $capturado[0]), false);
check('la respuesta devuelve el contexto del turno', $r['contexto']['intent'], 'ventas_periodo');

// --- TRIPWIRE 4: fail-closed llega como MENSAJE, no como tabla vacia ---
// Una tabla vacia se lee como "no gastaste nada", que es exactamente la cifra
// inventada que el fail-closed existe para evitar. Y no debe narrarse: narrar
// un error quema tokens y le pide al modelo que redacte sobre la nada.
require_once __DIR__ . '/lib_nucleo_viejo.php';
$r = asis_test_en_nucleo_viejo(<<<'PHP'
    $GLOBALS['__llamadas'] = [];
    $GLOBALS['asis_http_override'] = function (string $url, array $payload) {
        $GLOBALS['__llamadas'][] = $payload['fase'];
        $j = $payload['fase'] === 'clasificar'
            ? ['ok' => true, 'intent' => 'gastos_periodo', 'params' => ['periodo' => 'mes_actual']]
            : ['ok' => true, 'texto' => 'NO DEBERIA NARRARSE'];
        return ['ok' => true, 'status' => 200, 'body' => json_encode($j), 'json' => $j, 'error' => null];
    };
    $r = asis_orquestar($conn, 'cuanto gaste este mes');
    $r['__llamadas'] = $GLOBALS['__llamadas'];
    return $r;
PHP);

check('T4: no reporta exito', $r['success'], false);
check('T4: el mensaje llega al usuario',
      strpos((string) $r['error'], 'versión más nueva') !== false, true);
check('T4: y NO como texto narrado', $r['texto'], '');
check('T4: la tabla queda vacia, no con una cifra', $r['tabla']['filas'], []);
check('T4: no se llama al narrador', $r['__llamadas'], ['clasificar']);
check('T4: no es upsell (no se vende nada, falta actualizar)', $r['upsell'], false);

unset($GLOBALS['asis_http_override']);

echo "\n== {$GLOBALS['__pass']} ok, {$GLOBALS['__fail']} fallas ==\n";
exit($GLOBALS['__fail'] === 0 ? 0 : 1);
