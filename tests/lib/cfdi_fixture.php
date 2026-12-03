<?php
// Fixture compartido de los tests de CFDI: una SQLite en memoria con el seed
// real mas las columnas que ensure_schema_cfdi() agrega en runtime. El seed se
// siembra con el divisor de produccion y falla en voz alta: un esquema a medias
// no es base para probar nada (tests/lib/seed_sqlite.php).

require_once __DIR__ . '/seed_sqlite.php';

// Agrega la columna solo si falta. Un ALTER que falla por otra razon revienta.
function nx_cfdi_test_columna(PDO $db, string $alter): void
{
    if (!preg_match('/^ALTER TABLE (\w+) ADD COLUMN (\w+) /', $alter, $m)) {
        throw new InvalidArgumentException('ALTER no reconocido: ' . $alter);
    }
    foreach ($db->query('PRAGMA table_info(' . $m[1] . ')')->fetchAll(PDO::FETCH_ASSOC) as $c) {
        if ($c['name'] === $m[2]) {
            return;
        }
    }
    $db->exec($alter);
}

function nx_cfdi_test_db(): PDO
{
    $db = new PDO('sqlite::memory:');
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    nx_test_sembrar_esquema($db);
    $alters = [
        "ALTER TABLE configuracion ADD COLUMN rfc_emisor TEXT",
        "ALTER TABLE configuracion ADD COLUMN regimen_emisor TEXT",
        "ALTER TABLE configuracion ADD COLUMN cp_emisor TEXT",
        "ALTER TABLE configuracion ADD COLUMN serie_cfdi TEXT",
        "ALTER TABLE configuracion ADD COLUMN pac_api_key TEXT",
        "ALTER TABLE configuracion ADD COLUMN razon_social_emisor TEXT",
        "ALTER TABLE ventas ADD COLUMN subtotal NUMERIC",
        "ALTER TABLE ventas ADD COLUMN iva_total NUMERIC",
        "ALTER TABLE ventas ADD COLUMN ieps_total NUMERIC",
        "ALTER TABLE clientes ADD COLUMN email TEXT",
        "ALTER TABLE clientes ADD COLUMN rfc TEXT",
        "ALTER TABLE clientes ADD COLUMN razon_social TEXT",
        "ALTER TABLE clientes ADD COLUMN regimen_fiscal_sat TEXT",
        "ALTER TABLE clientes ADD COLUMN codigo_postal TEXT",
        "ALTER TABLE clientes ADD COLUMN uso_cfdi_default TEXT",
        "ALTER TABLE productos ADD COLUMN clave_sat TEXT",
        "ALTER TABLE productos ADD COLUMN unidad_sat TEXT",
        "ALTER TABLE productos ADD COLUMN tasa_iva NUMERIC DEFAULT 0.16",
        "ALTER TABLE productos ADD COLUMN iva_exento INTEGER DEFAULT 0",
        "ALTER TABLE productos ADD COLUMN tasa_ieps NUMERIC DEFAULT 0",
        "ALTER TABLE productos ADD COLUMN objeto_impuesto TEXT DEFAULT '02'",
        "ALTER TABLE detalle_ventas ADD COLUMN base_gravable NUMERIC",
        "ALTER TABLE detalle_ventas ADD COLUMN iva_importe NUMERIC",
        "ALTER TABLE detalle_ventas ADD COLUMN ieps_importe NUMERIC",
        "ALTER TABLE detalle_ventas ADD COLUMN tasa_iva NUMERIC",
        "ALTER TABLE detalle_ventas ADD COLUMN iva_exento INTEGER",
        "ALTER TABLE detalle_ventas ADD COLUMN objeto_impuesto TEXT",
    ];
    foreach ($alters as $a) {
        nx_cfdi_test_columna($db, $a);
    }
    $db->exec("INSERT OR IGNORE INTO configuracion (id) VALUES (1)");
    $db->exec("UPDATE configuracion SET rfc_emisor='AAA010101AA1', regimen_emisor='601', cp_emisor='06000', serie_cfdi='F', pac_api_key='sk_test_fake' WHERE id=1");
    return $db;
}

function nx_cfdi_test_cliente(PDO $db, string $rfc, string $nombre = 'CLIENTE PRUEBA'): int
{
    $st = $db->prepare("INSERT INTO clientes (nombre, rfc, regimen_fiscal_sat, codigo_postal, uso_cfdi_default) VALUES (?, ?, '601', '06000', 'G03')");
    $st->execute([$nombre, $rfc]);
    return (int) $db->lastInsertId();
}

