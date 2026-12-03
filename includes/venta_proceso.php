<?php

require_once __DIR__ . '/nx_errors.php';
require_once __DIR__ . '/impuestos.php';
require_once __DIR__ . '/promos.php';
require_once __DIR__ . '/override_presencial.php';
require_once __DIR__ . '/autorizaciones_formato.php';

// Piezas de pages/ajax_process_sale.php que un test puede llamar. El endpoint es
// monolitico y solo se ejercita por HTTP contra un staging; lo que vive aca es
// justo lo que NO puede degradar a un valor verosimil cuando la BD falla. Por eso
// casi nada atrapa: fallar es lanzar, y el mensaje del motor nombra la tabla o la
// columna rota. Las dos que atrapan lo hacen hacia la direccion que pide MAS
// permiso, nunca menos, y dejan rastro: nx_cliente_nivel_precio() cae a 'p1', y
// nx_venta_autoridad_precios() marca las promociones ilegibles, que rechaza la venta
// con descuento.

// La venta ya registrada con esta llave de idempotencia, o null si no hay.
// Un null inventado ante un error seria "procesala otra vez": una venta doble.
function nx_venta_id_por_llave(PDO $conn, string $llave): ?int
{
    $st = $conn->prepare("SELECT id FROM ventas WHERE idempotency_key = ? LIMIT 1");
    $st->execute([$llave]);
    $id = $st->fetchColumn();
    return $id === false ? null : (int) $id;
}

// La fecha limite del credito que nace con esta venta, segun el plazo del
// cliente: meses si tiene, si no dias, si no ninguna (null). Un null inventado
// ante un error seria un credito que nunca vence -- la antiguedad de cartera lo
// pone en "sin vencimiento" para siempre y nadie lo cobra.
function nx_venta_fecha_limite_credito(PDO $conn, int $cliente_id): ?string
{
    $st = $conn->prepare("SELECT COALESCE(plazo_credito_meses, 0) AS meses, COALESCE(plazo_credito_dias, 0) AS dias FROM clientes WHERE id = ?");
    $st->execute([$cliente_id]);
    $fila = $st->fetch(PDO::FETCH_ASSOC);
    $meses = $fila ? (int) $fila['meses'] : 0;
    $dias  = $fila ? (int) $fila['dias'] : 0;
    if ($meses > 0) {
        return fecha_hoy_local('Y-m-d', '+' . $meses . ' month');
    }
    if ($dias > 0) {
        return fecha_hoy_local('Y-m-d', '+' . $dias . ' day');
    }
    return null;
}

// El snapshot fiscal de una linea: lo que se guarda al centavo en detalle_ventas
// (base_gravable, iva_importe, ieps_importe, tasa_iva, objeto_impuesto,
// iva_exento) y se suma a la cabecera de la venta. $stmt_prod_tax es el
// SELECT tasa_iva, iva_exento, tasa_ieps, objeto_impuesto FROM productos WHERE
// id = ? ya preparado. Un generico (sin producto) va gravado al 16%.
// Un snapshot en NULL inventado ante un error cambia en silencio el export
// fiscal de ese periodo: aca fallar es lanzar, y la venta se revierte.
function nx_venta_desglose_linea(PDOStatement $stmt_prod_tax, ?int $prod_id, float $subtotal): array
{
    $tasa_iva = 0.16; $exento = false; $tasa_ieps = 0.0; $obj = '02';
    if ($prod_id !== null) {
        $stmt_prod_tax->execute([$prod_id]);
        $tax = $stmt_prod_tax->fetch(PDO::FETCH_ASSOC);
        if ($tax) {
            $tasa_iva  = isset($tax['tasa_iva'])  ? floatval($tax['tasa_iva'])  : 0.16;
            $exento    = !empty($tax['iva_exento']);
            $tasa_ieps = isset($tax['tasa_ieps']) ? floatval($tax['tasa_ieps']) : 0.0;
            $obj       = !empty($tax['objeto_impuesto']) ? $tax['objeto_impuesto'] : '02';
        }
    }
    $imp = desglosar_iva_incluido($subtotal, $tasa_iva, $exento, $tasa_ieps);
    return [
        'base'   => $imp['base'],
        'iva'    => $imp['iva'],
        'ieps'   => $imp['ieps'],
        'tasa'   => $exento ? 0.0 : $tasa_iva,
        'obj'    => $obj,
        'exento' => $exento ? 1 : 0,
    ];
}

