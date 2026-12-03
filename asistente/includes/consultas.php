<?php

require_once __DIR__ . '/periodos.php';
require_once __DIR__ . '/../../includes/corte_calc.php';
require_once __DIR__ . '/../../includes/caja_sesiones.php';
require_once __DIR__ . '/../../includes/saldos.php';

$__asis_rentabilidad = __DIR__ . '/../../includes/rentabilidad.php';
if (is_file($__asis_rentabilidad)) {
    require_once $__asis_rentabilidad;
}
unset($__asis_rentabilidad);

// Define nx_inv_filtro_valuable() y no arranca la base (inventario_ledger.php sí). Núcleo sin él: se omite.
$__asis_tipos = __DIR__ . '/../../includes/inventario_tipos.php';
if (is_file($__asis_tipos)) {
    require_once $__asis_tipos;
}
unset($__asis_tipos);

if (!defined('LOG_BRAND_PREFIX')) {
    define('LOG_BRAND_PREFIX', '[Nexus]');
}

function asis_driver(PDO $conn): string
{
    try {
        return (string) $conn->getAttribute(PDO::ATTR_DRIVER_NAME);
    } catch (Throwable $e) {
        return 'sqlite';
    }
}

function asis_filas(PDOStatement $st): array
{
    return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

/**
 * Comodines del LIKE, con `!` como caracter de escape.
 *
 * Ninguna forma con barra invertida es portable entre los dos motores: con comillas simples
 * SQLite muere ("ESCAPE expression must be a single character") y MySQL muere con la otra.
 * Sin escapar, un `%` o un `_` que el comerciante teclee dejan de ser texto y pasan a ser
 * patron: buscar "100%" devolveria todo producto que empiece con 100, sin error y sin log.
 *
 * Vive aca y no se toma del nucleo a proposito: el addon viaja en paquete firmado sobre
 * nucleos de cualquier version, y el escapador y su clausula `ESCAPE '!'` tienen que viajar
 * juntos — la mitad que falte deja de encontrar lo que el usuario escribio.
 */
function asis_like_escapar(string $v): string
{
    return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $v);
}

/**
 * Si esta base ya tiene `detalle_compra.costo_desconocido`.
 *
 * La columna la repone `ensure_schema_*`, que llega con el POSUpdate.exe, mientras este addon
 * llega por su propio canal firmado: nombrarla en un SELECT sobre una base que no la tiene es
 * fatal para el request entero, no una lectura vacia. Se elige entre DOS sentencias literales,
 * sin armar la lista de columnas en una variable, porque el ratchet del bootstrap mide la
 * columna dentro del literal.
 *
 * Cache llaveada por el OBJETO de conexion (WeakMap, no spl_object_id): PHP recicla el id de
 * un objeto destruido, asi que la segunda conexion del proceso recibiria el veredicto de la
 * primera — latente con una sola conexion viva, real en tests, CLIs y el espejo de multicaja.
 */
function asis_detalle_marca_disponible(PDO $conn): bool
{
    static $cache = null;
    $cache ??= new WeakMap();
    if (isset($cache[$conn])) {
        return $cache[$conn];
    }
    if (function_exists('db_has_column')) {
        try {
            $cache[$conn] = (bool) db_has_column($conn, 'detalle_compra', 'costo_desconocido');
            return $cache[$conn];
        } catch (Exception $e) {
            error_log(LOG_BRAND_PREFIX . ' asistente: db_has_column fallo sobre detalle_compra.costo_desconocido: ' . $e->getMessage());
        }
    }
    try {
        $conn->query('SELECT costo_desconocido FROM detalle_compra LIMIT 1')->fetchAll();
        $cache[$conn] = true;
    } catch (Exception $e) {
        $cache[$conn] = false;
    }
    return $cache[$conn];
}

function asis_q_top_productos(PDO $conn, array $p): array
{
    $w = asis_ventana($p);
    [$ini, $fin] = $w['sql'];
    $args = [$ini, $fin];
    $where = "v.estado = 'completada' AND v.fecha BETWEEN ? AND ?";

    if (!empty($p['dia_semana'])) {
        $idx = asis_dia_indice((string) $p['dia_semana']);
        if ($idx !== null) {
            $where .= ' AND ' . asis_frag_dia_semana(asis_driver($conn), 'v.fecha') . ' = ?';
            $args[] = $idx;
        }
    }
    if (!empty($p['categoria'])) {
        $where .= ' AND pr.categoria = ?';
        $args[] = (string) $p['categoria'];
    }

    $dir = ($p['orden'] ?? 'mas') === 'menos' ? 'ASC' : 'DESC';
    $col = ($p['metrica'] ?? 'unidades') === 'importe' ? 'importe' : 'unidades';
    $lim = (int) $p['limite'];

    $sql = "SELECT COALESCE(pr.nombre, dv.nombre_producto) AS producto,
                   SUM(dv.cantidad) AS unidades,
                   SUM(dv.subtotal) AS importe
              FROM detalle_ventas dv
              JOIN ventas v      ON v.id = dv.venta_id
              LEFT JOIN productos pr ON pr.id = dv.producto_id
             WHERE {$where}
             GROUP BY producto
             ORDER BY {$col} {$dir}
             LIMIT {$lim}";

    $st = $conn->prepare($sql);
    $st->execute($args);
    $filas = asis_filas($st);
    foreach ($filas as &$f) {
        $f['unidades'] = round((float) $f['unidades'], 3);
        $f['importe']  = round((float) $f['importe'], 2);
    }
    unset($f);
    return ['columnas' => ['producto', 'unidades', 'importe'], 'filas' => $filas,
            'rango' => ['desde' => $w['desde'], 'hasta' => $w['hasta']]];
}

