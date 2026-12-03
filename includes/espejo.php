<?php

require_once __DIR__ . '/nx_paths.php';
require_once __DIR__ . '/sync/identidad.php';
require_once __DIR__ . '/sync/lamport.php';
require_once __DIR__ . '/sync/log.php';
require_once __DIR__ . '/sync/poblar_uid.php';
require_once __DIR__ . '/sync/upstream.php';
require_once __DIR__ . '/sync/apply.php';
require_once __DIR__ . '/corte_calc.php';

if (!function_exists('nx_espejo_tablas_completas')) {
    function nx_espejo_tablas_completas(): array
    {
        return [
            'categorias',
            'productos',
            'producto_grupos',
            'producto_codigos',
            'producto_lotes',
            'producto_componentes',
            'kits_venta',
            'promociones',
            'clientes',
            'usuarios',
            'configuracion_puntos',
            'configuracion_caja',
        ];
    }
}

if (!function_exists('nx_espejo_tablas_nunca_copiadas')) {
    function nx_espejo_tablas_nunca_copiadas(): array
    {
        return [
            'auth_tokens',
            'sync_log',
            'sync_meta',
            'sync_uid_map',
            'sync_upstream',
            'sync_alertas',
        ];
    }
}

if (!function_exists('nx_espejo_columnas')) {
    function nx_espejo_columnas(PDO $conn, string $tabla): array
    {
        try {
            $driver = (string) $conn->getAttribute(PDO::ATTR_DRIVER_NAME);
            if ($driver === 'sqlite') {
                $rows = $conn->query("PRAGMA table_info(" . $tabla . ")")->fetchAll(PDO::FETCH_ASSOC);
                return array_map(static fn($r) => (string) $r['name'], $rows);
            }
            $rows = $conn->query("SHOW COLUMNS FROM `$tabla`")->fetchAll(PDO::FETCH_ASSOC);
            return array_map(static fn($r) => (string) $r['Field'], $rows);
        } catch (Throwable $e) {
            error_log('nx_espejo_columnas: no se pudieron leer las columnas de ' . $tabla . '; esa tabla no se copia al espejo: ' . $e->getMessage());
            return [];
        }
    }
}

if (!defined('NX_ESPEJO_MAX_VARIABLES')) {
    define('NX_ESPEJO_MAX_VARIABLES', 900);
}

if (!function_exists('nx_espejo_insertar_lote')) {
    function nx_espejo_insertar_lote(PDO $espejo, string $tabla, array $cols, array $filas): int
    {
        if ($cols === [] || $filas === []) {
            return 0;
        }
        $lista = implode(', ', $cols);
        $tupla = '(' . implode(', ', array_fill(0, count($cols), '?')) . ')';
        $sql   = "INSERT INTO $tabla ($lista) VALUES " . implode(', ', array_fill(0, count($filas), $tupla));

        $st = $espejo->prepare($sql);
        $st->execute(array_merge(...array_map('array_values', $filas)));
        return count($filas);
    }
}

if (!function_exists('nx_espejo_copiar')) {
    function nx_espejo_copiar(PDO $origen, PDO $espejo, string $tabla, ?string $where = null): int
    {
        $colsOrigen = nx_espejo_columnas($origen, $tabla);
        $colsEspejo = nx_espejo_columnas($espejo, $tabla);
        if (empty($colsOrigen) || empty($colsEspejo)) {
            return 0;
        }
        $cols = array_values(array_intersect($colsOrigen, $colsEspejo));
        if (empty($cols)) {
            return 0;
        }

        $lista     = implode(', ', $cols);
        $whereSql  = ($where !== null && trim($where) !== '') ? ' WHERE ' . $where : '';

        $espejo->exec("DELETE FROM $tabla" . $whereSql);

        $sel = $origen->query("SELECT $lista FROM $tabla" . $whereSql);

        $porLote = max(1, intdiv(NX_ESPEJO_MAX_VARIABLES, count($cols)));
        $n = 0;
        $buffer = [];
        while (($fila = $sel->fetch(PDO::FETCH_NUM)) !== false) {
            $buffer[] = $fila;
            if (count($buffer) >= $porLote) {
                $n += nx_espejo_insertar_lote($espejo, $tabla, $cols, $buffer);
                $buffer = [];
            }
        }
        if ($buffer !== []) {
            $n += nx_espejo_insertar_lote($espejo, $tabla, $cols, $buffer);
        }
        return $n;
    }
}

