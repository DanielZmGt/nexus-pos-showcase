<?php
require_once __DIR__ . '/../../asistente/includes/intents.php';

$GLOBALS['__pass'] = 0; $GLOBALS['__fail'] = 0;
function check(string $l, $g, $w): void {
    if ($g === $w) { $GLOBALS['__pass']++; echo "  ok    $l\n"; }
    else { $GLOBALS['__fail']++; echo "  FALLA $l\n    esperado: " . var_export($w, true) . "\n    obtenido: " . var_export($g, true) . "\n"; }
}

check('21 intents en el catalogo', count(ASIS_INTENTS), 21);
foreach (ASIS_INTENTS as $k => $spec) {
    check("intent '$k': la funcion existe", function_exists($spec['fn']), true);
    check("intent '$k': tiene descripcion", $spec['descripcion'] !== '', true);
}

$r = asis_validar('borrar_todo', []);
check('intent fuera del catalogo se rechaza', $r['ok'], false);

$r = asis_validar('top_productos', []);
check('defaults: ok', $r['ok'], true);
check('defaults: orden', $r['params']['orden'], 'mas');
check('defaults: periodo', $r['params']['periodo'], 'mes_actual');
check('defaults: limite', $r['params']['limite'], 10);
check('defaults: dia_semana null', $r['params']['dia_semana'], null);

$r = asis_validar('top_productos', ['orden' => 'DROP TABLE']);
check('orden fuera del enum se rechaza', $r['ok'], false);
$r = asis_validar('top_productos', ['periodo' => 'trimestre']);
check('periodo fuera del enum se rechaza', $r['ok'], false);
$r = asis_validar('top_productos', ['dia_semana' => 'viernes']);
check('dia valido pasa', $r['params']['dia_semana'], 'viernes');
$r = asis_validar('top_productos', ['dia_semana' => 'lunev']);
check('dia invalido se rechaza', $r['ok'], false);

$r = asis_validar('top_productos', ['limite' => 5000]);
check('limite arriba del max se rechaza', $r['ok'], false);
$r = asis_validar('top_productos', ['limite' => 0]);
check('limite abajo del min se rechaza', $r['ok'], false);
$r = asis_validar('top_productos', ['limite' => '25']);
check('limite numerico como string se castea', $r['params']['limite'], 25);

$r = asis_validar('top_productos', ['tabla' => 'usuarios']);
check('param fuera del allowlist se rechaza', $r['ok'], false);
$r = asis_validar('valor_inventario', ['periodo' => 'hoy']);
check('param no declarado por ESE intent se rechaza', $r['ok'], false);

$r = asis_validar('top_productos', ['categoria' => str_repeat('x', 200)]);
check('texto arriba del max se rechaza', $r['ok'], false);
$r = asis_validar('top_productos', ['categoria' => 'Fertilizantes']);
check('texto valido pasa', $r['params']['categoria'], 'Fertilizantes');

$r = asis_validar('ventas_periodo', ['comparar_anterior' => true]);
check('bool true', $r['params']['comparar_anterior'], true);
$r = asis_validar('ventas_periodo', ['comparar_anterior' => 'si']);
check('bool no booleano se rechaza', $r['ok'], false);

$r = asis_validar('ventas_periodo', ['rango' => ['desde' => '2026-07-01', 'hasta' => '2026-07-15']]);
check('rango valido pasa y se normaliza', $r['params']['rango'],
    ['desde' => '2026-07-01', 'hasta' => '2026-07-15']);
$r = asis_validar('ventas_periodo', ['rango' => ['desde' => '2026-07-20', 'hasta' => '2026-07-01']]);
check('rango invertido se rechaza', $r['ok'], false);
$r = asis_validar('ventas_periodo', ['rango' => ['desde' => '2020-01-01', 'hasta' => '2026-07-01']]);
check('rango de mas de un anio se rechaza', $r['ok'], false);
check('el error de rango largo lo explica', strpos($r['error'], 'un año') !== false, true);
$r = asis_validar('ventas_periodo', ['rango' => 'julio']);
check('rango que no es objeto se rechaza', $r['ok'], false);
$r = asis_validar('ventas_periodo', []);
check('rango default es null', $r['params']['rango'], null);

$GLOBALS['__asis_now'] = mktime(12, 0, 0, 7, 17, 2026);
$r = asis_validar('ventas_periodo', ['rango' => ['desde' => '2030-01-01', 'hasta' => '2030-01-05']]);
check('rango en el futuro se rechaza', $r['ok'], false);
$r = asis_validar('ventas_periodo', ['rango' => ['desde' => '2026-07-01', 'hasta' => '2026-12-31']]);
check('rango que termina en el futuro se rechaza', $r['ok'], false);
$r = asis_validar('ventas_periodo', ['rango' => ['desde' => '2026-07-01', 'hasta' => '2026-07-17']]);
check('rango que termina hoy pasa', $r['ok'], true);
$r = asis_validar('ventas_periodo', ['rango' => ['desde' => '2020-01-01', 'hasta' => '2026-07-01']]);
check('el mensaje del rango largo sigue hablando de un año', strpos($r['error'], 'un año') !== false, true);
$r = asis_validar('ventas_periodo', ['rango' => ['desde' => '2030-01-01', 'hasta' => '2030-01-05']]);
check('el mensaje del futuro es distinto al del rango largo', strpos($r['error'], 'un año') !== false, false);
unset($GLOBALS['__asis_now']);

$conn = new PDO('sqlite::memory:');
$cat = asis_catalogo_para_llm($conn);
check('catalogo para LLM: 21 entradas', count($cat), 21);
$json = json_encode($cat);
check('catalogo no menciona SELECT', stripos($json, 'select') === false, true);
check('catalogo no menciona detalle_ventas', stripos($json, 'detalle_ventas') === false, true);
check('catalogo trae key y descripcion', isset($cat[0]['key'], $cat[0]['descripcion'], $cat[0]['params']), true);
check('catalogo: params de valor_inventario serializa como objeto', strpos($json, '"key":"valor_inventario","descripcion":"' . ASIS_INTENTS['valor_inventario']['descripcion'] . '","params":{}') !== false, true);
$por_key = [];
foreach ($cat as $e) { $por_key[$e['key']] = $e; }
check('el catalogo describe el formato del rango',
    $por_key['ventas_periodo']['params']->rango, ['formato' => 'YYYY-MM-DD', 'campos' => ['desde', 'hasta']]);

$r = asis_validar(null, []);
check('intent null no lanza y se rechaza', $r['ok'], false);
$r = asis_validar([], []);
check('intent array no lanza y se rechaza', $r['ok'], false);
$r = asis_validar(new stdClass(), []);
check('intent objeto no lanza y se rechaza', $r['ok'], false);
$r = asis_validar(123, []);
check('intent int no lanza y se rechaza', $r['ok'], false);
$r = asis_validar('', []);
check('intent string vacio no lanza y se rechaza', $r['ok'], false);

echo "\n== {$GLOBALS['__pass']} ok, {$GLOBALS['__fail']} fallas ==\n";
exit($GLOBALS['__fail'] === 0 ? 0 : 1);
