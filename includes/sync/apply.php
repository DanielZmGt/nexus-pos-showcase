<?php

require_once __DIR__ . '/lamport.php';
require_once __DIR__ . '/catalogo.php';

if (!function_exists('nx_sync_claves_conocidas')) {
    function nx_sync_claves_conocidas(string $entidad): array
    {
        switch ($entidad) {
            case 'ventas':
                return ['usuario_uid', 'cliente_uid', 'total', 'metodo_pago', 'estado', 'estado_entrega', 'fecha'];
            case 'pagos_ventas':
                return ['venta_uid', 'metodo_pago', 'monto', 'referencia', 'fecha'];
            case 'cortes_caja':
                return array_merge(
                    ['caja_id', 'usuario_uid', 'monto_final_real', 'fecha_corte', 'observaciones', 'ventas_uids', 'egresos_uids'],
                    nx_sync_corte_desglose(),
                    ['estado', 'fecha_apertura', 'sesion_uid']
                );
            case 'egresos_caja':
                return ['usuario_uid', 'concepto', 'descripcion', 'monto', 'metodo_pago', 'afecta_caja', 'estado', 'fecha', 'categoria'];
            case 'inventario_movimientos':
                return ['producto_uid', 'cantidad', 'tipo', 'lote_uid', 'costo_unitario', 'doc_tipo', 'doc_uid', 'motivo', 'usuario_uid', 'fecha'];
            default:
                return nx_catalogo_campos($entidad);
        }
    }
}

if (!function_exists('nx_sync_corte_desglose')) {
    function nx_sync_corte_desglose(): array
    {
        return [
            'monto_ventas', 'monto_efectivo', 'monto_tarjeta', 'monto_transferencia',
            'monto_credito', 'monto_puntos', 'monto_vale', 'monto_egresos',
            'monto_inicial', 'monto_final_esperado', 'diferencia',
            'monto_dejado', 'monto_deposito',
            'total_cancelaciones', 'monto_cancelado',
        ];
    }
}

if (!function_exists('nx_sync_claves_desconocidas')) {
    function nx_sync_claves_desconocidas(string $op, string $entidad = '', array $claves = []): array
    {
        static $reg = ['claves' => [], 'filas' => 0, 'lote' => 0, 'vistas' => []];
        switch ($op) {
            case 'abrir':
                $reg['lote']++;
                break;
            case 'anotar':
                $reg['filas']++;
                $prev = $reg['claves'][$entidad] ?? [];
                $reg['claves'][$entidad] = array_values(array_unique(array_merge($prev, $claves)));
                if ($reg['lote'] === 0) {
                    $firma = $entidad . ':' . implode(',', $reg['claves'][$entidad]);
                    if (!isset($reg['vistas'][$firma])) {
                        $reg['vistas'][$firma] = true;
                        nx_sync_claves_desconocidas_log($entidad, $reg['claves'][$entidad]);
                    }
                    $reg['claves'] = [];
                    $reg['filas']  = 0;
                }
                break;
            case 'cerrar':
                $reg['lote'] = max(0, $reg['lote'] - 1);
                break;
            case 'vaciar':
                $reg['claves'] = [];
                $reg['filas']  = 0;
                break;
        }
        return $reg;
    }
}

if (!function_exists('nx_sync_claves_desconocidas_log')) {
    function nx_sync_claves_desconocidas_log(string $entidad, array $claves): void
    {
        error_log('sync apply: entidad ' . $entidad . ' trae claves desconocidas: ' . implode(',', $claves));
    }
}

if (!function_exists('nx_sync_claves_desconocidas_anotar')) {
    function nx_sync_claves_desconocidas_anotar(string $entidad, array $payload): void
    {
        $conocidas = nx_sync_claves_conocidas($entidad);
        if ($conocidas === []) {
            return;
        }
        $extra = array_values(array_diff(array_keys($payload), $conocidas));
        if ($extra === []) {
            return;
        }
        nx_sync_claves_desconocidas('anotar', $entidad, $extra);
    }
}