if (!function_exists('nx_espejo_cola_pendiente')) {
    function nx_espejo_cola_pendiente(PDO $espejo): int
    {
        $desde = nx_sync_last_pushed_id($espejo);
        $st = $espejo->prepare("SELECT COUNT(*) FROM sync_log WHERE id > ?");
        $st->bindValue(1, $desde, PDO::PARAM_INT);
        $st->execute();
        return (int) $st->fetchColumn();
    }
}

if (!defined('NX_ESPEJO_EDAD_AVISO')) {
    define('NX_ESPEJO_EDAD_AVISO', 900);
}

if (!function_exists('nx_espejo_marcar_refresco')) {
    function nx_espejo_marcar_refresco(PDO $espejo, ?int $ahora = null): void
    {
        $ts = $ahora ?? time();
        try {
            $upd = $espejo->prepare("UPDATE sync_meta SET valor = ? WHERE clave = 'espejo_refrescado_at'");
            $upd->execute([$ts]);
            if ($upd->rowCount() === 0) {
                $ins = $espejo->prepare("INSERT IGNORE INTO sync_meta (clave, valor) VALUES ('espejo_refrescado_at', ?)");
                $ins->execute([$ts]);
            }
        } catch (Throwable $e) {
            error_log('nx_espejo_marcar_refresco: ' . $e->getMessage());
        }
    }
}

if (!function_exists('nx_espejo_refrescado_at')) {
    function nx_espejo_refrescado_at(PDO $espejo): ?int
    {
        try {
            $v = $espejo->query("SELECT valor FROM sync_meta WHERE clave = 'espejo_refrescado_at'")->fetchColumn();
        } catch (Throwable $e) {
            error_log('nx_espejo_refrescado_at: no se pudo leer la marca de refresco; la edad del espejo queda sin conocer: ' . $e->getMessage());
            return null;
        }
        if ($v === false || (int) $v <= 0) {
            return null;
        }
        return (int) $v;
    }
}

if (!function_exists('nx_espejo_edad_segundos')) {
    function nx_espejo_edad_segundos(PDO $espejo, ?int $ahora = null): ?int
    {
        $ts = nx_espejo_refrescado_at($espejo);
        if ($ts === null) {
            return null;
        }
        return max(0, ($ahora ?? time()) - $ts);
    }
}

if (!function_exists('nx_espejo_edad_texto')) {
    function nx_espejo_edad_texto(?int $segundos): string
    {
        if ($segundos === null) {
            return 'no se sabe de cuándo es la copia';
        }
        if ($segundos < 120) {
            return 'copia de hace menos de dos minutos';
        }
        if ($segundos < 3600) {
            return 'copia de hace ' . intdiv($segundos, 60) . ' minutos';
        }
        if ($segundos < 86400) {
            $h = intdiv($segundos, 3600);
            return 'copia de hace ' . $h . ($h === 1 ? ' hora' : ' horas');
        }
        $d = intdiv($segundos, 86400);
        return 'copia de hace ' . $d . ($d === 1 ? ' día' : ' días');
    }
}

if (!function_exists('nx_espejo_preparar')) {
    function nx_espejo_preparar(PDO $conn): void
    {
        $schema = dirname(__DIR__) . '/db/install_sqlite.sql';
        if (is_file($schema)) {
            $sql = (string) file_get_contents($schema);
            foreach (nx_sql_split_statements($sql) as $stmt) {
                if (stripos(ltrim($stmt), 'PRAGMA') === 0) {
                    continue;
                }
                try {
                    $conn->exec($stmt);
                } catch (Throwable $e) {
                    $msg = $e->getMessage();
                    if (strpos($msg, 'already exists') === false && strpos($msg, 'duplicate column') === false) {
                        error_log('nx_espejo_preparar: ' . $msg);
                    }
                }
            }
        }
        nx_schema_bootstrap($conn);
    }
}

if (!function_exists('nx_espejo_fk_reactivar')) {
    function nx_espejo_fk_reactivar(PDO $espejo): void
    {
        try {
            $espejo->exec("PRAGMA foreign_keys = ON");
        } catch (Throwable $e) {
            error_log('nx_espejo_fk_reactivar: el espejo quedo con foreign_keys apagado: ' . $e->getMessage());
        }
    }
}