// Nivel de precio del cliente de la venta, leido de la BD y nunca del payload: es el
// unico nivel distinto de P1 que un cajero sin pos.change_price puede cobrar. Una
// lectura fallida cae a 'p1', que es la direccion que exige permiso.
function nx_cliente_nivel_precio(PDO $conn, ?int $cliente_id): string
{
    if ($cliente_id === null || $cliente_id <= 0) {
        return 'p1';
    }
    try {
        $st = $conn->prepare("SELECT tipo_precio FROM clientes WHERE id = ?");
        $st->execute([$cliente_id]);
        $nivel = $st->fetchColumn();
    } catch (Throwable $e) {
        error_log('nx_cliente_nivel_precio: no se pudo leer el nivel del cliente ' . $cliente_id
            . '; se exige permiso para cualquier nivel distinto de P1: ' . $e->getMessage());
        return 'p1';
    }
    return in_array($nivel, ['p1', 'p2', 'p3'], true) ? $nivel : 'p1';
}

// Autoridad de precio de quien cobra: la misma para la venta y para la solicitud de la
// bandeja. La contraseña en persona (snapshot de un solo uso, nx_override_presencial_vigente)
// concede descuento y nivel a la venta que la consume. Las promociones
// vigentes son el techo de descuento de quien no tiene pos.apply_discount; si no se
// pueden leer, se marcan ilegibles (y nx_venta_promos_ilegibles_rechazar() rechaza).
function nx_venta_autoridad_precios(PDO $conn, ?int $venta_id = null, ?array $override = null): array
{
    $override_valido = $override !== null;
    $puede_descuento    = isAdmin() || user_has_permission('pos.apply_discount') || $override_valido;
    $puede_nivel_precio = isAdmin() || user_has_permission('pos.change_price') || $override_valido;
    $puede_promos       = isAdmin() || user_has_permission('pos.use_promo');
    $promos_activas = [];
    $promos_ilegibles = false;
    if (!$puede_descuento && $puede_promos) {
        try {
            $promos_activas = nx_promos_vigentes_para_techo($conn, fecha_hoy_local('Y-m-d'));
        } catch (Exception $e) {
            $promos_activas = [];
            $promos_ilegibles = true;
            error_log('nx_venta_autoridad_precios: promociones activas ilegibles, '
                . ($venta_id !== null ? 'la venta ' . $venta_id : 'la solicitud de autorizacion')
                . ' rechaza todo descuento por promocion: ' . $e->getMessage());
        }
    }
    return ['override_valido' => $override_valido, 'puede_descuento' => $puede_descuento,
            'puede_nivel' => $puede_nivel_precio, 'promos' => $promos_activas, 'promos_ilegibles' => $promos_ilegibles];
}

// Spec D1: la contraseña "dependio" solo si SIN ella alguna linea habria necesitado
// autorizacion. Es lo que decide via='presencial' en la auditoria; tener el snapshot y un
// descuento dentro del techo de promociones no cuenta.
function nx_venta_override_fue_necesario(PDO $conn, array $cart, string $nivel_cliente, array $autoridad_sin_override): bool
{
    return (bool) nx_venta_lineas_privilegiadas($conn, $cart, $nivel_cliente,
        $autoridad_sin_override['promos'], $autoridad_sin_override['puede_descuento'], $autoridad_sin_override['puede_nivel']);
}

// Precio de una fila del catalogo al nivel de la linea. Un precio de catalogo en cero no
// se cobra (§17): se rechaza aqui, la unica definicion, antes de pedir nada a la bandeja.
function nx_venta_precio_nivel(array $prow, ?string $nivel): float
{
    if ((float) $prow['precio'] <= 0) {
        $nombre_cat = trim((string) ($prow['nombre'] ?? '')) !== '' ? (string) $prow['nombre'] : ('#' . ($prow['id'] ?? '?'));
        throw new NxUserError("«{$nombre_cat}» no tiene precio en el catálogo; captúralo antes de cobrar.");
    }
    if ($nivel === 'p2' && $prow['precio2'] !== null && (float) $prow['precio2'] > 0) {
        return (float) $prow['precio2'];
    }
    if ($nivel === 'p3' && $prow['precio3'] !== null && (float) $prow['precio3'] > 0) {
        return (float) $prow['precio3'];
    }
    return (float) $prow['precio'];
}

