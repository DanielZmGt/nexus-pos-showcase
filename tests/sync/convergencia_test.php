<?php
define('SKIP_DB_BOOT', true);
require_once __DIR__ . '/../../includes/db.php';
require_once __DIR__ . '/../../includes/sync/lamport.php';
require_once __DIR__ . '/../../includes/sync/apply.php';

$fails = 0;
function check(bool $c, string $m): void {
    global $fails;
    if (!$c) { $fails++; fwrite(STDERR, "FAIL: $m\n"); } else { echo "ok: $m\n"; }
}

function fresh_caja(): SQLiteCompatPDO {
    $pdo = new SQLiteCompatPDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec("CREATE TABLE sync_meta (clave VARCHAR(40) NOT NULL, valor BIGINT NOT NULL DEFAULT 0, PRIMARY KEY (clave))");
    $pdo->exec("CREATE TABLE sync_uid_map (uid VARCHAR(48) NOT NULL, entidad VARCHAR(40) NOT NULL, pk_local INT NOT NULL, PRIMARY KEY (uid, entidad))");
    $pdo->exec("CREATE TABLE ventas (id INTEGER PRIMARY KEY, uid VARCHAR(48), usuario_id INT, cliente_id INT, total NUMERIC, metodo_pago VARCHAR(50), estado VARCHAR(20), estado_entrega VARCHAR(20), caja_id VARCHAR(8) DEFAULT NULL, fecha DATETIME)");
    $pdo->exec("CREATE TABLE pagos_ventas (id INTEGER PRIMARY KEY, uid VARCHAR(48), venta_id INT, metodo_pago VARCHAR(50), monto NUMERIC, referencia TEXT DEFAULT NULL)");
    // La tabla va COMPLETA, como el seed: un fixture recortado convierte el INSERT
    // del aplicador en un error de esquema que se lee como bug de convergencia.
    $pdo->exec("CREATE TABLE egresos_caja (id INTEGER PRIMARY KEY, uid VARCHAR(48), usuario_id INT, concepto VARCHAR(100), descripcion VARCHAR(255) DEFAULT NULL, monto NUMERIC, metodo_pago VARCHAR(50), corte_id INT DEFAULT NULL, sesion_id INT DEFAULT NULL, estado VARCHAR(20) DEFAULT 'activo', afecta_caja TINYINT(1) NOT NULL DEFAULT 1, origen_devolucion_id INT DEFAULT NULL, origen_compra_id INT DEFAULT NULL, categoria VARCHAR(50) NOT NULL DEFAULT 'otros', fecha DATETIME)");
    $pdo->exec("CREATE TABLE cortes_caja (id INTEGER PRIMARY KEY, uid VARCHAR(48), caja_id VARCHAR(8), usuario_id INT, monto_final_real NUMERIC, fecha_corte DATETIME)");
    $pdo->exec("INSERT INTO sync_uid_map (uid, entidad, pk_local) VALUES ('C1-1','usuarios',1)");
    return $pdo;
}

function uid_de(PDO $pdo, string $entidad, $pk): ?string {
    if ($pk === null || $pk === '') return null;
    $st = $pdo->prepare("SELECT uid FROM sync_uid_map WHERE entidad = ? AND pk_local = ?");
    $st->execute([$entidad, (int)$pk]);
    $v = $st->fetchColumn();
    return $v === false ? null : $v;
}

function firma(PDO $pdo): string {
    $out = [];
    foreach (['ventas','pagos_ventas','egresos_caja','cortes_caja'] as $t) {
        $rows = $pdo->query("SELECT * FROM $t ORDER BY uid")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$r) {
            switch ($t) {
                case 'ventas':
                    $r['usuario_uid'] = uid_de($pdo, 'usuarios', $r['usuario_id']);
                    $r['cliente_uid'] = uid_de($pdo, 'clientes', $r['cliente_id']);
                    unset($r['id'], $r['usuario_id'], $r['cliente_id']);
                    break;
                case 'pagos_ventas':
                    $r['venta_uid'] = uid_de($pdo, 'ventas', $r['venta_id']);
                    unset($r['id'], $r['venta_id']);
                    break;
                case 'egresos_caja':
                    $r['usuario_uid'] = uid_de($pdo, 'usuarios', $r['usuario_id']);
                    unset($r['id'], $r['usuario_id']);
                    break;
                case 'cortes_caja':
                    $r['usuario_uid'] = uid_de($pdo, 'usuarios', $r['usuario_id']);
                    unset($r['id'], $r['usuario_id']);
                    break;
            }
        }
        $out[$t] = $rows;
    }
    return json_encode($out);
}