if (!function_exists('nx_sync_claves_desconocidas_reportar')) {
    function nx_sync_claves_desconocidas_reportar(array &$res): void
    {
        $reg = nx_sync_claves_desconocidas('cerrar');
        if ($reg['lote'] > 0) {
            return;
        }
        foreach ($reg['claves'] as $entidad => $claves) {
            nx_sync_claves_desconocidas_log((string) $entidad, $claves);
        }
        $res['claves_desconocidas'] = $reg['claves'];
        $res['filas_con_claves_desconocidas'] = $reg['filas'];
        nx_sync_claves_desconocidas('vaciar');
    }
}

if (!function_exists('nx_sync_resolver_pk')) {
    function nx_sync_resolver_pk(PDO $conn, string $entidad, string $uid): ?int
    {
        $st = $conn->prepare("SELECT pk_local FROM sync_uid_map WHERE uid = ? AND entidad = ?");
        $st->execute([$uid, $entidad]);
        $v = $st->fetchColumn();
        return $v === false ? null : (int) $v;
    }
}

if (!function_exists('nx_sync_ya_aplicado')) {
    function nx_sync_ya_aplicado(PDO $conn, string $entidad, string $uid): bool
    {
        return nx_sync_resolver_pk($conn, $entidad, $uid) !== null;
    }
}

if (!function_exists('nx_sync_mapear')) {
    function nx_sync_mapear(PDO $conn, string $uid, string $entidad, int $pkLocal): void
    {
        $ins = $conn->prepare("INSERT IGNORE INTO sync_uid_map (uid, entidad, pk_local) VALUES (?, ?, ?)");
        $ins->execute([$uid, $entidad, $pkLocal]);
    }
}

if (!function_exists('nx_sync_req_fk')) {
    function nx_sync_req_fk(PDO $conn, string $entidad, string $uid): int
    {
        $pk = nx_sync_resolver_pk($conn, $entidad, $uid);
        if ($pk === null) {
            throw new RuntimeException("FK requerida sin resolver: $entidad/$uid");
        }
        return $pk;
    }
}

if (!function_exists('nx_sync_entidad_doc')) {
    function nx_sync_entidad_doc(string $docTipo): string
    {
        $mapa = [
            'venta'      => 'ventas',
            'compra'     => 'compras',
            'devolucion' => 'devoluciones',
            'ajuste'     => 'ajustes_inventario',
        ];
        return $mapa[$docTipo] ?? $docTipo;
    }
}

if (!function_exists('nx_sync_aplicar_catalogo')) {
    function nx_sync_aplicar_catalogo(PDO $conn, string $entidad, string $uid, array $payload, int $lclock): string
    {
        $pk = nx_sync_resolver_pk($conn, $entidad, $uid);
        if ($pk !== null && $lclock > 0 && $lclock < nx_sync_catalogo_lclock($conn, $entidad, $uid)) {
            return 'obsoleto';
        }

        $adoptado = false;
        if ($pk === null) {
            $pk = nx_sync_catalogo_adoptar($conn, $entidad, $payload);
            $adoptado = $pk !== null;
        }

        $escrito = nx_sync_catalogo_escribir($conn, $entidad, $pk, $payload);
        if ($escrito === null) {
            return 'ignorado';
        }

        if ($pk === null || $adoptado) {
            nx_sync_mapear($conn, $uid, $entidad, $escrito);
        }
        if ($entidad === 'usuarios' && $pk === null) {
            // modo_aprendizaje no viaja entre cajas; el usuario que llega nace
            // en «Repaso» aunque la columna de un install viejo diga DEFAULT 0.
            try {
                $conn->prepare("UPDATE usuarios SET modo_aprendizaje = 1 WHERE id = ?")->execute([(int) $escrito]);
            } catch (Throwable $e) {
                error_log('sync catalogo: no se pudo poner el tutor en Repaso: ' . $e->getMessage());
            }
        }
        nx_sync_catalogo_sellar_lclock($conn, $entidad, $uid, $lclock);
        if ($lclock > 0) {
            nx_lamport_merge($conn, $lclock);
        }
        return 'aplicado';
    }
}