// Techo de descuento por promociones de una linea: el mismo calculo que el servidor
// usaba dentro del cobro (max de acumulables, mejor no acumulable, suma de todas).
function nx_venta_techo_promo(array $promos, bool $isGeneric, ?int $prod_id, ?string $categoria_linea, float $price, float $cantidad): float
{
    $promo_acumulables = 0.0;
    $promo_mejor_sola   = 0.0;
    $promo_suma_todas   = 0.0;
    foreach ($promos as $promo_row) {
        $aplica = false;
        if ($promo_row['alcance'] === 'global') {
            $aplica = ($promo_row['tipo'] !== '2x1');
        } elseif ($promo_row['alcance'] === 'producto') {
            $aplica = !$isGeneric && $prod_id && (string) $prod_id === (string) $promo_row['alcance_id'];
        } elseif ($promo_row['alcance'] === 'categoria') {
            $aplica = $categoria_linea !== null && $categoria_linea === (string) $promo_row['alcance_id'];
        }
        if (!$aplica) {
            continue;
        }
        if ($promo_row['tipo'] === '2x1') {
            $monto_promo = floor($cantidad / 2) * $price;
        } elseif ($promo_row['tipo'] === 'porcentaje') {
            $monto_promo = $cantidad * $price * ((float) $promo_row['valor'] / 100);
        } else {
            $monto_promo = $cantidad * (float) $promo_row['valor'];
        }
        if ($monto_promo <= 0) {
            continue;
        }
        $promo_suma_todas += $monto_promo;
        if ((int) ($promo_row['acumulable'] ?? 0) === 1) {
            $promo_acumulables += $monto_promo;
        } elseif ($monto_promo > $promo_mejor_sola) {
            $promo_mejor_sola = $monto_promo;
        }
    }
    return round(max($promo_acumulables, $promo_mejor_sola, $promo_suma_todas), 2);
}

// Promociones ilegibles: con un descuento en el carrito la venta se rechaza, igual que
// antes de la bandeja. Va ANTES de decidir lineas, en la venta y en la solicitud: la
// bandeja no convierte una lectura fallida en "pide autorizacion".
function nx_venta_promos_ilegibles_rechazar(array $cart, array $autoridad): void
{
    $promos_ilegibles = !empty($autoridad['promos_ilegibles']) && empty($autoridad['puede_descuento']);
    if (!$promos_ilegibles) {
        return;
    }
    foreach ($cart as $item) {
        $cantidad = isset($item['qty']) ? (float) $item['qty'] : 1.0;
        if ($cantidad > 0 && (float) ($item['discount'] ?? 0) > 0.01) {
            throw new NxUserError("No se pudieron leer las promociones vigentes, así que el descuento no se puede validar. La venta no se cobró; avisa al administrador.");
        }
    }
}

// Lineas de un carrito que el cajero no puede cobrar por si mismo: descuento sobre el
// techo de promociones sin pos.apply_discount, o nivel de precio ajeno al cliente sin
// pos.change_price. Una sola definicion para la venta y para la solicitud de la bandeja.
function nx_venta_lineas_privilegiadas(PDO $conn, array $cart, string $nivel_cliente, array $promos, bool $puede_descuento, bool $puede_nivel): array
{
    $st = $conn->prepare("SELECT id, nombre, precio, precio2, precio3, categoria FROM productos WHERE id = ?");
    $out = [];
    foreach ($cart as $item) {
        $cantidad = isset($item['qty']) ? (float) $item['qty'] : 1.0;
        if ($cantidad <= 0) {
            continue;
        }
        $isGeneric = !empty($item['isGeneric']) || (isset($item['id']) && strpos((string) $item['id'], 'gen') === 0);
        $prod_id = $isGeneric ? null : (int) ($item['id'] ?? 0);
        $nivel = in_array($item['priceLevel'] ?? null, ['p1', 'p2', 'p3'], true) ? $item['priceLevel'] : 'p1';
        $price = isset($item['price']) ? (float) $item['price'] : 0.0;
        $categoria = null;
        if (!$isGeneric && $prod_id) {
            $st->execute([$prod_id]);
            $p = $st->fetch(PDO::FETCH_ASSOC);
            if (!$p) {
                throw new NxUserError("Producto inválido en el carrito (#$prod_id).");
            }
            $categoria = isset($p['categoria']) ? (string) $p['categoria'] : null;
            $price = nx_venta_precio_nivel($p, $nivel);
        }
        $descuento = max(0.0, (float) ($item['discount'] ?? 0));
        $descuento = min($descuento, $price * $cantidad);
        $motivos = [];
        if (!$puede_descuento && $descuento > 0.009
            && $descuento > nx_venta_techo_promo($promos, $isGeneric, $prod_id, $categoria, $price, $cantidad) + 0.01) {
            $motivos[] = 'descuento';
        }
        if (!$puede_nivel && $nivel !== 'p1' && $nivel !== $nivel_cliente) {
            $motivos[] = 'nivel';
        }
        if ($motivos) {
            $out[] = ['descuento' => nx_aut_dinero($descuento), 'motivos' => $motivos, 'nivel' => $nivel,
                      'producto_id' => $isGeneric ? 'gen' : $prod_id, 'qty' => nx_aut_cantidad($cantidad)];
        }
    }
    usort($out, fn($a, $b) => strcmp(json_encode($a), json_encode($b)));
    return $out;
}