if (!function_exists('nx_espejo_refrescar')) {
    function nx_espejo_refrescar(PDO $origen, PDO $espejo, ?string $cajaId = null): array
    {
        $cajaId = $cajaId ?? pos_caja_id();

        $pendiente = nx_espejo_cola_pendiente($espejo);
        if ($pendiente > 0) {
            return [
                'refrescado' => false,
                'motivo'     => 'cola_pendiente',
                'pendientes' => $pendiente,
                'edad'       => nx_espejo_edad_segundos($espejo),
            ];
        }

        $ventasWhere = "caja_id = " . $origen->quote($cajaId) . " AND " . corte_frontera_de_caja($origen, $cajaId);

        $fkReactivar = false;
        try {
            if ((string) $espejo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
                $espejo->exec("PRAGMA foreign_keys = OFF");
                $fkReactivar = true;
            }
        } catch (Throwable $e) {
            error_log('nx_espejo_refrescar: no se pudo apagar foreign_keys en el espejo; la copia puede fallar por FK: ' . $e->getMessage());
        }

        $copiadas = [];
        $espejo->beginTransaction();
        try {
            foreach (nx_espejo_tablas_completas() as $tabla) {
                $copiadas[$tabla] = nx_espejo_copiar($origen, $espejo, $tabla);
            }

            $copiadas['caja_sesiones']  = nx_espejo_copiar($origen, $espejo, 'caja_sesiones', "estado = 'abierta'");
            $copiadas['ventas']         = nx_espejo_copiar($origen, $espejo, 'ventas', $ventasWhere);
            $copiadas['detalle_ventas'] = nx_espejo_copiar($origen, $espejo, 'detalle_ventas', "venta_id IN (SELECT id FROM ventas WHERE $ventasWhere)");
            $copiadas['pagos_ventas']   = nx_espejo_copiar($origen, $espejo, 'pagos_ventas', "venta_id IN (SELECT id FROM ventas WHERE $ventasWhere)");

            $espejo->commit();
        } catch (Throwable $e) {
            if ($espejo->inTransaction()) {
                $espejo->rollBack();
            }
            if ($fkReactivar) {
                nx_espejo_fk_reactivar($espejo);
            }
            throw $e;
        }

        $refrescadoAt = null;
        try {
            if ($fkReactivar) {
                nx_espejo_fk_reactivar($espejo);
            }
            nx_espejo_marcar_refresco($espejo);
            $refrescadoAt = nx_espejo_refrescado_at($espejo);
        } catch (Throwable $e) {
            error_log('post-commit espejo.refresco: ' . $e->getMessage());
        }

        return [
            'refrescado'    => true,
            'caja_id'       => $cajaId,
            'copiadas'      => $copiadas,
            'refrescado_at' => $refrescadoAt,
        ];
    }
}

if (!function_exists('nx_espejo_idempotency_key')) {
    function nx_espejo_idempotency_key(PDO $espejo, string $ventaUid): ?string
    {
        $pk = nx_sync_resolver_pk($espejo, 'ventas', $ventaUid);
        if ($pk === null) {
            return null;
        }
        $st = $espejo->prepare("SELECT idempotency_key FROM ventas WHERE id = ?");
        $st->execute([$pk]);
        $val = $st->fetchColumn();
        if ($val === false || $val === null || trim((string) $val) === '') {
            return null;
        }
        return (string) $val;
    }
}

if (!function_exists('nx_espejo_venta_por_idempotency')) {
    function nx_espejo_venta_por_idempotency(PDO $destino, ?string $key): ?int
    {
        if ($key === null || trim($key) === '') {
            return null;
        }
        $st = $destino->prepare("SELECT id FROM ventas WHERE idempotency_key = ? LIMIT 1");
        $st->execute([$key]);
        $id = $st->fetchColumn();
        return $id === false ? null : (int) $id;
    }
}

if (!function_exists('nx_espejo_venta_referida')) {
    function nx_espejo_venta_referida(array $evento): ?string
    {
        $entidad = $evento['entidad'] ?? '';
        $payload = $evento['payload'] ?? [];
        if (is_string($payload)) {
            $payload = json_decode($payload, true) ?: [];
        }

        if ($entidad === 'pagos_ventas') {
            $v = $payload['venta_uid'] ?? null;
            return ($v !== null && $v !== '') ? (string) $v : null;
        }

        if ($entidad === 'inventario_movimientos') {
            if (($payload['doc_tipo'] ?? null) === 'venta') {
                $v = $payload['doc_uid'] ?? null;
                return ($v !== null && $v !== '') ? (string) $v : null;
            }
        }

        return null;
    }
}