function asis_q_ventas_periodo(PDO $conn, array $p): array
{
    $bloque = static function (PDO $conn, string $ini, string $fin, string $etiqueta): array {
        $st = $conn->prepare("SELECT COUNT(*) AS num_ventas,
                                     COALESCE(SUM(total), 0) AS total_vendido
                                FROM ventas
                               WHERE estado = 'completada' AND fecha BETWEEN ? AND ?");
        $st->execute([$ini, $fin]);
        $row = $st->fetch(PDO::FETCH_ASSOC) ?: ['num_ventas' => 0, 'total_vendido' => 0];
        $n = (int) $row['num_ventas'];
        return [
            'periodo'         => $etiqueta,
            'num_ventas'      => $n,
            'total_vendido'   => round((float) $row['total_vendido'], 2),
            'ticket_promedio' => $n > 0 ? round((float) $row['total_vendido'] / $n, 2) : 0.0,
        ];
    };

    $w = asis_ventana($p);
    [$ini, $fin] = $w['sql'];
    $filas = [$bloque($conn, $ini, $fin, 'actual')];

    if (!empty($p['comparar_anterior'])) {
        $prev = asis_ventana_anterior($p);
        if ($prev !== null) {
            $filas[] = $bloque($conn, $prev['sql'][0], $prev['sql'][1], 'anterior');
        }
    }

    return ['columnas' => ['periodo', 'num_ventas', 'total_vendido', 'ticket_promedio'], 'filas' => $filas,
            'rango' => ['desde' => $w['desde'], 'hasta' => $w['hasta']]];
}

function asis_q_stock_bajo(PDO $conn, array $p): array
{
    $lim = (int) $p['limite'];
    $st = $conn->prepare("SELECT nombre AS producto, stock, stock_minimo
                            FROM productos
                           WHERE stock <= COALESCE(stock_minimo, 0)
                           ORDER BY (COALESCE(stock_minimo, 0) - stock) DESC
                           LIMIT {$lim}");
    $st->execute();
    return ['columnas' => ['producto', 'stock', 'stock_minimo'], 'filas' => asis_filas($st)];
}

/** Tope de filas para listas pensadas para exportarse completas (negativos): el mismo del export. */
require_once __DIR__ . '/exportable.php';
if (!defined('ASIS_EXPORT_LISTA_MAX')) {
    define('ASIS_EXPORT_LISTA_MAX', ASIS_EXPORT_MAX_FILAS);
}

function asis_q_inventario_negativo(PDO $conn, array $p): array
{
    $lim = (int) $p['limite'];
    // Kits y compuestos no tienen existencia propia: su stock no es un negativo real.
    // Shim: en núcleos anteriores al 2026-08-26 (inventario_tipos.php, 94a638c5) ninguna pantalla
    // excluía kits; se replica eso. El choke-point se carga a nivel de archivo, arriba.
    $valuable = function_exists('nx_inv_filtro_valuable') ? ' AND ' . nx_inv_filtro_valuable() : '';
    // Sin columna de «valor»: el núcleo no valúa existencia negativa (no resta dinero fantasma).
    $st = $conn->prepare("SELECT codigo, nombre AS producto, categoria, stock, costo
                            FROM productos
                           WHERE stock < 0{$valuable}
                           ORDER BY stock ASC, nombre ASC
                           LIMIT {$lim}");
    $st->execute();
    return ['columnas' => ['codigo', 'producto', 'categoria', 'stock', 'costo'], 'filas' => asis_filas($st)];
}

function asis_q_sin_movimiento(PDO $conn, array $p): array
{
    $w = asis_ventana($p);
    [$ini, $fin] = $w['sql'];
    $lim = (int) $p['limite'];
    $st = $conn->prepare("SELECT pr.nombre AS producto, pr.stock, pr.categoria
                            FROM productos pr
                           WHERE NOT EXISTS (
                                 SELECT 1 FROM detalle_ventas dv
                                   JOIN ventas v ON v.id = dv.venta_id
                                  WHERE dv.producto_id = pr.id
                                    AND v.estado = 'completada'
                                    AND v.fecha BETWEEN ? AND ?)
                           ORDER BY pr.stock DESC
                           LIMIT {$lim}");
    $st->execute([$ini, $fin]);
    return ['columnas' => ['producto', 'stock', 'categoria'], 'filas' => asis_filas($st),
            'rango' => ['desde' => $w['desde'], 'hasta' => $w['hasta']]];
}

function asis_q_valor_inventario(PDO $conn, array $p): array
{
    $core = __DIR__ . '/../../includes/inventario_ledger.php';
    if (is_file($core)) {
        require_once $core;
    }
    if (!function_exists('nx_inv_filtro_valuable')) {
        return [
            'error'   => 'nucleo_desactualizado',
            'mensaje' => 'Esta consulta necesita una versión más nueva del punto de venta. '
                       . 'Actualiza el POS y vuelve a preguntarme.',
        ];
    }
    $st = $conn->query("SELECT COALESCE(SUM(stock * COALESCE(costo, 0)), 0)  AS valor_costo,
                               COALESCE(SUM(stock * COALESCE(precio, 0)), 0) AS valor_venta,
                               COUNT(*) AS num_productos
                          FROM productos
                         WHERE " . nx_inv_filtro_valuable());
    $filas = asis_filas($st);
    foreach ($filas as &$f) {
        $f['valor_costo'] = round((float) $f['valor_costo'], 2);
        $f['valor_venta'] = round((float) $f['valor_venta'], 2);
    }
    unset($f);
    return ['columnas' => ['valor_costo', 'valor_venta', 'num_productos'], 'filas' => $filas];
}

function asis_q_mejores_clientes(PDO $conn, array $p): array
{
    $w = asis_ventana($p);
    [$ini, $fin] = $w['sql'];
    $lim = (int) $p['limite'];
    $st = $conn->prepare("SELECT c.nombre AS cliente,
                                 COUNT(v.id) AS num_compras,
                                 SUM(v.total) AS importe
                            FROM ventas v
                            JOIN clientes c ON c.id = v.cliente_id
                           WHERE v.estado = 'completada' AND v.fecha BETWEEN ? AND ?
                           GROUP BY c.id, c.nombre
                           ORDER BY importe DESC
                           LIMIT {$lim}");
    $st->execute([$ini, $fin]);
    $filas = asis_filas($st);
    foreach ($filas as &$f) {
        $f['importe'] = round((float) $f['importe'], 2);
    }
    unset($f);
    return ['columnas' => ['cliente', 'num_compras', 'importe'], 'filas' => $filas,
            'rango' => ['desde' => $w['desde'], 'hasta' => $w['hasta']]];
}

function asis_deuda_clientes_chokepoint(PDO $conn, string $hoy): ?array
{
    $core = __DIR__ . '/../../includes/cxc.php';
    if (is_file($core)) { require_once $core; }
    if (!function_exists('nx_cxc_antiguedad')) {
        return null;
    }
    $filas = [];
    foreach (nx_cxc_antiguedad($conn, null, $hoy) as $r) {
        $filas[] = [
            'cliente'   => (string) $r['cliente'],
            'saldo'     => round((float) $r['saldo'], 2),
            'num_notas' => (int) $r['num_creditos'],
            'vencido'   => ((float) $r['vencido']) > 0.009 ? 1 : 0,
        ];
    }
    return $filas;
}

function asis_deuda_clientes_legacy(PDO $conn): array
{
    $st = $conn->prepare("SELECT c.nombre AS cliente,
                                 SUM(cr.monto_total - cr.monto_pagado) AS saldo,
                                 COUNT(cr.id) AS num_notas
                            FROM creditos cr
                            JOIN clientes c ON c.id = cr.cliente_id
                           WHERE cr.revertida_fecha IS NULL
                           GROUP BY c.id, c.nombre
                          HAVING SUM(cr.monto_total - cr.monto_pagado) > 0.009
                           ORDER BY saldo DESC");
    $st->execute();
    $filas = [];
    foreach (asis_filas($st) as $f) {
        $filas[] = [
            'cliente'   => (string) $f['cliente'],
            'saldo'     => round((float) $f['saldo'], 2),
            'num_notas' => (int) $f['num_notas'],
            'vencido'   => 0,
        ];
    }
    return $filas;
}

function asis_q_quien_debe(PDO $conn, array $p): array
{
    $lim = (int) $p['limite'];
    $hoy = function_exists('fecha_hoy_local') ? fecha_hoy_local('Y-m-d') : date('Y-m-d');
    $filas = asis_deuda_clientes_chokepoint($conn, $hoy);
    if ($filas === null) {
        $filas = asis_deuda_clientes_legacy($conn);
    }
    return ['columnas' => ['cliente', 'saldo', 'num_notas', 'vencido'],
            'filas' => array_slice($filas, 0, max(1, $lim))];
}

function asis_rentabilidad_del_nucleo(): bool
{
    return function_exists('nx_margen_sobre_ventas')
        && function_exists('nx_rentabilidad')
        && function_exists('nx_rent_where_venta')
        && function_exists('devoluciones_netas_periodo')
        && function_exists('nx_devoluciones_netas_por_producto');
}

function asis_nucleo_desactualizado(): array
{
    return [
        'error'   => 'nucleo_desactualizado',
        'mensaje' => 'Esta consulta necesita una versión más nueva del punto de venta. '
                   . 'Actualiza el POS y vuelve a preguntarme.',
    ];
}

function asis_devoluciones_netas(PDO $conn, string $ini, string $fin): array
{
    try {
        return devoluciones_netas_periodo($conn, 'd.fecha BETWEEN ? AND ?', [$ini, $fin]);
    } catch (Throwable $e) {
        error_log(LOG_BRAND_PREFIX . ' asis_devoluciones_netas: ' . $e->getMessage());
        return ['ingreso' => 0.0, 'cogs' => 0.0];
    }
}

function asis_bloque_utilidad(PDO $conn, string $ini, string $fin, string $etiqueta): array
{
    $st = $conn->prepare("SELECT COALESCE(SUM(dv.subtotal), 0) AS ingreso,
                                 COALESCE(SUM(CASE WHEN dv.costo_unitario IS NULL THEN 0
                                                   ELSE dv.cantidad * dv.costo_unitario END), 0) AS costo,
                                 COALESCE(SUM(CASE WHEN dv.costo_unitario IS NULL THEN 1 ELSE 0 END), 0) AS sin_costo
                            FROM detalle_ventas dv
                            JOIN ventas v ON v.id = dv.venta_id
                           WHERE " . nx_rent_where_venta('v') . " AND v.fecha BETWEEN ? AND ?");
    $st->execute([$ini, $fin]);
    $row = $st->fetch(PDO::FETCH_ASSOC) ?: ['ingreso' => 0, 'costo' => 0, 'sin_costo' => 0];

    $r = nx_rentabilidad(
        round((float) $row['ingreso'], 2),
        round((float) $row['costo'], 2),
        asis_devoluciones_netas($conn, $ini, $fin)
    );

    return [
        'periodo'          => $etiqueta,
        'ingreso'          => round($r['ingreso'], 2),
        'costo'            => round($r['costo'], 2),
        'utilidad'         => round($r['utilidad'], 2),
        'margen_pct'       => round($r['margen_sobre_ventas_pct'], 2),
        'lineas_sin_costo' => (int) $row['sin_costo'],
    ];
}

function asis_q_utilidad_periodo(PDO $conn, array $p): array
{
    if (!asis_rentabilidad_del_nucleo()) {
        return asis_nucleo_desactualizado();
    }
    $w = asis_ventana($p);
    $filas = [asis_bloque_utilidad($conn, $w['sql'][0], $w['sql'][1], 'actual')];

    if (!empty($p['comparar_anterior'])) {
        $prev = asis_ventana_anterior($p);
        if ($prev !== null) {
            $filas[] = asis_bloque_utilidad($conn, $prev['sql'][0], $prev['sql'][1], 'anterior');
        }
    }

    return ['columnas' => ['periodo', 'ingreso', 'costo', 'utilidad', 'margen_pct', 'lineas_sin_costo'],
            'filas' => $filas, 'rango' => ['desde' => $w['desde'], 'hasta' => $w['hasta']]];
}

function asis_devoluciones_por_producto(PDO $conn, string $ini, string $fin): array
{
    try {
        return nx_devoluciones_netas_por_producto($conn, 'd.fecha BETWEEN ? AND ?', [$ini, $fin]);
    } catch (Throwable $e) {
        error_log(LOG_BRAND_PREFIX . ' asis_devoluciones_por_producto: ' . $e->getMessage());
        return [];
    }
}

function asis_q_margen_por_producto(PDO $conn, array $p): array
{
    if (!asis_rentabilidad_del_nucleo()) {
        return asis_nucleo_desactualizado();
    }
    $w = asis_ventana($p);
    $args = [$w['sql'][0], $w['sql'][1]];
    $where = nx_rent_where_venta('v') . " AND v.fecha BETWEEN ? AND ?";

    if (!empty($p['categoria'])) {
        $where .= ' AND pr.categoria = ?';
        $args[] = (string) $p['categoria'];
    }
    $lim = (int) $p['limite'];

    $sql = "SELECT COALESCE(pr.nombre, dv.nombre_producto) AS producto,
                   SUM(CASE WHEN dv.costo_unitario IS NOT NULL THEN dv.cantidad ELSE 0 END) AS unidades,
                   SUM(CASE WHEN dv.costo_unitario IS NOT NULL THEN dv.subtotal ELSE 0 END) AS ingreso,
                   SUM(CASE WHEN dv.costo_unitario IS NOT NULL
                            THEN dv.cantidad * dv.costo_unitario ELSE 0 END) AS costo,
                   SUM(CASE WHEN dv.costo_unitario IS NULL THEN 1 ELSE 0 END) AS lineas_sin_costo
              FROM detalle_ventas dv
              JOIN ventas v ON v.id = dv.venta_id
              LEFT JOIN productos pr ON pr.id = dv.producto_id
             WHERE {$where}
             GROUP BY producto
            HAVING SUM(CASE WHEN dv.costo_unitario IS NOT NULL THEN 1 ELSE 0 END) > 0";

    $st = $conn->prepare($sql);
    $st->execute($args);

    $devs = asis_devoluciones_por_producto($conn, $w['sql'][0], $w['sql'][1]);
    $filas = [];
    foreach (asis_filas($st) as $f) {
        $nombre = (string) $f['producto'];
        $dev = $devs[$nombre] ?? [];
        $r = nx_rentabilidad((float) $f['ingreso'], (float) $f['costo'], $dev);
        $filas[] = [
            'producto'         => $nombre,
            'unidades'         => round((float) $f['unidades'] - (float) ($dev['unidades'] ?? 0), 3),
            'ingreso'          => round($r['ingreso'], 2),
            'utilidad'         => round($r['utilidad'], 2),
            'margen_pct'       => round($r['margen_sobre_ventas_pct'], 2),
            'lineas_sin_costo' => (int) $f['lineas_sin_costo'],
        ];
    }
    usort($filas, fn(array $a, array $b) => $b['utilidad'] <=> $a['utilidad']);
    $filas = array_slice($filas, 0, max(1, $lim));

    return ['columnas' => ['producto', 'unidades', 'ingreso', 'utilidad', 'margen_pct', 'lineas_sin_costo'],
            'filas' => $filas, 'rango' => ['desde' => $w['desde'], 'hasta' => $w['hasta']]];
}

function asis_q_gastos_periodo(PDO $conn, array $p): array
{
    $core = __DIR__ . '/../../includes/egresos.php';
    if (is_file($core)) {
        require_once $core;
    }
    if (!function_exists('nx_gastos_operativos_por_categoria')
        || !function_exists('nx_gastos_operativos_periodo')
        || !function_exists('nx_gastos_operativos_detalle')) {
        return [
            'error'   => 'nucleo_desactualizado',
            'mensaje' => 'Esta consulta necesita una versión más nueva del punto de venta. '
                       . 'Actualiza el POS y vuelve a preguntarme.',
        ];
    }

    $w = asis_ventana($p);
    [$ini, $fin] = $w['sql'];
    $whereDate = 'e.fecha BETWEEN ? AND ?';
    $args = [$ini, $fin];
    $agrupar = $p['agrupar'] ?? 'concepto';

    if ($agrupar === 'total') {
        $t = nx_gastos_operativos_periodo($conn, $whereDate, $args);
        $filas = [['concepto' => 'total', 'monto' => round($t['total'], 2),
                   'num_movimientos' => $t['num_movimientos']]];
    } elseif ($agrupar === 'categoria') {
        $filas = [];
        foreach (nx_gastos_operativos_por_categoria($conn, $whereDate, $args) as $c) {
            $filas[] = ['concepto' => $c['categoria'], 'monto' => round($c['monto'], 2),
                        'num_movimientos' => $c['num_movimientos']];
        }
    } else {
        $filas = asis_gastos_por_concepto($conn, $whereDate, $args);
    }

    return ['columnas' => ['concepto', 'monto', 'num_movimientos'],
            'filas' => $filas, 'rango' => ['desde' => $w['desde'], 'hasta' => $w['hasta']]];
}

const ASIS_GASTOS_MAX_CONCEPTOS = 20;

function asis_gastos_por_concepto(PDO $conn, string $whereDate, array $args): array
{
    $acum = [];
    foreach (nx_gastos_operativos_detalle($conn, $whereDate, $args) as $r) {
        $texto = trim(preg_replace('/\s+/u', ' ', (string) ($r['concepto'] ?? '')));
        if ($texto === '') { $texto = '(sin concepto)'; }
        $k = mb_strtolower($texto, 'UTF-8');
        if (!isset($acum[$k])) {
            $acum[$k] = ['concepto' => $texto, 'monto' => 0.0, 'num_movimientos' => 0];
        }
        $acum[$k]['monto'] += (float) ($r['monto'] ?? 0);
        $acum[$k]['num_movimientos']++;
    }
    usort($acum, fn ($a, $b) => $b['monto'] <=> $a['monto']);

    $filas = array_slice($acum, 0, ASIS_GASTOS_MAX_CONCEPTOS);
    $resto = array_slice($acum, ASIS_GASTOS_MAX_CONCEPTOS);
    foreach ($filas as &$f) { $f['monto'] = round($f['monto'], 2); }
    unset($f);
    if ($resto !== []) {
        $filas[] = [
            'concepto' => 'otros ' . count($resto) . ' conceptos',
            'monto' => round(array_sum(array_column($resto, 'monto')), 2),
            'num_movimientos' => array_sum(array_column($resto, 'num_movimientos')),
        ];
    }
    return $filas;
}

function asis_deuda_proveedores_ledger(PDO $conn, string $hoy): ?array
{
    $core = __DIR__ . '/../../includes/pagos_compra.php';
    if (is_file($core)) {
        require_once $core;
    }
    if (!function_exists('nx_cxp_antiguedad') || !function_exists('cuentas_por_pagar_listado')) {
        return null;
    }

    $docs = [];
    foreach (cuentas_por_pagar_listado($conn) as $d) {
        $pid = (int) $d['proveedor_id'];
        $docs[$pid] = ($docs[$pid] ?? 0) + 1;
    }

    $filas = [];
    foreach (nx_cxp_antiguedad($conn, null, $hoy) as $r) {
        $saldo = round((float) $r['saldo'], 2);
        if ($saldo <= 0.009) {
            continue;
        }
        $filas[] = [
            'proveedor'      => (string) $r['proveedor'],
            'saldo'          => $saldo,
            'num_documentos' => (int) ($docs[(int) $r['proveedor_id']] ?? 0),
            'vencido'        => ((float) $r['vencido']) > 0.009 ? 1 : 0,
        ];
    }
    return $filas;
}

function asis_deuda_proveedores_documental(PDO $conn, string $hoy): array
{
    $st = $conn->prepare("SELECT pv.empresa AS proveedor,
                                 SUM(c.total - COALESCE(pg.pagado, 0)) AS saldo,
                                 SUM(CASE WHEN (c.total - COALESCE(pg.pagado, 0)) > 0.009
                                          THEN 1 ELSE 0 END) AS num_documentos,
                                 MAX(CASE WHEN c.fecha_vencimiento IS NOT NULL
                                           AND c.fecha_vencimiento < ?
                                           AND (c.total - COALESCE(pg.pagado, 0)) > 0.009
                                          THEN 1 ELSE 0 END) AS vencido
                            FROM compras c
                            JOIN proveedores pv ON pv.id = c.proveedor_id
                            LEFT JOIN (SELECT compra_id, SUM(monto) AS pagado
                                         FROM pagos_compra GROUP BY compra_id) pg
                                   ON pg.compra_id = c.id
                           WHERE c.forma_pago = 'credito_proveedor'
                             AND COALESCE(c.estado, 'completada') <> 'cancelada'
                           GROUP BY pv.id, pv.empresa
                          HAVING SUM(c.total - COALESCE(pg.pagado, 0)) > 0.009
                           ORDER BY saldo DESC");
    $st->execute([$hoy]);
    $filas = asis_filas($st);
    foreach ($filas as &$f) {
        $f['saldo']          = round((float) $f['saldo'], 2);
        $f['num_documentos'] = (int) $f['num_documentos'];
        $f['vencido']        = (int) $f['vencido'];
    }
    unset($f);
    return $filas;
}

function asis_q_deuda_proveedores(PDO $conn, array $p): array
{
    $lim = (int) $p['limite'];
    $hoy = asis_hoy('', $GLOBALS['__asis_now'] ?? null);

    $filas = asis_deuda_proveedores_ledger($conn, $hoy);
    if ($filas === null) {
        $filas = asis_deuda_proveedores_documental($conn, $hoy);
    }

    return ['columnas' => ['proveedor', 'saldo', 'num_documentos', 'vencido'],
            'filas' => array_slice($filas, 0, max(1, $lim))];
}

function asis_q_clientes_inactivos(PDO $conn, array $p): array
{
    $w = asis_ventana($p);
    [$ini, $fin] = $w['sql'];
    $lim = (int) $p['limite'];
    $st = $conn->prepare("SELECT c.nombre AS cliente
                            FROM clientes c
                           WHERE NOT EXISTS (
                                 SELECT 1 FROM ventas v
                                  WHERE v.cliente_id = c.id
                                    AND v.estado = 'completada'
                                    AND v.fecha BETWEEN ? AND ?)
                           ORDER BY c.nombre
                           LIMIT {$lim}");
    $st->execute([$ini, $fin]);
    return ['columnas' => ['cliente'], 'filas' => asis_filas($st),
            'rango' => ['desde' => $w['desde'], 'hasta' => $w['hasta']]];
}

function asis_q_ventas_por_dia(PDO $conn, array $p): array
{
    $w = asis_ventana($p);
    [$ini, $fin] = $w['sql'];
    $rango = ['desde' => $w['desde'], 'hasta' => $w['hasta']];

    if (($p['agrupar'] ?? 'dia_semana') === 'fecha') {
        $lim = (int) $p['limite'];
        $st = $conn->prepare("SELECT DATE(v.fecha) AS fecha,
                                     COUNT(*) AS num_ventas,
                                     COALESCE(SUM(v.total), 0) AS importe
                                FROM ventas v
                               WHERE v.estado = 'completada' AND v.fecha BETWEEN ? AND ?
                               GROUP BY DATE(v.fecha)
                               ORDER BY importe DESC
                               LIMIT {$lim}");
        $st->execute([$ini, $fin]);
        $filas = [];
        foreach (asis_filas($st) as $r) {
            $filas[] = [
                'fecha'      => (string) $r['fecha'],
                'num_ventas' => (int) $r['num_ventas'],
                'importe'    => round((float) $r['importe'], 2),
            ];
        }
        return ['columnas' => ['fecha', 'num_ventas', 'importe'], 'filas' => $filas, 'rango' => $rango];
    }

    $frag = asis_frag_dia_semana(asis_driver($conn), 'v.fecha');
    $st = $conn->prepare("SELECT {$frag} AS dia_idx,
                                 COUNT(*) AS num_ventas,
                                 COALESCE(SUM(v.total), 0) AS importe
                            FROM ventas v
                           WHERE v.estado = 'completada' AND v.fecha BETWEEN ? AND ?
                           GROUP BY {$frag}
                           ORDER BY importe DESC");
    $st->execute([$ini, $fin]);

    $nombres = array_flip(ASIS_DIAS_SEMANA);
    $filas = [];
    foreach (asis_filas($st) as $r) {
        $idx = (int) $r['dia_idx'];
        $n   = (int) $r['num_ventas'];
        $imp = round((float) $r['importe'], 2);
        $filas[] = [
            'dia'             => $nombres[$idx] ?? (string) $idx,
            'num_ventas'      => $n,
            'importe'         => $imp,
            'ticket_promedio' => $n > 0 ? round($imp / $n, 2) : 0.0,
        ];
    }
    return ['columnas' => ['dia', 'num_ventas', 'importe', 'ticket_promedio'],
            'filas' => $filas, 'rango' => $rango];
}

function asis_tabla_hay(PDO $conn, string $tabla): bool
{
    try {
        $conn->query("SELECT 1 FROM {$tabla} LIMIT 1");
        return true;
    } catch (Throwable $e) {
        return false;
    }
}

function asis_q_ventas_por_forma_pago(PDO $conn, array $p): array
{
    $w = asis_ventana($p);
    [$ini, $fin] = $w['sql'];
    $devengado = ($p['base'] ?? 'caja') === 'devengado';
    $conteo = $devengado ? 'num_ventas' : 'num_pagos';

    if ($devengado) {
        $st = $conn->prepare("SELECT COALESCE(v.metodo_pago, 'sin_especificar') AS metodo_pago,
                                     COALESCE(SUM(v.total), 0) AS monto,
                                     COUNT(*) AS {$conteo}
                                FROM ventas v
                               WHERE v.estado = 'completada' AND v.fecha BETWEEN ? AND ?
                               GROUP BY COALESCE(v.metodo_pago, 'sin_especificar')
                               ORDER BY monto DESC");
        $st->execute([$ini, $fin]);
    } else {
        $partes = ["SELECT pv.metodo_pago AS metodo_pago, pv.monto AS monto
                      FROM pagos_ventas pv
                      JOIN ventas v ON v.id = pv.venta_id
                     WHERE v.estado = 'completada' AND pv.created_at BETWEEN ? AND ?"];
        $args = [$ini, $fin];
        foreach (['abonos_credito', 'abonos_apartado'] as $t) {
            if (asis_tabla_hay($conn, $t)) {
                $partes[] = "SELECT metodo_pago, monto FROM {$t} WHERE fecha BETWEEN ? AND ?";
                $args[] = $ini;
                $args[] = $fin;
            }
        }
        $st = $conn->prepare("SELECT COALESCE(metodo_pago, 'sin_especificar') AS metodo_pago,
                                     COALESCE(SUM(monto), 0) AS monto,
                                     COUNT(*) AS {$conteo}
                                FROM (" . implode(' UNION ALL ', $partes) . ") mov
                               GROUP BY COALESCE(metodo_pago, 'sin_especificar')
                               ORDER BY monto DESC");
        $st->execute($args);
    }

    $filas = asis_filas($st);
    foreach ($filas as &$f) {
        $f['monto'] = round((float) $f['monto'], 2);
    }
    unset($f);
    return ['columnas' => ['metodo_pago', 'monto', $conteo],
            'filas' => $filas, 'rango' => ['desde' => $w['desde'], 'hasta' => $w['hasta']]];
}

function asis_q_ventas_por_vendedor(PDO $conn, array $p): array
{
    $w = asis_ventana($p);
    $lim = (int) $p['limite'];
    $st = $conn->prepare("SELECT COALESCE(u.nombre, 'Sin vendedor') AS vendedor,
                                 COUNT(v.id) AS num_ventas,
                                 COALESCE(SUM(v.total), 0) AS importe
                            FROM ventas v
                            LEFT JOIN usuarios u ON u.id = v.usuario_id
                           WHERE v.estado = 'completada' AND v.fecha BETWEEN ? AND ?
                           GROUP BY vendedor
                           ORDER BY importe DESC
                           LIMIT {$lim}");
    $st->execute([$w['sql'][0], $w['sql'][1]]);
    $filas = asis_filas($st);
    foreach ($filas as &$f) {
        $n = (int) $f['num_ventas'];
        $f['importe'] = round((float) $f['importe'], 2);
        $f['ticket_promedio'] = $n > 0 ? round($f['importe'] / $n, 2) : 0.0;
    }
    unset($f);
    return ['columnas' => ['vendedor', 'num_ventas', 'importe', 'ticket_promedio'],
            'filas' => $filas, 'rango' => ['desde' => $w['desde'], 'hasta' => $w['hasta']]];
}

function asis_efectivo_sin_rendir(PDO $conn, array $fuentes, array $tablas): float
{
    $partes = [];
    foreach ($tablas as $t) {
        if (isset($fuentes[$t])) {
            $partes[] = "SELECT monto, metodo_pago FROM {$t} WHERE " . $fuentes[$t];
        }
    }
    if ($partes === []) {
        return 0.0;
    }
    $row = $conn->query("SELECT COALESCE(SUM(monto), 0) AS efectivo FROM ("
                        . implode(' UNION ALL ', $partes)
                        . ") mov WHERE metodo_pago = 'efectivo'")->fetch(PDO::FETCH_ASSOC) ?: [];
    return round((float) ($row['efectivo'] ?? 0), 2);
}

/**
 * Fondo con el que arranca el efectivo esperado "ahora mismo" (corte todavia sin cerrar).
 *
 * En modo sesiones se suma el fondo declarado de cada cajon abierto -- el addon responde
 * por el negocio, no por "mi sesion" (no hay usuario en el contexto del asistente, y
 * caja_sesion_vigente() exige uno). Sin sesiones activas usa caja_fondo_sugerido(), el
 * mismo choke-point que ri_arqueo_efectivo() (includes/reportes_impresos.php) y
 * ajax_process_corte.php consumen para la misma pregunta: lo que se DEJO la ultima vez,
 * nunca lo que se conto. Sin referente, cero -- no se inventa un fondo que nadie declaro.
 *
 * corte_calc.php y caja_sesiones.php son require_once incondicionales al tope de este
 * archivo (caja basica, no un modulo opcional), asi que no hay decision de shim/fail-closed
 * que tomar aqui: si faltan, ya fallo cargar el addon entero. El try/catch es solo para el
 * caso en que las TABLAS de caja (configuracion/caja_sesiones/cortes_caja.monto_dejado)
 * esten incompletas, que caja_fondo_sugerido() ya cubre parcialmente y esto cierra.
 */
function asis_fondo_en_caja(PDO $conn): float
{
    try {
        if (caja_modo_sesiones($conn)) {
            $row = $conn->query("SELECT COALESCE(SUM(fondo_declarado), 0) AS fondo
                                   FROM caja_sesiones WHERE estado = 'abierta'")->fetch(PDO::FETCH_ASSOC);
            return round((float) ($row['fondo'] ?? 0), 2);
        }
        return round((float) (caja_fondo_sugerido($conn)['fondo'] ?? 0), 2);
    } catch (Throwable $e) {
        error_log(LOG_BRAND_PREFIX . ' asistente: no se pudo leer el fondo de caja: ' . $e->getMessage());
        return 0.0;
    }
}

function asis_q_dinero_en_caja(PDO $conn, array $p): array
{
    $fuentes = corte_pendientes_fuentes($conn);

    $ventas = 0.0;
    if (isset($fuentes['ventas'])) {
        $row = $conn->query("SELECT COALESCE(SUM(pv.monto), 0) AS efectivo
                               FROM pagos_ventas pv
                              WHERE pv.metodo_pago = 'efectivo'
                                AND pv.venta_id IN (
                                    SELECT id FROM ventas
                                     WHERE estado = 'completada' AND (" . $fuentes['ventas'] . ")
                                )")->fetch(PDO::FETCH_ASSOC) ?: [];
        $ventas = round((float) ($row['efectivo'] ?? 0), 2);
    }

    // Efectivo cobrado en ventas que despues se cancelaron: SI entro al cajon (una
    // cancelacion marca, no borra -- la venta original sigue). Si se reembolso, el
    // reembolso ya sale de aqui abajo en egresos_efectivo. Mismo choke-point y misma
    // frontera (corte_frontera_turno) que ajax_process_corte.php (~linea 106) y
    // ri_arqueo_efectivo(): omitirlo es responder con la mitad de la formula del cierre
    // real, sin error y sin log -- exactamente el bug reportado.
    $canceladas = round(efectivo_ventas_canceladas_pendientes($conn), 2);

    $abonos  = asis_efectivo_sin_rendir($conn, $fuentes, ['abonos_credito', 'abonos_apartado']);
    $egresos = asis_efectivo_sin_rendir($conn, $fuentes, ['egresos_caja']);

    $fondo = asis_fondo_en_caja($conn);

    $filas = [
        ['concepto' => 'fondo_inicial',             'monto' => $fondo],
        ['concepto' => 'ventas_efectivo',           'monto' => $ventas],
        ['concepto' => 'ventas_canceladas_efectivo', 'monto' => $canceladas],
        ['concepto' => 'abonos_efectivo',           'monto' => $abonos],
        ['concepto' => 'egresos_efectivo',          'monto' => $egresos],
        ['concepto' => 'efectivo_esperado',
         'monto' => round($fondo + $ventas + $canceladas + $abonos - $egresos, 2)],
    ];
    return ['columnas' => ['concepto', 'monto'], 'filas' => $filas];
}

function asis_q_apartados_pendientes(PDO $conn, array $p): array
{
    $lim = (int) $p['limite'];
    $st = $conn->prepare("SELECT a.venta_id, a.fecha_vencimiento, v.fecha, v.total,
                                 COALESCE(c.nombre, 'Publico general') AS cliente
                            FROM apartados a
                            JOIN ventas v ON v.id = a.venta_id
                            LEFT JOIN clientes c ON c.id = v.cliente_id
                           WHERE LOWER(COALESCE(a.estado, 'pendiente')) NOT IN ('cancelado', 'pagado')
                             AND v.estado = 'completada'
                           ORDER BY CASE WHEN a.fecha_vencimiento IS NULL THEN 1 ELSE 0 END,
                                    a.fecha_vencimiento ASC");
    $st->execute();
    $cand = asis_filas($st);
    if ($cand === []) {
        return ['columnas' => ['cliente', 'fecha', 'total', 'saldo', 'vencimiento'], 'filas' => []];
    }

    $ids  = array_map(static fn (array $r): int => (int) $r['venta_id'], $cand);
    $comp = ventas_saldo_componentes($conn, $ids);

    $filas = [];
    foreach ($cand as $r) {
        $saldo = (float) ($comp[(int) $r['venta_id']]['saldo'] ?? 0);
        if ($saldo <= 0.009) {
            continue;
        }
        $filas[] = [
            'cliente'     => $r['cliente'],
            'fecha'       => substr((string) $r['fecha'], 0, 10),
            'total'       => round((float) $r['total'], 2),
            'saldo'       => round($saldo, 2),
            'vencimiento' => $r['fecha_vencimiento'] !== null ? substr((string) $r['fecha_vencimiento'], 0, 10) : '',
        ];
        if (count($filas) >= $lim) {
            break;
        }
    }
    return ['columnas' => ['cliente', 'fecha', 'total', 'saldo', 'vencimiento'], 'filas' => $filas];
}

function asis_q_productos_por_caducar(PDO $conn, array $p): array
{
    $dias  = (int) $p['dias'];
    $lim   = (int) $p['limite'];
    $hoy   = asis_hoy('', $GLOBALS['__asis_now'] ?? null);
    $corte = asis_hoy('+' . $dias . ' days', $GLOBALS['__asis_now'] ?? null);

    $sql = "SELECT producto, caducidad, stock FROM (
                SELECT pr.nombre AS producto, pr.caducidad AS caducidad, pr.stock AS stock
                  FROM productos pr
                 WHERE pr.caducidad IS NOT NULL AND pr.caducidad <> ''
                   AND pr.caducidad <= ? AND pr.stock > 0
                   AND NOT EXISTS (SELECT 1 FROM producto_lotes l2
                                    WHERE l2.producto_id = pr.id
                                      AND l2.activo = 1 AND l2.cantidad_restante > 0)
                UNION ALL
                SELECT pr.nombre AS producto, l.caducidad AS caducidad, l.cantidad_restante AS stock
                  FROM producto_lotes l
                  JOIN productos pr ON pr.id = l.producto_id
                 WHERE l.activo = 1 AND l.cantidad_restante > 0
                   AND l.caducidad IS NOT NULL AND l.caducidad <> '' AND l.caducidad <= ?
            ) c
            ORDER BY caducidad ASC
            LIMIT {$lim}";

    $st = $conn->prepare($sql);
    $st->execute([$corte, $corte]);
    $filas = asis_filas($st);

    $hoyDt = new DateTime($hoy);
    foreach ($filas as &$f) {
        $f['caducidad'] = substr((string) $f['caducidad'], 0, 10);
        $f['stock'] = round((float) $f['stock'], 3);
        $dif = $hoyDt->diff(new DateTime($f['caducidad']));
        $f['dias_restantes'] = (int) $dif->days * ($dif->invert === 1 ? -1 : 1);
    }
    unset($f);
    return ['columnas' => ['producto', 'caducidad', 'stock', 'dias_restantes'], 'filas' => $filas];
}

function asis_q_resurtido_sugerido(PDO $conn, array $p): array
{
    $w   = asis_ventana($p);
    $lim = (int) $p['limite'];
    $filtro = !empty($p['solo_agotados']) ? 'pr.stock <= 0' : 'pr.stock <= COALESCE(pr.stock_minimo, 0)';

    $sql = "SELECT COALESCE(pv.empresa, 'Sin proveedor') AS proveedor,
                   pr.nombre AS producto,
                   pr.stock AS stock,
                   COALESCE(pr.stock_minimo, 0) AS stock_minimo,
                   COALESCE(vt.unidades, 0) AS unidades_vendidas
              FROM productos pr
              LEFT JOIN proveedores pv ON pv.id = pr.proveedor_id
              LEFT JOIN (SELECT dv.producto_id, SUM(dv.cantidad) AS unidades
                           FROM detalle_ventas dv
                           JOIN ventas v ON v.id = dv.venta_id
                          WHERE v.estado = 'completada' AND v.fecha BETWEEN ? AND ?
                          GROUP BY dv.producto_id) vt
                     ON vt.producto_id = pr.id
             WHERE {$filtro} AND COALESCE(vt.unidades, 0) > 0
             ORDER BY CASE WHEN pv.empresa IS NULL THEN 1 ELSE 0 END,
                      proveedor ASC,
                      unidades_vendidas DESC
             LIMIT {$lim}";

    $st = $conn->prepare($sql);
    $st->execute([$w['sql'][0], $w['sql'][1]]);
    $filas = asis_filas($st);
    foreach ($filas as &$f) {
        $f['stock']             = round((float) $f['stock'], 3);
        $f['stock_minimo']      = round((float) $f['stock_minimo'], 3);
        $f['unidades_vendidas'] = round((float) $f['unidades_vendidas'], 3);
        $f['sugerido']          = round(max($f['stock_minimo'] - $f['stock'], 0), 3);
    }
    unset($f);
    return ['columnas' => ['proveedor', 'producto', 'stock', 'stock_minimo', 'unidades_vendidas', 'sugerido'],
            'filas' => $filas, 'rango' => ['desde' => $w['desde'], 'hasta' => $w['hasta']]];
}

/**
 * En que compras entro un producto.
 *
 * Es el unico intent que toma un producto como CLAVE DE BUSQUEDA en vez de agregarlo: los
 * demas responden "cuanto/cuales/quien" sobre un periodo, y por eso una pregunta como "en
 * que compra esta GEOSEM H-386" no tenia donde caer y salia "No entendi la pregunta".
 *
 * Tres decisiones que no son de estilo:
 *
 * - "No existe ese producto" y "existe pero nunca lo he comprado" son respuestas DISTINTAS.
 *   Colapsarlas en una lista vacia le diria al comerciante que nunca compro algo que en
 *   realidad tecleo mal. Por eso la busqueda sin ninguna coincidencia devuelve error citando
 *   el termino, y la que encuentra producto pero no compras devuelve cero filas y deja que
 *   la narracion lo diga.
 *
 * - La fila dice QUE producto contesto (nombre y codigo). El match es por subcadena, asi que
 *   sin eso "lo encontre" y "encontre algo parecido" serian indistinguibles: la misma leccion
 *   que el tercer estado `ambiguo` de nx_codigo_resolver().
 *
 * - Una linea marcada `costo_desconocido` guarda `costo_unitario = 0`, que no es un costo
 *   sino la ausencia de uno. Se devuelve null: el 0 es la misma mentira que el placeholder
 *   de un peso que motivo la marca, y ademas parece un dato.
 */
function asis_q_compras_de_producto(PDO $conn, array $p): array
{
    $termino = trim((string) ($p['producto'] ?? ''));
    if ($termino === '') {
        return ['error' => true, 'mensaje' => 'Dime de que producto quieres ver las compras.'];
    }
    $lim = max(1, (int) $p['limite']);
    $pat = '%' . asis_like_escapar($termino) . '%';

    $coincide = "(p.nombre LIKE ? ESCAPE '!' OR p.codigo LIKE ? ESCAPE '!'
                  OR EXISTS (SELECT 1 FROM producto_codigos pc
                              WHERE pc.producto_id = p.id AND pc.codigo LIKE ? ESCAPE '!'))";

    $sql = asis_detalle_marca_disponible($conn)
        ? "SELECT c.id AS compra_id, c.folio AS folio, c.fecha AS fecha,
                  pv.empresa AS proveedor, p.nombre AS producto, p.codigo AS codigo,
                  dc.cantidad AS cantidad, dc.costo_unitario AS costo_unitario,
                  dc.subtotal AS subtotal, dc.costo_desconocido AS sin_costo
             FROM detalle_compra dc
             JOIN compras c           ON c.id = dc.compra_id
             JOIN productos p         ON p.id = dc.producto_id
             LEFT JOIN proveedores pv ON pv.id = c.proveedor_id
            WHERE c.estado <> 'cancelada' AND {$coincide}
            ORDER BY c.fecha DESC, c.id DESC
            LIMIT {$lim}"
        : "SELECT c.id AS compra_id, c.folio AS folio, c.fecha AS fecha,
                  pv.empresa AS proveedor, p.nombre AS producto, p.codigo AS codigo,
                  dc.cantidad AS cantidad, dc.costo_unitario AS costo_unitario,
                  dc.subtotal AS subtotal, 0 AS sin_costo
             FROM detalle_compra dc
             JOIN compras c           ON c.id = dc.compra_id
             JOIN productos p         ON p.id = dc.producto_id
             LEFT JOIN proveedores pv ON pv.id = c.proveedor_id
            WHERE c.estado <> 'cancelada' AND {$coincide}
            ORDER BY c.fecha DESC, c.id DESC
            LIMIT {$lim}";

    $st = $conn->prepare($sql);
    $st->execute([$pat, $pat, $pat]);
    $crudas = asis_filas($st);

    if (!$crudas) {
        $ex = $conn->prepare("SELECT 1 FROM productos p WHERE {$coincide} LIMIT 1");
        $ex->execute([$pat, $pat, $pat]);
        if (!$ex->fetchColumn()) {
            return ['error' => true,
                    'mensaje' => 'No tengo ningun producto que se llame o se codifique asi: ' . $termino];
        }
    }

    $filas = [];
    foreach ($crudas as $f) {
        $folio = trim((string) ($f['folio'] ?? ''));
        $desconocido = (int) $f['sin_costo'] === 1;
        $filas[] = [
            'compra'         => $folio !== '' ? $folio : '#' . $f['compra_id'],
            'fecha'          => (string) $f['fecha'],
            'proveedor'      => (string) ($f['proveedor'] ?? ''),
            'producto'       => (string) $f['producto'],
            'codigo'         => (string) ($f['codigo'] ?? ''),
            'cantidad'       => round((float) $f['cantidad'], 3),
            'costo_unitario' => $desconocido ? null : round((float) $f['costo_unitario'], 2),
            'subtotal'       => $desconocido ? null : round((float) $f['subtotal'], 2),
        ];
    }

    return ['columnas' => ['compra', 'fecha', 'proveedor', 'producto', 'codigo',
                           'cantidad', 'costo_unitario', 'subtotal'],
            'filas' => $filas];
}