if (!function_exists('nx_sync_aplicar_evento')) {
    function nx_sync_aplicar_evento(PDO $conn, array $evento): string
    {
        $entidad = $evento['entidad'];
        $uid     = $evento['uid'];
        $payload = $evento['payload'];
        if (is_string($payload)) {
            $payload = json_decode($payload, true) ?: [];
        }
        nx_sync_claves_desconocidas_anotar($entidad, $payload);

        $catalogo = ['productos', 'clientes', 'usuarios'];
        if (in_array($entidad, $catalogo, true)) {
            return nx_sync_aplicar_catalogo($conn, $entidad, $uid, $payload, (int) ($evento['lclock'] ?? 0));
        }

        $soportadas = ['ventas', 'pagos_ventas', 'cortes_caja', 'egresos_caja', 'inventario_movimientos'];
        if (!in_array($entidad, $soportadas, true)) {
            return 'ignorado';
        }
        if (nx_sync_ya_aplicado($conn, $entidad, $uid)) {
            return 'duplicado';
        }

        if (isset($evento['lclock'])) {
            nx_lamport_merge($conn, (int) $evento['lclock']);
        }

        $pkExplicito = null;

        switch ($entidad) {
            case 'ventas':
                $usuarioId = null;
                if (!empty($payload['usuario_uid'])) {
                    $usuarioId = nx_sync_resolver_pk($conn, 'usuarios', $payload['usuario_uid']);
                }
                $clienteId = null;
                if (!empty($payload['cliente_uid'])) {
                    $clienteId = nx_sync_resolver_pk($conn, 'clientes', $payload['cliente_uid']);
                }
                $colsV = ['uid' => $uid, 'usuario_id' => $usuarioId, 'cliente_id' => $clienteId, 'total' => $payload['total'], 'metodo_pago' => $payload['metodo_pago'], 'estado' => $payload['estado'] ?? 'completada', 'estado_entrega' => $payload['estado_entrega'] ?? 'entregado', 'caja_id' => $evento['origen_caja'] ?? null, 'fecha' => $payload['fecha']];
                // Comision de tarjeta: un evento de una caja anterior no la trae y la columna toma su default.
                if (array_key_exists('comision_tarjeta', $payload)) {
                    $colsV['comision_tarjeta'] = (float) $payload['comision_tarjeta'];
                    $colsV['comision_tarjeta_paga'] = $payload['comision_tarjeta_paga'] ?? null;
                }
                $st = $conn->prepare("INSERT INTO ventas (" . implode(', ', array_keys($colsV)) . ") VALUES (" . implode(', ', array_fill(0, count($colsV), '?')) . ")");
                $st->execute(array_values($colsV));
                break;

            case 'pagos_ventas':
                $ventaId = nx_sync_resolver_pk($conn, 'ventas', $payload['venta_uid']);
                if ($ventaId === null) {
                    return 'diferido';
                }
                $argsPago = [$uid, $ventaId, $payload['metodo_pago'], $payload['monto'], $payload['referencia'] ?? null];
                if (!empty($payload['fecha'])) {
                    $st = $conn->prepare("INSERT INTO pagos_ventas (uid, venta_id, metodo_pago, monto, referencia, created_at) VALUES (?, ?, ?, ?, ?, ?)");
                    $argsPago[] = $payload['fecha'];
                } else {
                    $st = $conn->prepare("INSERT INTO pagos_ventas (uid, venta_id, metodo_pago, monto, referencia) VALUES (?, ?, ?, ?, ?)");
                }
                $st->execute($argsPago);
                break;

            case 'cortes_caja':
                $usuarioId = !empty($payload['usuario_uid']) ? nx_sync_resolver_pk($conn, 'usuarios', $payload['usuario_uid']) : null;

                $ventasUids  = is_array($payload['ventas_uids'] ?? null) ? $payload['ventas_uids'] : [];
                $egresosUids = is_array($payload['egresos_uids'] ?? null) ? $payload['egresos_uids'] : [];
                $ventasPks = [];
                foreach ($ventasUids as $vu) {
                    $vpk = nx_sync_resolver_pk($conn, 'ventas', (string) $vu);
                    if ($vpk === null) { return 'diferido'; }
                    $ventasPks[] = $vpk;
                }
                $egresosPks = [];
                foreach ($egresosUids as $eu) {
                    $epk = nx_sync_resolver_pk($conn, 'egresos_caja', (string) $eu);
                    if ($epk === null) { return 'diferido'; }
                    $egresosPks[] = $epk;
                }

                $cols = [
                    'uid'              => $uid,
                    'caja_id'          => $payload['caja_id'] ?? null,
                    'usuario_id'       => $usuarioId,
                    'monto_final_real' => $payload['monto_final_real'] ?? 0,
                    'fecha_corte'      => $payload['fecha_corte'] ?? null,
                ];
                foreach (array_merge(nx_sync_corte_desglose(), ['observaciones']) as $col) {
                    if (array_key_exists($col, $payload)) { $cols[$col] = $payload[$col]; }
                }
                foreach (['estado', 'fecha_apertura'] as $col) {
                    if (array_key_exists($col, $payload)) {
                        $cols[$col] = $payload[$col];
                    }
                }
                if (!empty($payload['sesion_uid'])) {
                    $sesionPk = nx_sync_resolver_pk($conn, 'caja_sesiones', (string) $payload['sesion_uid']);
                    if ($sesionPk !== null) {
                        $cols['sesion_id'] = $sesionPk;
                    }
                }
                $nombres = array_keys($cols);
                $ph = implode(', ', array_fill(0, count($nombres), '?'));
                $st = $conn->prepare("INSERT INTO cortes_caja (" . implode(', ', $nombres) . ") VALUES ($ph)");
                $st->execute(array_values($cols));
                $cortePk = (int) $conn->lastInsertId();

                if ($ventasPks) {
                    $inV = implode(', ', array_fill(0, count($ventasPks), '?'));
                    $conn->prepare("UPDATE ventas SET corte_id = ? WHERE id IN ($inV)")
                         ->execute(array_merge([$cortePk], $ventasPks));
                }
                if ($egresosPks) {
                    $inE = implode(', ', array_fill(0, count($egresosPks), '?'));
                    $conn->prepare("UPDATE egresos_caja SET corte_id = ? WHERE id IN ($inE)")
                         ->execute(array_merge([$cortePk], $egresosPks));
                }
                $pkExplicito = $cortePk;
                break;

            case 'egresos_caja':
                $usuarioId = !empty($payload['usuario_uid']) ? nx_sync_resolver_pk($conn, 'usuarios', $payload['usuario_uid']) : null;
                require_once __DIR__ . '/../egresos.php';
                $cat_emitida = nx_egreso_categoria_normalizar(is_string($payload['categoria'] ?? null) ? $payload['categoria'] : '');
                $categoria = $cat_emitida !== '' ? $cat_emitida : nx_egreso_categoria(
                    (string) ($payload['concepto'] ?? ''),
                    (string) ($payload['descripcion'] ?? '')
                );
                $st = $conn->prepare("INSERT INTO egresos_caja (uid, usuario_id, concepto, descripcion, monto, metodo_pago, afecta_caja, estado, fecha, categoria)"
                    . " VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                $st->execute([
                    $uid, $usuarioId, $payload['concepto'], $payload['descripcion'] ?? null, $payload['monto'],
                    $payload['metodo_pago'], isset($payload['afecta_caja']) ? (int) $payload['afecta_caja'] : 1,
                    $payload['estado'] ?? 'activo', $payload['fecha'], $categoria,
                ]);
                break;

            case 'inventario_movimientos':
                $productoId = !empty($payload['producto_uid'])
                    ? nx_sync_resolver_pk($conn, 'productos', $payload['producto_uid'])
                    : null;
                if ($productoId === null) {
                    return 'diferido';
                }
                $loteId = !empty($payload['lote_uid'])
                    ? nx_sync_resolver_pk($conn, 'lotes', $payload['lote_uid'])
                    : null;
                $usuarioId = !empty($payload['usuario_uid'])
                    ? nx_sync_resolver_pk($conn, 'usuarios', $payload['usuario_uid'])
                    : null;
                $docId = null;
                if (!empty($payload['doc_tipo']) && !empty($payload['doc_uid'])) {
                    $docId = nx_sync_resolver_pk($conn, nx_sync_entidad_doc($payload['doc_tipo']), $payload['doc_uid']);
                }
                require_once __DIR__ . '/../inventario_ledger.php';
                $pkExplicito = nx_inv_aplicar_remoto($conn, $uid, [
                    'producto_id'    => $productoId,
                    'lote_id'        => $loteId,
                    'cantidad'       => $payload['cantidad'] ?? 0,
                    'costo_unitario' => $payload['costo_unitario'] ?? null,
                    'tipo'           => $payload['tipo'] ?? 'ajuste',
                    'motivo'         => $payload['motivo'] ?? null,
                    'doc_tipo'       => $payload['doc_tipo'] ?? null,
                    'doc_id'         => $docId,
                    'usuario_id'     => $usuarioId,
                    'caja_id'        => $evento['origen_caja'] ?? null,
                    'fecha'          => $payload['fecha'] ?? null,
                ]);
                if ($pkExplicito === null) {
                    return 'ignorado';
                }
                $stStock = $conn->prepare("SELECT stock FROM productos WHERE id = ?");
                $stStock->execute([$productoId]);
                $stockResultante = (float) $stStock->fetchColumn();
                if ($stockResultante < 0) {
                    require_once __DIR__ . '/alertas.php';
                    nx_sync_alerta_sobreventa($conn, [
                        'producto_id'      => $productoId,
                        'producto_uid'     => $payload['producto_uid'] ?? null,
                        'caja_origen'      => $evento['origen_caja'] ?? null,
                        'cantidad'         => $payload['cantidad'] ?? null,
                        'stock_resultante' => $stockResultante,
                        'fecha'            => $payload['fecha'] ?? null,
                    ]);
                }
                break;

            default:
                throw new RuntimeException("entidad sin case: $entidad");
        }

        $pkLocal = $pkExplicito ?? (int) $conn->lastInsertId();
        nx_sync_mapear($conn, $uid, $entidad, $pkLocal);
        return 'aplicado';
    }
}