if (!function_exists('nx_espejo_venta_matcheada')) {
    function nx_espejo_venta_matcheada(PDO $destino, string $ventaUid): bool
    {
        return nx_sync_resolver_pk($destino, 'ventas_matcheada', $ventaUid) !== null;
    }
}

if (!function_exists('nx_espejo_marcar_matcheada')) {
    function nx_espejo_marcar_matcheada(PDO $destino, string $ventaUid, int $pkDestino): void
    {
        nx_sync_mapear($destino, $ventaUid, 'ventas', $pkDestino);
        nx_sync_mapear($destino, $ventaUid, 'ventas_matcheada', $pkDestino);
    }
}

if (!function_exists('nx_espejo_estampar_idempotency')) {
    function nx_espejo_estampar_idempotency(PDO $destino, string $ventaUid, ?string $key): void
    {
        if ($key === null || trim($key) === '') {
            return;
        }
        $st = $destino->prepare("UPDATE ventas SET idempotency_key = ? WHERE uid = ? AND (idempotency_key IS NULL OR idempotency_key = '')");
        $st->execute([$key, $ventaUid]);
    }
}

if (!function_exists('nx_espejo_aplicar_evento')) {
    function nx_espejo_aplicar_evento(PDO $espejo, PDO $destino, array $evento, array &$res, array &$suprimidas): void
    {
        $entidad = (string) ($evento['entidad'] ?? '');
        $uid     = (string) ($evento['uid'] ?? '');

        if ($entidad === 'ventas') {
            $key       = nx_espejo_idempotency_key($espejo, $uid);
            $destinoPk = nx_espejo_venta_por_idempotency($destino, $key);
            if ($destinoPk !== null) {
                nx_espejo_marcar_matcheada($destino, $uid, $destinoPk);
                $suprimidas[$uid] = true;
                $res['ya_aterrizados']++;
                return;
            }
            $estado = nx_sync_aplicar_evento($destino, $evento);
            if ($estado === 'aplicado') {
                nx_espejo_estampar_idempotency($destino, $uid, $key);
            }
            nx_espejo_tally($res, $estado);
            return;
        }

        $ventaRef = nx_espejo_venta_referida($evento);
        if ($ventaRef !== null && (isset($suprimidas[$ventaRef]) || nx_espejo_venta_matcheada($destino, $ventaRef))) {
            $res['suprimidos']++;
            return;
        }

        $estado = nx_sync_aplicar_evento($destino, $evento);
        nx_espejo_tally($res, $estado);
    }
}

if (!function_exists('nx_espejo_tally')) {
    function nx_espejo_tally(array &$res, string $estado): void
    {
        $mapa = [
            'aplicado'  => 'aplicados',
            'duplicado' => 'duplicados',
            'ignorado'  => 'ignorados',
            'diferido'  => 'diferidos',
            'obsoleto'  => 'obsoletos',
        ];
        $clave = $mapa[$estado] ?? null;
        if ($clave !== null) {
            $res[$clave]++;
        }
    }
}

if (!function_exists('nx_espejo_reconciliar')) {
    function nx_espejo_reconciliar(PDO $espejo, PDO $destino): array
    {
        $res = [
            'aplicados'      => 0,
            'duplicados'     => 0,
            'ignorados'      => 0,
            'diferidos'      => 0,
            'obsoletos'      => 0,
            'ya_aterrizados' => 0,
            'suprimidos'     => 0,
        ];

        $eventos = nx_sync_pendientes_push($espejo);
        if (empty($eventos)) {
            return $res;
        }

        $suprimidas = [];
        $maxId = 0;

        $propia = !$destino->inTransaction();
        if ($propia) {
            $destino->beginTransaction();
        }
        try {
            foreach ($eventos as $ev) {
                $maxId = max($maxId, (int) ($ev['id'] ?? 0));
                nx_espejo_aplicar_evento($espejo, $destino, $ev, $res, $suprimidas);
            }
            if ($propia) {
                $destino->commit();
            }
        } catch (Throwable $e) {
            if ($propia && $destino->inTransaction()) {
                $destino->rollBack();
            }
            throw $e;
        }

        if ($maxId > 0) {
            try {
                nx_sync_marcar_push($espejo, $maxId);
            } catch (Throwable $e) {
                error_log('post-commit espejo.marcar_push: ' . $e->getMessage());
            }
        }

        return $res;
    }
}
