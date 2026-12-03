<?php
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/sync/identidad.php';
require_once __DIR__ . '/inventario_tipos.php';
require_once __DIR__ . '/nx_errors.php';
require_once __DIR__ . '/reserva_respaldo.php';

if (!defined('NX_INV_TIPOS_CON_DOCUMENTO')) {
    define('NX_INV_TIPOS_CON_DOCUMENTO', ['venta', 'entrega', 'inicial']);
}

if (!function_exists('nx_inv_stock_propio_exigir')) {
    function nx_inv_stock_propio_exigir(PDO $conn, int $pid, float $cantidad, string $origen): void
    {
        try {
            $st = $conn->prepare("SELECT tipo, nombre, stock FROM productos WHERE id = ?");
            $st->execute([$pid]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            error_log('nx_inv_stock_propio_exigir: no se pudo leer producto ' . $pid . ': ' . $e->getMessage());
            throw new \RuntimeException(
                $origen . ': no se pudo verificar si el producto #' . $pid . ' es un kit sin stock propio; movimiento rechazado.',
                0,
                $e
            );
        }
        // $row === false (producto inexistente): esta funcion solo bloquea kits conocidos,
        // no valida existencia del producto (la valida nx_inv_aplicar tras su UPDATE).
        // Sin fila no hay tipo que consultar, asi que no hay nada que exigir aqui.
        if (!$row || !in_array((string) ($row['tipo'] ?? ''), NX_INV_TIPOS_SIN_STOCK_PROPIO, true)) {
            return;
        }
        $destino = (float) ($row['stock'] ?? 0) + $cantidad;
        if (abs($destino) < 0.000001) {
            return;
        }
        throw new \InvalidArgumentException(
            $origen . ': "' . (string) ($row['nombre'] ?? ('#' . $pid)) . '" es un kit y no lleva stock propio'
            . ' (quedaria en ' . rtrim(rtrim(number_format($destino, 3, '.', ''), '0'), '.') . ').'
            . ' Captura sus componentes, no el kit.'
        );
    }
}

if (!function_exists('nx_kits_stock_forzar_cero')) {
    function nx_kits_stock_forzar_cero(PDO $conn): array
    {
        try {
            $ph = implode(',', array_fill(0, count(NX_INV_TIPOS_SIN_STOCK_PROPIO), '?'));
            $st = $conn->prepare("SELECT id, stock FROM productos WHERE tipo IN ($ph) AND stock <> 0");
            $st->execute(NX_INV_TIPOS_SIN_STOCK_PROPIO);
            $filas = $st->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            // No degradar a "nada que corregir": el unico llamador
            // (ensure_schema_kits_sin_stock_propio, includes/db.php) ya envuelve
            // esta funcion en su propio try/catch y loguea el Throwable sin abortar
            // el arranque, asi que relanzar aqui mantiene el boot resiliente y
            // vuelve visible la falla en vez de reportarla como corregidos=0/fallidos=0.
            // El log queda del lado del llamador (un solo error_log, no dos).
            throw new \RuntimeException('nx_kits_stock_forzar_cero: no se pudo leer productos: ' . $e->getMessage(), 0, $e);
        }
        $corregidos = 0;
        $fallidos = 0;
        foreach ($filas as $f) {
            $pid = (int) $f['id'];
            $stock = (float) $f['stock'];
            if ($stock == 0.0) { continue; }
            try {
                $mov = nx_inv_aplicar($conn, [
                    'producto_id' => $pid,
                    'cantidad'    => -1 * $stock,
                    'tipo'        => 'ajuste',
                    'guard'       => 'permitir',
                    'motivo'      => 'Kit sin stock propio: saldo heredado llevado a cero',
                ]);
                if ($mov === false) { $fallidos++; continue; }
                $corregidos++;
            } catch (\Throwable $e) {
                $fallidos++;
                error_log('nx_kits_stock_forzar_cero: producto ' . $pid . ': ' . $e->getMessage());
            }
        }
        return ['corregidos' => $corregidos, 'fallidos' => $fallidos];
    }
}

if (!function_exists('nx_inv_doc_exigir')) {
    function nx_inv_doc_exigir(array $linea, string $origen): void
    {
        $tipo = (string) ($linea['tipo'] ?? 'ajuste');
        if (!in_array($tipo, NX_INV_TIPOS_CON_DOCUMENTO, true)) {
            return;
        }
        $docTipo = $linea['doc_tipo'] ?? null;
        $docId = isset($linea['doc_id']) ? (int) $linea['doc_id'] : 0;
        if ($docTipo === null || $docTipo === '' || $docId <= 0) {
            throw new \InvalidArgumentException(
                $origen . ': movimiento de ' . $tipo . ' sin documento para producto ' . (int) ($linea['producto_id'] ?? 0)
                . ' (doc_tipo=' . var_export($docTipo, true) . ', doc_id=' . var_export($linea['doc_id'] ?? null, true) . ')'
            );
        }
    }
}

if (!function_exists('nx_inv_mov_registrar')) {
    function nx_inv_mov_registrar(PDO $conn, array $mov): ?int
    {
        if (empty($mov['producto_id']) || !isset($mov['cantidad']) || (float) $mov['cantidad'] == 0.0) {
            return null;
        }
        nx_inv_doc_exigir($mov, 'nx_inv_mov_registrar');
        try {
            $stmt = $conn->prepare(
                "INSERT INTO inventario_movimientos
                    (uid, producto_id, lote_id, cantidad, costo_unitario, tipo, motivo, doc_tipo, doc_id, usuario_id, caja_id, fecha)
                 VALUES (NULL, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())"
            );
            $stmt->execute([
                (int) $mov['producto_id'],
                isset($mov['lote_id']) ? (int) $mov['lote_id'] : null,
                (float) $mov['cantidad'],
                isset($mov['costo_unitario']) ? (float) $mov['costo_unitario'] : null,
                (string) ($mov['tipo'] ?? 'ajuste'),
                $mov['motivo'] ?? null,
                $mov['doc_tipo'] ?? null,
                isset($mov['doc_id']) ? (int) $mov['doc_id'] : null,
                isset($mov['usuario_id']) ? (int) $mov['usuario_id'] : null,
                pos_caja_id(),
            ]);
            $id = (int) $conn->lastInsertId();
            $upd = $conn->prepare("UPDATE inventario_movimientos SET uid = ? WHERE id = ?");
            $upd->execute([nx_uid(pos_caja_id(), $id), $id]);
            return $id;
        } catch (\Throwable $e) {
            error_log('nx_inv_mov_registrar: ' . $e->getMessage());
            return null;
        }
    }
}

if (!function_exists('nx_inv_producto_existe')) {
    function nx_inv_producto_existe(PDO $conn, int $pid): bool
    {
        if ($pid <= 0) {
            return false;
        }
        $ex = $conn->prepare("SELECT 1 FROM productos WHERE id = ?");
        $ex->execute([$pid]);
        return $ex->fetchColumn() !== false;
    }
}

if (!function_exists('nx_inv_producto_existe_exigir')) {
    // Un rowCount() de 0 en el UPDATE de nx_inv_aplicar es ambiguo: guard que
    // nego, producto ausente, o (MySQL cuenta filas CAMBIADAS) un delta menor a
    // la escala de decimal(10,3). Solo el ausente es error; lo demas vuelve.
    function nx_inv_producto_existe_exigir(PDO $conn, int $pid, array $linea, float $cantidad): void
    {
        if (nx_inv_producto_existe($conn, $pid)) {
            return;
        }
        $msg = 'nx_inv_aplicar: producto #' . $pid . ' inexistente; movimiento de '
            . (string) ($linea['tipo'] ?? 'ajuste') . ' por ' . $cantidad . ' rechazado';
        error_log($msg);
        throw new \NxUserError(
            'El producto #' . $pid . ' ya no existe en el catálogo; quítalo del carrito o del documento y vuelve a intentar.'
        );
    }
}

if (!function_exists('nx_inv_aplicar')) {
    function nx_inv_aplicar(PDO $conn, array $linea): int|false
    {
        $pid = (int) ($linea['producto_id'] ?? 0);
        $cantidad = (float) ($linea['cantidad'] ?? 0);
        if ($pid <= 0 || $cantidad === 0.0) {
            return false;
        }

        nx_inv_doc_exigir($linea, 'nx_inv_aplicar');
        nx_inv_stock_propio_exigir($conn, $pid, $cantidad, 'nx_inv_aplicar');

        $ownTxn = !$conn->inTransaction();
        if ($ownTxn) $conn->beginTransaction();

        try {
            $guard = $linea['guard'] ?? 'permitir';
            if ($guard === 'disponible') {
                $upd = $conn->prepare(
                    "UPDATE productos SET stock = stock + ? WHERE id = ? AND stock + ? >= COALESCE(apartado, 0)");
                $upd->execute([$cantidad, $pid, $cantidad]);
                if ($upd->rowCount() === 0) {
                    nx_inv_producto_existe_exigir($conn, $pid, $linea, $cantidad);
                    if ($ownTxn) $conn->rollBack();
                    return false;
                }
            } elseif ($guard === 'existencia') {
                $upd = $conn->prepare(
                    "UPDATE productos SET stock = stock + ? WHERE id = ? AND stock + ? >= 0");
                $upd->execute([$cantidad, $pid, $cantidad]);
                if ($upd->rowCount() === 0) {
                    nx_inv_producto_existe_exigir($conn, $pid, $linea, $cantidad);
                    if ($ownTxn) $conn->rollBack();
                    return false;
                }
            } else {
                $upd = $conn->prepare("UPDATE productos SET stock = stock + ? WHERE id = ?");
                $upd->execute([$cantidad, $pid]);
                if ($upd->rowCount() === 0) {
                    nx_inv_producto_existe_exigir($conn, $pid, $linea, $cantidad);
                }
            }

            $base = [
                'producto_id' => $pid,
                'tipo' => $linea['tipo'] ?? 'ajuste',
                'doc_tipo' => $linea['doc_tipo'] ?? null,
                'doc_id' => $linea['doc_id'] ?? null,
                'usuario_id' => $linea['usuario_id'] ?? null,
            ];

            $ultimo = 0;
            $emitidos = [];
            $capas = $linea['capas'] ?? null;
            if (is_array($capas) && $capas) {
                foreach ($capas as $cap) {
                    $mid = nx_inv_mov_registrar($conn, $base + [
                        'lote_id' => $cap['lote_id'] ?? null,
                        'cantidad' => (float) $cap['cantidad'],
                        'costo_unitario' => isset($cap['costo_unitario']) ? (float) $cap['costo_unitario'] : ($linea['costo_unitario'] ?? null),
                        'motivo' => $cap['motivo'] ?? ($linea['motivo'] ?? null),
                    ]);
                    if ($mid === null) throw new \RuntimeException('nx_inv_aplicar: emit de capa falló para producto ' . $pid);
                    $ultimo = $mid;
                    $emitidos[] = [$mid, $base + [
                        'lote_id' => $cap['lote_id'] ?? null,
                        'cantidad' => (float) $cap['cantidad'],
                        'costo_unitario' => isset($cap['costo_unitario']) ? (float) $cap['costo_unitario'] : ($linea['costo_unitario'] ?? null),
                        'motivo' => $cap['motivo'] ?? ($linea['motivo'] ?? null),
                    ]];
                }
            } else {
                $mid = nx_inv_mov_registrar($conn, $base + [
                    'lote_id' => $linea['lote_id'] ?? null,
                    'cantidad' => $cantidad,
                    'costo_unitario' => $linea['costo_unitario'] ?? null,
                    'motivo' => $linea['motivo'] ?? null,
                ]);
                if ($mid === null) throw new \RuntimeException('nx_inv_aplicar: emit falló para producto ' . $pid);
                $ultimo = $mid;
                $emitidos[] = [$mid, $base + [
                    'lote_id' => $linea['lote_id'] ?? null,
                    'cantidad' => $cantidad,
                    'costo_unitario' => $linea['costo_unitario'] ?? null,
                    'motivo' => $linea['motivo'] ?? null,
                ]];
            }

            try {
                require_once __DIR__ . '/sync/inventario.php';
                foreach ($emitidos as [$mid_e, $mov_e]) {
                    nx_sync_emitir_movimiento($conn, $mid_e, $mov_e);
                }
            } catch (\Throwable $e) {
                error_log('sync inventario event: ' . $e->getMessage());
            }

            // Limitacion aceptada: la lectura del pendiente es simple, sin bloqueo (un bloqueo
            // se cruza con las ventas y entregas, que toman detalle_ventas y luego productos).
            // En MySQL multicaja, una entrega o cancelacion del mismo producto confirmada por
            // otra caja durante esta transaccion puede dejar reservado de mas, como maximo esa
            // cantidad; la pantalla de reparacion lo lista como exceso y lo libera.
            if ($cantidad > 0 && in_array($base['tipo'], NX_RESERVA_TIPOS_COMPLETAN, true)) {
                nx_reserva_completar($conn, $pid);
            }

            if ($ownTxn) $conn->commit();
            return $ultimo;
        } catch (\Throwable $e) {
            if ($ownTxn && $conn->inTransaction()) $conn->rollBack();
            throw $e;
        }
    }
}

if (!function_exists('nx_inv_reclasificar_capa')) {
    function nx_inv_reclasificar_capa(PDO $conn, int $producto_id, int $lote_id, float $cantidad, ?float $costo_unitario = null, ?string $motivo = null, ?int $usuario_id = null): bool
    {
        if ($producto_id <= 0 || $lote_id <= 0 || abs($cantidad) < 0.0000001) {
            return false;
        }
        $base = [
            'producto_id' => $producto_id,
            'tipo' => 'reclasificacion',
            'costo_unitario' => $costo_unitario,
            'motivo' => $motivo,
            'usuario_id' => $usuario_id,
        ];
        $entrada = nx_inv_mov_registrar($conn, $base + ['lote_id' => $lote_id, 'cantidad' => $cantidad]);
        if ($entrada === null) {
            throw new \RuntimeException('nx_inv_reclasificar_capa: emit de entrada fallo para producto ' . $producto_id);
        }
        $salida = nx_inv_mov_registrar($conn, $base + ['lote_id' => null, 'cantidad' => -1 * $cantidad]);
        if ($salida === null) {
            throw new \RuntimeException('nx_inv_reclasificar_capa: emit de salida fallo para producto ' . $producto_id);
        }
        return true;
    }
}

if (!function_exists('nx_inv_aplicar_remoto')) {
    function nx_inv_aplicar_remoto(PDO $conn, string $uid, array $mov): ?int
    {
        $pid = (int) ($mov['producto_id'] ?? 0);
        $cantidad = (float) ($mov['cantidad'] ?? 0);
        if ($uid === '' || $pid <= 0 || $cantidad === 0.0) {
            return null;
        }
        $lid = isset($mov['lote_id']) && $mov['lote_id'] !== null ? (int) $mov['lote_id'] : null;

        $stmt = $conn->prepare(
            "INSERT INTO inventario_movimientos
                (uid, producto_id, lote_id, cantidad, costo_unitario, tipo, motivo, doc_tipo, doc_id, usuario_id, caja_id, fecha)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );
        $stmt->execute([
            $uid,
            $pid,
            $lid,
            $cantidad,
            isset($mov['costo_unitario']) && $mov['costo_unitario'] !== null ? (float) $mov['costo_unitario'] : null,
            (string) ($mov['tipo'] ?? 'ajuste'),
            $mov['motivo'] ?? null,
            $mov['doc_tipo'] ?? null,
            isset($mov['doc_id']) && $mov['doc_id'] !== null ? (int) $mov['doc_id'] : null,
            isset($mov['usuario_id']) && $mov['usuario_id'] !== null ? (int) $mov['usuario_id'] : null,
            $mov['caja_id'] ?? null,
            $mov['fecha'] ?? date('Y-m-d H:i:s'),
        ]);
        $id = (int) $conn->lastInsertId();

        $conn->prepare("UPDATE productos SET stock = stock + ? WHERE id = ?")
             ->execute([$cantidad, $pid]);

        if ($lid !== null && $lid > 0) {
            $conn->prepare("UPDATE producto_lotes SET cantidad_restante = cantidad_restante + ? WHERE id = ?")
                 ->execute([$cantidad, $lid]);
        }

        return $id;
    }
}

if (!function_exists('nx_inv_ledger_inicio')) {
    function nx_inv_ledger_inicio(PDO $conn, ?int $producto_id = null): ?string
    {
        try {
            if ($producto_id !== null && $producto_id > 0) {
                $st = $conn->prepare(
                    "SELECT MIN(fecha) FROM inventario_movimientos WHERE producto_id = ?"
                );
                $st->execute([$producto_id]);
                $propio = $st->fetchColumn();
                if ($propio !== false && $propio !== null && $propio !== '') {
                    return (string) $propio;
                }
            }
            $global = $conn->query("SELECT MIN(fecha) FROM inventario_movimientos")->fetchColumn();
            if ($global !== false && $global !== null && $global !== '') {
                return (string) $global;
            }
        } catch (\Throwable $e) {
            error_log('nx_inv_ledger_inicio: ' . $e->getMessage());
        }
        return null;
    }
}

if (!defined('NX_INV_MOTIVO_DRENAJE_RESIDUAL')) {
    // Motivo de la fila `apertura` negativa que inventario_residual_documentar()
    // asienta junto a su `inicial`: el par suma cero, asi que NO es la apertura
    // del producto. nx_inv_apertura_plan() la distingue por este motivo.
    define('NX_INV_MOTIVO_DRENAJE_RESIDUAL', 'residual documentado');
}

if (!function_exists('nx_inv_apertura_plan')) {
    /**
     * Que productos le falta abrir al ledger, y cuanto.
     *
     * La apertura es un evento UNICO por producto: fija de donde arranca su
     * existencia. Un producto ya abierto —tiene una fila `apertura` propia, o un
     * alta `inicial` que no es la mitad de un residual documentado— tiene punto de
     * partida, y toda diferencia posterior entre `productos.stock` y la suma del
     * ledger es un movimiento que se salto el choke-point: se reporta en `deriva`
     * y nunca se tapa con una apertura. Un producto que el ledger nunca abrio no
     * tiene punto de partida, y como todo escritor de la app mueve stock y ledger
     * en la misma transaccion, `stock − Σ` es exactamente la existencia que entro
     * sin pasar por el (catalogo previo al ledger, o un seed de migracion que
     * escribio la tabla directo).
     *
     * Cada producto por abrir lleva su `clase`:
     *   - `inequivoca`: diferencia positiva y ningun movimiento previo.
     *   - `ambigua`: diferencia positiva con movimientos previos. No se distingue
     *     de un producto dado de alta en cero (sin fila `inicial`, porque
     *     register_stock_initial() no asienta cero) al que despues le entro
     *     stock por fuera del registro.
     *   - `negativa_previa`: diferencia negativa (en el producto o en una capa)
     *     y NINGUN movimiento previo: el stock ya era negativo cuando se cargo
     *     (catalogo previo al ledger, migracion; legitimo con
     *     `inventario_permitir_negativos`). Un conteo no la resuelve —mueve stock
     *     y ledger juntos, `stock − Σ` no cambia—, asi que se ofrece, pero solo
     *     a pedido: el arranque no la aplica.
     * Una diferencia negativa CON movimientos previos no se abre nunca: va a
     * `deriva` con motivo `negativo` (no hay forma de separar el saldo previo de
     * una salida que no paso por el registro).
     *
     * Para cada producto sin abrir se replica la apertura original: cada capa
     * activa abre su `cantidad_restante − Σ(lote)` y el resto va a la capa
     * residual (`lote_id` nulo), porque una fila con lote cuenta tambien en la
     * suma del producto. Las filas de apertura no se emiten al sync: no mueven
     * stock, solo explican el que cada base ya tiene.
     */
    function nx_inv_apertura_plan(PDO $conn): array
    {
        $eps = 0.00001;

        $hist = [];
        $st = $conn->prepare(
            "SELECT producto_id,
                    COALESCE(SUM(cantidad), 0) AS ledger,
                    COUNT(*) AS movimientos,
                    MIN(fecha) AS primero,
                    SUM(CASE WHEN tipo = 'apertura' AND (motivo IS NULL OR motivo <> ?) THEN 1 ELSE 0 END) AS aperturas,
                    SUM(CASE WHEN tipo = 'apertura' AND motivo = ? THEN 1 ELSE 0 END) AS drenajes,
                    SUM(CASE WHEN tipo = 'inicial' THEN 1 ELSE 0 END) AS iniciales
             FROM inventario_movimientos
             GROUP BY producto_id"
        );
        $st->execute([NX_INV_MOTIVO_DRENAJE_RESIDUAL, NX_INV_MOTIVO_DRENAJE_RESIDUAL]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $h) {
            $hist[(int) $h['producto_id']] = $h;
        }
        $abierto = function (int $pid) use ($hist): bool {
            if (!isset($hist[$pid])) {
                return false;
            }
            $h = $hist[$pid];
            return (int) $h['aperturas'] > 0 || (int) $h['iniciales'] > (int) $h['drenajes'];
        };

        $abrir = [];
        $deriva = [];

        $lotes = $conn->query(
            "SELECT l.id, l.producto_id, l.cantidad_restante,
                    COALESCE((SELECT SUM(m.cantidad) FROM inventario_movimientos m WHERE m.lote_id = l.id), 0) AS ledger
             FROM producto_lotes l
             WHERE l.activo = 1
             ORDER BY l.id"
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($lotes as $l) {
            $pid = (int) $l['producto_id'];
            $delta = (float) $l['cantidad_restante'] - (float) $l['ledger'];
            if (abs($delta) <= $eps) {
                continue;
            }
            if ($abierto($pid)) {
                $deriva[] = [
                    'producto_id' => $pid,
                    'lote_id' => (int) $l['id'],
                    'stock' => (float) $l['cantidad_restante'],
                    'ledger' => (float) $l['ledger'],
                    'drift' => $delta,
                    'motivo' => 'ya_abierto',
                ];
                continue;
            }
            if (!isset($abrir[$pid])) {
                $abrir[$pid] = [
                    'producto_id' => $pid, 'stock' => null, 'ledger' => null, 'costo' => null, 'lotes' => [], 'delta_producto' => 0.0,
                    'movimientos' => isset($hist[$pid]) ? (int) $hist[$pid]['movimientos'] : 0,
                    'primer_movimiento' => isset($hist[$pid]) ? (string) $hist[$pid]['primero'] : null,
                ];
            }
            $abrir[$pid]['lotes'][] = ['lote_id' => (int) $l['id'], 'delta' => $delta, 'restante' => (float) $l['cantidad_restante'], 'ledger' => (float) $l['ledger']];
        }

        $prods = $conn->query("SELECT id, stock, costo FROM productos ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($prods as $p) {
            $pid = (int) $p['id'];
            $ledger = isset($hist[$pid]) ? (float) $hist[$pid]['ledger'] : 0.0;
            $stock = (float) $p['stock'];
            if ($abierto($pid)) {
                if (abs($stock - $ledger) > $eps) {
                    $deriva[] = [
                        'producto_id' => $pid,
                        'lote_id' => null,
                        'stock' => $stock,
                        'ledger' => $ledger,
                        'drift' => $stock - $ledger,
                        'motivo' => 'ya_abierto',
                    ];
                }
                continue;
            }
            $enLotes = 0.0;
            foreach ($abrir[$pid]['lotes'] ?? [] as $lt) {
                $enLotes += $lt['delta'];
            }
            $delta = $stock - $ledger - $enLotes;
            if (abs($delta) <= $eps && !isset($abrir[$pid])) {
                continue;
            }
            if (!isset($abrir[$pid])) {
                $abrir[$pid] = ['producto_id' => $pid, 'lotes' => []];
            }
            $abrir[$pid]['stock'] = $stock;
            $abrir[$pid]['ledger'] = $ledger;
            $abrir[$pid]['costo'] = (float) $p['costo'];
            $abrir[$pid]['delta_producto'] = abs($delta) > $eps ? $delta : 0.0;
            $abrir[$pid]['movimientos'] = isset($hist[$pid]) ? (int) $hist[$pid]['movimientos'] : 0;
            $abrir[$pid]['primer_movimiento'] = isset($hist[$pid]) ? (string) $hist[$pid]['primero'] : null;
        }

        foreach ($abrir as $pid => $a) {
            $negativa = (float) ($a['delta_producto'] ?? 0) < -$eps;
            foreach ($a['lotes'] ?? [] as $lt) {
                if ((float) $lt['delta'] < -$eps) {
                    $negativa = true;
                }
            }
            if (!$negativa) {
                $abrir[$pid]['clase'] = (int) $abrir[$pid]['movimientos'] > 0 ? 'ambigua' : 'inequivoca';
                continue;
            }
            if ((int) $abrir[$pid]['movimientos'] === 0) {
                $abrir[$pid]['clase'] = 'negativa_previa';
                continue;
            }
            if ($a['stock'] !== null) {
                $deriva[] = [
                    'producto_id' => $pid,
                    'lote_id' => null,
                    'stock' => (float) $a['stock'],
                    'ledger' => (float) $a['ledger'],
                    'drift' => (float) $a['stock'] - (float) $a['ledger'],
                    'motivo' => 'negativo',
                ];
            }
            foreach ($a['lotes'] ?? [] as $lt) {
                $deriva[] = [
                    'producto_id' => $pid,
                    'lote_id' => (int) $lt['lote_id'],
                    'stock' => (float) $lt['restante'],
                    'ledger' => (float) $lt['ledger'],
                    'drift' => (float) $lt['delta'],
                    'motivo' => 'negativo',
                ];
            }
            unset($abrir[$pid]);
        }

        return ['abrir' => $abrir, 'deriva' => $deriva];
    }
}

if (!function_exists('nx_inv_apertura_alcance')) {
    /**
     * Recorta un plan al alcance pedido:
     *   - `sin_movimientos`: solo `inequivoca` (el boton seguro de la pantalla);
     *   - `arranque`: todo lo positivo (`inequivoca` + `ambigua`), lo que el
     *     arranque aplica sin vista previa;
     *   - `todos`: ademas `negativa_previa`, solo a pedido desde la pantalla.
     */
    function nx_inv_apertura_alcance(array $plan, string $alcance): array
    {
        $clases = [
            'sin_movimientos' => ['inequivoca'],
            'arranque' => ['inequivoca', 'ambigua'],
            'todos' => ['inequivoca', 'ambigua', 'negativa_previa'],
        ][$alcance] ?? null;
        if ($clases === null) {
            throw new \InvalidArgumentException('nx_inv_apertura_alcance: alcance desconocido ' . var_export($alcance, true));
        }
        $plan['abrir'] = array_filter($plan['abrir'], fn($a) => in_array($a['clase'] ?? '', $clases, true));
        return $plan;
    }
}

if (!function_exists('nx_inv_apertura_huella')) {
    /** Firma de un plan: la pantalla aplica solo si el plan sigue siendo el que el admin vio. */
    function nx_inv_apertura_huella(array $plan): string
    {
        $partes = [];
        foreach ($plan['abrir'] ?? [] as $pid => $p) {
            $lotes = [];
            foreach ($p['lotes'] ?? [] as $lt) {
                $lotes[] = (int) $lt['lote_id'] . ':' . number_format((float) $lt['delta'], 4, '.', '');
            }
            $partes[] = (int) $pid . '=' . number_format((float) ($p['delta_producto'] ?? 0), 4, '.', '') . '[' . implode(',', $lotes) . ']';
        }
        return sha1(implode(';', $partes));
    }
}

if (!function_exists('nx_inv_apertura_escribir')) {
    /** Asienta un plan de apertura. Sin transaccion propia: la abre quien llama. */
    function nx_inv_apertura_escribir(PDO $conn, array $plan, ?int $usuario_id = null): array
    {
        $np = 0;
        $nl = 0;
        $unidades = 0.0;
        foreach ($plan['abrir'] as $p) {
            $pid = (int) $p['producto_id'];
            foreach ($p['lotes'] ?? [] as $lt) {
                $mid = nx_inv_mov_registrar($conn, [
                    'producto_id' => $pid,
                    'lote_id' => (int) $lt['lote_id'],
                    'cantidad' => (float) $lt['delta'],
                    'tipo' => 'apertura',
                    'motivo' => 'saldo inicial lote',
                    'usuario_id' => $usuario_id,
                ]);
                if ($mid === null) {
                    throw new \RuntimeException('nx_inv_apertura: fallo al registrar apertura de lote');
                }
                $nl++;
                $unidades += (float) $lt['delta'];
            }
            $delta = (float) ($p['delta_producto'] ?? 0);
            if (abs($delta) > 0.00001) {
                $mid = nx_inv_mov_registrar($conn, [
                    'producto_id' => $pid,
                    'cantidad' => $delta,
                    'costo_unitario' => $p['costo'] !== null ? (float) $p['costo'] : null,
                    'tipo' => 'apertura',
                    'motivo' => 'saldo inicial ledger',
                    'usuario_id' => $usuario_id,
                ]);
                if ($mid === null) {
                    throw new \RuntimeException('nx_inv_apertura: fallo al registrar apertura de producto');
                }
                $np++;
                $unidades += $delta;
            }
        }
        return ['productos' => $np, 'lotes' => $nl, 'unidades' => round($unidades, 4)];
    }
}

if (!function_exists('nx_inv_apertura_aplicar')) {
    /**
     * Apertura tardia desde la pantalla: abre los productos que el ledger nunca
     * abrio (criterio en nx_inv_apertura_plan()), aunque `ledger_apertura_done`
     * ya este puesto. Con `$huella` aplica solo si el plan es el que se mostro.
     */
    function nx_inv_apertura_aplicar(PDO $conn, ?int $usuario_id = null, ?string $huella = null, string $alcance = 'todos'): array
    {
        $ownTxn = !$conn->inTransaction();
        if ($ownTxn) {
            $conn->beginTransaction();
        }
        try {
            $plan = nx_inv_apertura_alcance(nx_inv_apertura_plan($conn), $alcance);
            if ($huella !== null && !hash_equals(nx_inv_apertura_huella($plan), $huella)) {
                if ($ownTxn) {
                    $conn->rollBack();
                }
                return ['ok' => false, 'error' => 'La lista cambió desde que se cargó la página. Revísala de nuevo antes de aplicar.'];
            }
            $res = nx_inv_apertura_escribir($conn, $plan, $usuario_id);
            if ($ownTxn) {
                $conn->commit();
            }
        } catch (\Throwable $e) {
            if ($ownTxn && $conn->inTransaction()) {
                $conn->rollBack();
            }
            throw $e;
        }
        return ['ok' => true] + $res + ['deriva' => count($plan['deriva'])];
    }
}

if (!function_exists('nx_inv_apertura_seed')) {
    function nx_inv_apertura_seed(PDO $conn): array
    {
        try {
            $done = $conn->query("SELECT valor FROM sync_meta WHERE clave = 'ledger_apertura_done'")->fetchColumn();
        } catch (\Throwable $e) {
            $done = false;
        }
        if ($done !== false && (int) $done === 1) {
            return ['productos' => 0, 'lotes' => 0, 'skipped' => true];
        }

        $conn->beginTransaction();
        try {
            $plan = nx_inv_apertura_plan($conn);
            $res = nx_inv_apertura_escribir($conn, nx_inv_apertura_alcance($plan, 'arranque'));

            $upd = $conn->prepare("UPDATE sync_meta SET valor = 1 WHERE clave = ?");
            $upd->execute(['ledger_apertura_done']);
            if ($upd->rowCount() === 0) {
                $conn->prepare("INSERT IGNORE INTO sync_meta (clave, valor) VALUES ('ledger_apertura_done', 1)")->execute();
            }
            $conn->commit();
        } catch (\Throwable $e) {
            $conn->rollBack();
            throw $e;
        }
        return [
            'productos' => $res['productos'],
            'lotes' => $res['lotes'],
            'unidades' => $res['unidades'],
            'negativos' => count(array_unique(array_column(array_filter($plan['deriva'], fn($d) => $d['motivo'] === 'negativo'), 'producto_id')))
                + count(array_filter($plan['abrir'], fn($a) => ($a['clase'] ?? '') === 'negativa_previa')),
            'skipped' => false,
        ];
    }
}

if (!function_exists('nx_inv_drift_check')) {
    function nx_inv_drift_check(PDO $conn, ?int $producto_id = null): array
    {
        $out = [];
        $whereP = $producto_id ? " WHERE p.id = " . (int) $producto_id : "";
        $sqlP = "SELECT p.id, p.stock,
                   COALESCE((SELECT SUM(m.cantidad) FROM inventario_movimientos m WHERE m.producto_id = p.id), 0) AS ledger
                FROM productos p" . $whereP;
        foreach ($conn->query($sqlP) as $r) {
            $drift = (float) $r['stock'] - (float) $r['ledger'];
            if (abs($drift) > 0.00001) {
                $out[] = [
                    'producto_id' => (int) $r['id'],
                    'lote_id' => null,
                    'stock' => (float) $r['stock'],
                    'ledger' => (float) $r['ledger'],
                    'drift' => $drift,
                ];
            }
        }

        $whereL = " WHERE l.activo = 1" . ($producto_id ? " AND l.producto_id = " . (int) $producto_id : "");
        $sqlL = "SELECT l.id, l.producto_id, l.cantidad_restante,
                   COALESCE((SELECT SUM(m.cantidad) FROM inventario_movimientos m WHERE m.lote_id = l.id), 0) AS ledger
                FROM producto_lotes l" . $whereL;
        foreach ($conn->query($sqlL) as $r) {
            $drift = (float) $r['cantidad_restante'] - (float) $r['ledger'];
            if (abs($drift) > 0.00001) {
                $out[] = [
                    'producto_id' => (int) $r['producto_id'],
                    'lote_id' => (int) $r['id'],
                    'stock' => (float) $r['cantidad_restante'],
                    'ledger' => (float) $r['ledger'],
                    'drift' => $drift,
                ];
            }
        }

        return $out;
    }
}