function nx_aut_params_precio_venta(?int $cliente_id, array $lineas): array
{
    return ['cliente_id' => $cliente_id, 'lineas' => $lineas];
}

function nx_aut_solicitud_precio_venta(PDO $conn, string $tipo, array $entrada, int $uid): array
{
    $cart = is_array($entrada['cart'] ?? null) ? $entrada['cart'] : [];
    $cliente_id = isset($entrada['cliente_id']) && is_numeric($entrada['cliente_id']) ? (int) $entrada['cliente_id'] : null;
    $autoridad = nx_venta_autoridad_precios($conn, null, nx_override_presencial_vigente());
    nx_venta_promos_ilegibles_rechazar($cart, $autoridad);
    $lineas = nx_venta_lineas_privilegiadas($conn, $cart, nx_cliente_nivel_precio($conn, $cliente_id),
        $autoridad['promos'], $autoridad['puede_descuento'], $autoridad['puede_nivel']);
    if (!$lineas) {
        throw new NxUserError('Esta venta no necesita autorización.');
    }
    $nombres = [];
    $total_descuento = 0.0;
    $total_nivel = 0.0;
    $hay_nivel = false;
    $st = $conn->prepare("SELECT id, nombre, precio, precio2, precio3 FROM productos WHERE id = ?");
    foreach ($lineas as $l) {
        $nombre = 'Producto genérico';
        $prow = null;
        if ($l['producto_id'] !== 'gen') {
            $st->execute([$l['producto_id']]);
            $prow = $st->fetch(PDO::FETCH_ASSOC) ?: null;
            $nombre = $prow && (string) $prow['nombre'] !== '' ? (string) $prow['nombre'] : ('#' . $l['producto_id']);
        }
        $partes = [];
        if (in_array('descuento', $l['motivos'], true)) {
            $partes[] = 'descuento ' . nx_aut_monto_texto((float) $l['descuento']);
            $total_descuento += (float) $l['descuento'];
        }
        if (in_array('nivel', $l['motivos'], true)) {
            // El dinero que el encargado juzga: lo que cambia el importe de la linea contra
            // P1 (negativo si el nivel es mas barato). Un generico no tiene catalogo.
            $texto = 'precio ' . strtoupper($l['nivel']);
            if ($prow) {
                $dif = (nx_venta_precio_nivel($prow, $l['nivel']) - nx_venta_precio_nivel($prow, 'p1')) * (float) $l['qty'];
                $texto .= ' (' . nx_aut_monto_texto($dif) . ' vs P1)';
                $total_nivel += $dif;
                $hay_nivel = true;
            }
            $partes[] = $texto;
        }
        $nombres[] = $nombre . ' x' . rtrim(rtrim($l['qty'], '0'), '.') . ': ' . implode(', ', $partes);
    }
    $cliente = 'mostrador';
    if ($cliente_id) {
        $sc = $conn->prepare("SELECT nombre FROM clientes WHERE id = ?");
        $sc->execute([$cliente_id]);
        $cliente = (string) ($sc->fetchColumn() ?: $cliente);
    }
    // El dinero primero: con muchos renglones la lista se recorta, el total no; y el
    // nombre del cliente (sin tope en SQLite) va despues, porque si la cabeza no cabe la
    // corta el final.
    $montos = [];
    if ($total_descuento > 0.009) {
        $montos[] = 'descuento ' . nx_aut_monto_texto($total_descuento);
    }
    if ($hay_nivel) {
        $montos[] = 'niveles ' . nx_aut_monto_texto($total_nivel) . ' vs P1';
    }
    $cabeza = 'Venta' . ($montos ? ' con ' . implode(', ', $montos) : '') . ' a ' . $cliente . ' — ';
    return ['entidad_tipo' => null, 'entidad_id' => null,
            'parametros' => nx_aut_params_precio_venta($cliente_id, $lineas),
            'resumen' => nx_aut_resumen($cabeza, $nombres)];
}
