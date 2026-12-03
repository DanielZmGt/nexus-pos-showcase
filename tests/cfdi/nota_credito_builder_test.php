<?php
// La nota de credito es un CFDI de egreso relacionado (03) con la factura, y
// sus lineas salen del SNAPSHOT fiscal de la venta, no del producto vivo.
define('SKIP_DB_BOOT', true);
$raiz = dirname(__DIR__, 2);
require_once $raiz . '/tests/lib/cfdi_fixture.php';
require_once $raiz . '/includes/cfdi/CfdiBuilder.php';

$fail = 0;
function check($cond, $msg) { global $fail; if ($cond) { echo "  ok: $msg\n"; } else { $fail++; echo "  FAIL: $msg\n"; } }
function cerca($a, $b) { return abs((float) $a - (float) $b) < 0.005; }

echo "== factura individual con RFC ==\n";
$db  = nx_cfdi_test_db();
$cli = nx_cfdi_test_cliente($db, 'XEXX010101000', 'ACME SA');
$v = nx_cfdi_test_venta($db, [
    ['nombre' => 'Tornillo', 'cantidad' => 5, 'precio' => 11.60],
    ['nombre' => 'Maiz', 'cantidad' => 3, 'precio' => 20.00, 'tasa' => 0, 'exento' => true],
], ['cliente_id' => $cli]);
[$dT, $dM] = $v['detalle_ids'];
$cfdiId = nx_cfdi_test_cfdi($db, $v['venta_id'], 'UUID-FAC', '2026-09-02 12:00:00', ['forma_pago' => '03', 'rfc_receptor' => 'XEXX010101000', 'uso_cfdi' => 'G03']);
// El producto vivo cambia DESPUES de la venta: la nota no debe mirarlo.
$db->exec("UPDATE productos SET tasa_iva = 0, iva_exento = 1 WHERE id = (SELECT producto_id FROM detalle_ventas WHERE id = $dT)");

$dev = nx_cfdi_test_devolucion($db, $v['venta_id'], [[$dT, 2, 23.20], [$dM, 1, 20.00]], '2026-09-05 09:00:00');
$nota = CfdiBuilder::build_cfdi_from_devolucion($db, $dev);

check(($nota['type'] ?? '') === 'E', 'type E');
check($nota['related_documents'][0]['relationship'] === '03' && $nota['related_documents'][0]['documents'] === ['UUID-FAC'], 'relacion 03 con el uuid de la factura');
check($nota['customer']['tax_id'] === 'XEXX010101000' && $nota['customer']['legal_name'] === 'ACME SA', 'receptor espeja a la factura');
check($nota['use'] === 'G02', 'uso G02 con RFC real');
check($nota['payment_form'] === '03' && $nota['payment_method'] === 'PUE', 'forma de pago de la factura, metodo PUE');
check(count($nota['items']) === 2, 'dos lineas devueltas');
$it = $nota['items'][0];
check(cerca($it['quantity'], 2) && cerca($it['product']['price'], 11.60), 'cantidad y precio de la linea devuelta');
check(($it['product']['taxes'][0]['rate'] ?? null) == 0.16 && ($it['product']['taxes'][0]['factor'] ?? '') === 'Tasa', 'IVA del SNAPSHOT (16%), no del producto vivo (exento)');
$im = $nota['items'][1];
check(($im['product']['taxes'][0]['factor'] ?? '') === 'Exento', 'la linea exenta sigue exenta');
check(cerca($nota['meta']['total'], 43.20) && $nota['meta']['relacionado_uuid'] === 'UUID-FAC' && $nota['meta']['devolucion_id'] === $dev, 'meta: total 43.20 y uuid relacionado');
check(($nota['series'] ?? '') === 'F', 'serie del emisor');

echo "== venta en factura global ==\n";
$db2 = nx_cfdi_test_db();
$v2 = nx_cfdi_test_venta($db2, [['nombre' => 'A', 'cantidad' => 2, 'precio' => 50.00]]);
nx_cfdi_test_cfdi($db2, null, 'UUID-GLOB', '2026-09-02 12:00:00', ['global_ventas' => [$v2['venta_id']], 'uso_cfdi' => 'S01']);
$dev2 = nx_cfdi_test_devolucion($db2, $v2['venta_id'], [[$v2['detalle_ids'][0], 1, 50.00]], '2026-09-05 09:00:00');
$nota2 = CfdiBuilder::build_cfdi_from_devolucion($db2, $dev2);
check($nota2['related_documents'][0]['documents'] === ['UUID-GLOB'], 'se relaciona con la global');
check($nota2['customer']['tax_id'] === 'XAXX010101000' && $nota2['use'] === 'S01', 'receptor generico con uso S01');

echo "== sin cfdi relacionado ==\n";
$db3 = nx_cfdi_test_db();
$v3 = nx_cfdi_test_venta($db3, [['nombre' => 'A', 'cantidad' => 1, 'precio' => 10.00]]);
$dev3 = nx_cfdi_test_devolucion($db3, $v3['venta_id'], [[$v3['detalle_ids'][0], 1, 10.00]], '2026-09-05 09:00:00');
$err = null;
try { CfdiBuilder::build_cfdi_from_devolucion($db3, $dev3); } catch (Throwable $e) { $err = $e->getMessage(); }
check($err !== null && stripos($err, 'relacion') !== false, 'sin factura timbrada lanza, dice: ' . var_export($err, true));
$err = null;
try { CfdiBuilder::build_cfdi_from_devolucion($db3, 9999); } catch (Throwable $e) { $err = $e->getMessage(); }
check($err !== null, 'devolucion inexistente lanza');

echo $fail ? "\nFALLARON $fail\n" : "\nTODOS OK\n";
exit($fail ? 1 : 0);