$eventos = [
    ['uid'=>'C1-10','origen_caja'=>'C1','entidad'=>'ventas','op'=>'insert','lclock'=>1,'fecha_wall'=>'2026-07-18 10:00:00',
     'payload'=>['usuario_uid'=>'C1-1','cliente_uid'=>null,'total'=>50.0,'metodo_pago'=>'efectivo','estado'=>'completada','estado_entrega'=>'entregado','fecha'=>'2026-07-18 10:00:00']],
    ['uid'=>'C1-11','origen_caja'=>'C1','entidad'=>'pagos_ventas','op'=>'insert','lclock'=>2,'fecha_wall'=>'2026-07-18 10:00:01',
     'payload'=>['venta_uid'=>'C1-10','metodo_pago'=>'efectivo','monto'=>50.0]],
    ['uid'=>'C2-20','origen_caja'=>'C2','entidad'=>'ventas','op'=>'insert','lclock'=>1,'fecha_wall'=>'2026-07-18 10:00:02',
     'payload'=>['usuario_uid'=>'C1-1','cliente_uid'=>null,'total'=>75.0,'metodo_pago'=>'tarjeta','estado'=>'completada','estado_entrega'=>'entregado','fecha'=>'2026-07-18 10:00:02']],
    ['uid'=>'C2-21','origen_caja'=>'C2','entidad'=>'pagos_ventas','op'=>'insert','lclock'=>2,'fecha_wall'=>'2026-07-18 10:00:03',
     'payload'=>['venta_uid'=>'C2-20','metodo_pago'=>'tarjeta','monto'=>75.0]],
    ['uid'=>'C2-22','origen_caja'=>'C2','entidad'=>'egresos_caja','op'=>'insert','lclock'=>3,'fecha_wall'=>'2026-07-18 10:00:04',
     'payload'=>['usuario_uid'=>'C1-1','concepto'=>'compra insumos','monto'=>20.0,'metodo_pago'=>'efectivo','fecha'=>'2026-07-18 10:00:04']],
    ['uid'=>'C1-30','origen_caja'=>'C1','entidad'=>'cortes_caja','op'=>'insert','lclock'=>3,'fecha_wall'=>'2026-07-18 10:00:05',
     'payload'=>['caja_id'=>'C1','usuario_uid'=>'C1-1','monto_final_real'=>125.0,'fecha_corte'=>'2026-07-18 10:00:05']],
];

$ordenA = $eventos;
$ordenB = [$eventos[5],$eventos[2],$eventos[3],$eventos[4],$eventos[0],$eventos[1]];

$cajaA = fresh_caja();
nx_sync_aplicar_lote($cajaA, $ordenA);
$cajaB = fresh_caja();
nx_sync_aplicar_lote($cajaB, $ordenB);

check(firma($cajaA) === firma($cajaB), 'conmutatividad: dos ordenes distintos → misma firma de estado');
check((int)$cajaA->query("SELECT COUNT(*) FROM ventas")->fetchColumn() === 2, 'A tiene 2 ventas');
check((int)$cajaB->query("SELECT COUNT(*) FROM pagos_ventas")->fetchColumn() === 2, 'B tiene 2 pagos');
check((int)$cajaA->query("SELECT COUNT(*) FROM cortes_caja")->fetchColumn() === 1, 'A tiene 1 corte');

$firmaAntes = firma($cajaA);
nx_sync_aplicar_lote($cajaA, $eventos);
check(firma($cajaA) === $firmaAntes, 'reaplicar el feed completo no altera el estado (idempotente)');

echo ($fails === 0) ? "\nPASS\n" : "\nFAILED ($fails)\n";
exit($fails === 0 ? 0 : 1);