function nx_cfdi_test_venta(PDO $db, array $lineas, array $opts = []): array
{
    // 'descuento' (opcional) es el descuento de la linea en pesos, como lo guarda
    // ajax_process_sale.php: precio_unitario de lista y subtotal = cantidad * precio - descuento.
    $total = 0.0;
    foreach ($lineas as $l) {
        $total += round((float) $l['cantidad'] * (float) $l['precio'] - (float) ($l['descuento'] ?? 0), 2);
    }
    $st = $db->prepare("INSERT INTO ventas (cliente_id, total, metodo_pago, fecha, estado) VALUES (?, ?, ?, ?, ?)");
    $st->execute([
        $opts['cliente_id'] ?? null,
        round($total, 2),
        $opts['metodo_pago'] ?? 'efectivo',
        $opts['fecha'] ?? '2026-09-01 10:00:00',
        $opts['estado'] ?? 'completada',
    ]);
    $ventaId = (int) $db->lastInsertId();
    $ids = [];
    $stP = $db->prepare("INSERT INTO productos (nombre, precio, stock, clave_sat, unidad_sat, tasa_iva, iva_exento, objeto_impuesto) VALUES (?, ?, 100, '01010101', 'H87', ?, ?, '02')");
    $stD = $db->prepare("INSERT INTO detalle_ventas (venta_id, producto_id, nombre_producto, cantidad, precio_unitario, subtotal, cantidad_entregada, tasa_iva, iva_exento, objeto_impuesto) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, '02')");
    foreach ($lineas as $l) {
        $tasa   = array_key_exists('tasa', $l) ? (float) $l['tasa'] : 0.16;
        $exento = !empty($l['exento']) ? 1 : 0;
        $stP->execute([$l['nombre'], (float) $l['precio'], $tasa, $exento]);
        $pid = (int) $db->lastInsertId();
        $sub = round((float) $l['cantidad'] * (float) $l['precio'] - (float) ($l['descuento'] ?? 0), 2);
        $stD->execute([$ventaId, $pid, $l['nombre'], (float) $l['cantidad'], (float) $l['precio'], $sub, (float) $l['cantidad'], $exento ? 0.0 : $tasa, $exento]);
        $ids[] = (int) $db->lastInsertId();
    }
    return ['venta_id' => $ventaId, 'detalle_ids' => $ids];
}

function nx_cfdi_test_cfdi(PDO $db, ?int $ventaId, string $uuid, string $timbradoAt, array $opts = []): int
{
    $st = $db->prepare("INSERT INTO cfdi_emitidos (venta_id, tipo, uuid, pac_id, estado, forma_pago, metodo_pago, uso_cfdi, rfc_receptor, total, idempotency_key, timbrado_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
    $st->execute([
        $ventaId,
        $opts['tipo'] ?? 'ingreso',
        $uuid,
        $opts['pac_id'] ?? ('pac-' . $uuid),
        $opts['estado'] ?? 'timbrado',
        $opts['forma_pago'] ?? '01',
        $opts['metodo_pago'] ?? 'PUE',
        $opts['uso_cfdi'] ?? 'G03',
        $opts['rfc_receptor'] ?? 'XAXX010101000',
        $opts['total'] ?? null,
        $opts['idempotency_key'] ?? ($ventaId ? 'venta:' . $ventaId : 'global:' . $uuid),
        $timbradoAt,
    ]);
    $id = (int) $db->lastInsertId();
    foreach ($opts['global_ventas'] ?? [] as $vid) {
        $db->prepare("INSERT INTO cfdi_global_ventas (cfdi_id, venta_id) VALUES (?, ?)")->execute([$id, (int) $vid]);
    }
    return $id;
}

function nx_cfdi_test_devolucion(PDO $db, int $ventaId, array $lineas, string $fecha, string $tipo = 'parcial'): int
{
    $monto = 0.0;
    foreach ($lineas as $l) { $monto += (float) $l[2]; }
    $st = $db->prepare("INSERT INTO devoluciones (venta_id, usuario_id, tipo, monto_devuelto, refund_method, fecha) VALUES (?, 1, ?, ?, 'efectivo', ?)");
    $st->execute([$ventaId, $tipo, round($monto, 2), $fecha]);
    $devId = (int) $db->lastInsertId();
    $stD = $db->prepare("INSERT INTO devolucion_detalle (devolucion_id, detalle_venta_id, producto_id, cantidad, importe, cantidad_reingresada) VALUES (?, ?, (SELECT producto_id FROM detalle_ventas WHERE id = ?), ?, ?, ?)");
    foreach ($lineas as $l) {
        $stD->execute([$devId, (int) $l[0], (int) $l[0], (float) $l[1], (float) $l[2], (float) $l[1]]);
    }
    return $devId;
}