if (!function_exists('nx_sync_aplicar_lote')) {
    function nx_sync_aplicar_lote(PDO $conn, array $eventos): array
    {
        $res = ['aplicados' => 0, 'duplicados' => 0, 'ignorados' => 0, 'diferidos' => 0, 'obsoletos' => 0];
        $mapa = ['aplicado' => 'aplicados', 'duplicado' => 'duplicados', 'ignorado' => 'ignorados', 'diferido' => 'diferidos', 'obsoleto' => 'obsoletos'];
        $propia = !$conn->inTransaction();
        if ($propia) { $conn->beginTransaction(); }
        nx_sync_claves_desconocidas('abrir');
        try {
            foreach ($eventos as $ev) {
                $estado = nx_sync_aplicar_evento($conn, $ev);
                $res[$mapa[$estado]]++;
            }
            if ($propia) { $conn->commit(); }
        } catch (Throwable $e) {
            if ($propia && $conn->inTransaction()) { $conn->rollBack(); }
            try {
                nx_sync_claves_desconocidas_reportar($res);
            } catch (Throwable $eRep) {
                error_log('sync apply: post-commit reporte de claves desconocidas: ' . $eRep->getMessage());
            }
            throw $e;
        }
        try {
            nx_sync_claves_desconocidas_reportar($res);
        } catch (Throwable $eRep) {
            error_log('sync apply: post-commit reporte de claves desconocidas: ' . $eRep->getMessage());
        }
        return $res;
    }
}
