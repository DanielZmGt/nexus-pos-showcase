<?php
require_once '../includes/functions.php';
require_once '../includes/inventario.php';
require_once '../includes/inventario_ledger.php';
require_once '../includes/impuestos.php';
require_once '../includes/devoluciones.php';
require_once '../includes/costeo.php';
require_once '../includes/caja_sesiones.php';
require_once '../includes/pagos.php';
require_once '../includes/cotizaciones.php';
require_once __DIR__ . '/../includes/creditos.php';
require_once __DIR__ . '/../includes/cxc.php';
require_once __DIR__ . '/../includes/entregas_util.php';
require_once __DIR__ . '/../includes/apartados_ops.php';
require_once __DIR__ . '/../includes/ventas_cuadre.php';
require_once __DIR__ . '/../includes/override_presencial.php';
require_once __DIR__ . '/../includes/venta_proceso.php';
require_once __DIR__ . '/../includes/comision_tarjeta.php';
require_once __DIR__ . '/../includes/autorizaciones.php';
require_once __DIR__ . '/../includes/sync/identidad.php';
require_once __DIR__ . '/../includes/pagos_terminal/terminal_pago.php';
require_once __DIR__ . '/../includes/corte_calc.php';
require_once __DIR__ . '/../includes/documentos_emitidos.php';

header('Content-Type: application/json');

// Sprint 22.2: guard centralizado (antes: HTTP 200 + manual JSON).
requireLogin();

// Sprint 6 (audit): valida X-CSRF-Token / csrf_token contra $_SESSION.
csrf_verify();
// Sprint 20: permiso granular. pos.create_sale es default de cajero (todos lo
// tienen salvo que el admin lo quite explícitamente). Admin siempre lo tiene.
require_permission('pos.create_sale');

require_once __DIR__ . '/../includes/reconciliacion_inventario.php';
if (!reconciliacion_guard($conn)) {
    echo json_encode(['success' => false, 'message' => 'Inventario en reconciliación, reintenta en un momento.']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['cart_data'])) {
    $stmt_config = $conn->query("SELECT inventario_permitir_negativos FROM configuracion WHERE id = 1");
    $config = $stmt_config->fetch(PDO::FETCH_ASSOC);
    $permitir_negativos = !empty($config['inventario_permitir_negativos']);

    $cart = json_decode($_POST['cart_data'], true);
    // Sprint 11: ?? 0 para evitar Undefined array key bajo PHP 8.2.
    $total = floatval($_POST['total_amount'] ?? 0);

    // Audit T1: idempotencia. El POS manda una llave única por intento de
    // venta. Es opcional: una petición sin llave (frontend viejo) se procesa
    // como antes; el guard de doble cobro entra en cuanto el JS la envía.
    $idempotency_key = isset($_POST['idempotency_key']) ? trim((string) $_POST['idempotency_key']) : '';
    if (strlen($idempotency_key) > 64) {
        $idempotency_key = substr($idempotency_key, 0, 64);
    }
    
    if (empty($cart)) {
        echo json_encode(['success' => false, 'message' => 'El carrito está vacío.']);
        exit;
    }

    $idem_supported = $idempotency_key !== '';

    // Fast-path: si ya existe una venta con esta llave (Enter doble, doble
    // clic, reintento de red), devolvemos la registrada sin re-procesar.
    // Si la pregunta misma falla, la venta NO se procesa: seguir de largo es
    // tratar "no pude saber" como "no existe", y eso es cobrar dos veces.
    if ($idem_supported) {
        try {
            $dupId = nx_venta_id_por_llave($conn, $idempotency_key);
        } catch (Exception $e) {
            error_log(LOG_BRAND_PREFIX . ' fast-path idempotente ilegible, la venta NO se procesa: ' . $e->getMessage());
            echo json_encode([
                'success' => false,
                'message' => 'No se pudo verificar si esta venta ya estaba registrada, así que no se cobró. Reintenta; si se repite, avisa al administrador.',
            ]);
            exit;
        }
        if ($dupId !== null) {
            $remanente = null;
            try {
                $remanente = vale_remanente_de_venta($conn, $dupId);
            } catch (Exception $e) { error_log(LOG_BRAND_PREFIX . ' sin remanente recuperable para la venta ' . $dupId . ': ' . $e->getMessage()); }

            $doc_urls = ['venta' => '', 'enganche' => ''];
            try {
                $doc_urls = nx_doc_urls_venta($conn, $dupId);
            } catch (Throwable $e) { error_log(LOG_BRAND_PREFIX . ' sin doc_urls para la venta ya registrada ' . $dupId . ': ' . $e->getMessage()); }

            echo json_encode([
                'success'        => true,
                'venta_id'       => $dupId,
                'message'        => 'Venta ya registrada',
                'duplicate'      => true,
                'vale_remanente' => $remanente,
                'doc_urls'       => $doc_urls,
            ]);
            exit;
        }
    }

    try {
        // Sprint 4 audit: el self-heal de schema vivía aquí (~85 líneas de
        // ALTERs y CREATEs envueltos en try/catch). Migrado a includes/db.php
        // (ensure_schema_apartados, ensure_schema_puntos, ensure_schema_misc,
        // ensure_schema_cortes). Los ALTERs hacían commit implícito en MySQL
        // y rompían la transacción de la venta.

        try {
            $caja_sesion_id = caja_sesion_id_para($conn, (int) $_SESSION['user_id']);
        } catch (RuntimeException $eCaja) {
            if ($eCaja->getMessage() === 'CAJA_SIN_SESION') {
                echo json_encode(['success' => false, 'code' => 'caja_sin_sesion', 'message' => 'Abre tu caja para poder cobrar.']);
                exit;
            }
            throw $eCaja;
        }

        $override_presencial = nx_override_presencial_vigente();

        $conn->beginTransaction();

        $metodos_pago_validos = ['efectivo', 'tarjeta', 'transferencia', 'cheque', 'credito', 'puntos', 'vale', 'mixto'];
        $metodo_pago   = $_POST['metodo_pago'] ?? 'efectivo';
        if (!in_array($metodo_pago, $metodos_pago_validos, true)) {
            throw new NxUserError("Método de pago no válido.");
        }
        $pago_con      = floatval($_POST['pago_con'] ?? 0);
        $cambio        = floatval($_POST['cambio']   ?? 0);
        $detalles_pago = isset($_POST['detalles_pago']) ? $_POST['detalles_pago'] : null;
        $es_apartado   = isset($_POST['es_apartado']) && $_POST['es_apartado'] == '1';
        $es_entrega_pendiente = isset($_POST['es_entrega_pendiente']) && $_POST['es_entrega_pendiente'] == '1';
        $entregas_iniciales = [];
        if (isset($_POST['entregas_iniciales'])) {
            $decoded = json_decode($_POST['entregas_iniciales'], true);
            if (is_array($decoded)) {
                $entregas_iniciales = $decoded;
            }
        }
        $cliente_id    = isset($_POST['cliente_id']) && is_numeric($_POST['cliente_id']) ? intval($_POST['cliente_id']) : null;
        
        $payment_list = isset($_POST['payment_list']) ? json_decode($_POST['payment_list'], true) : [];
        if (empty($payment_list)) {
            $payment_list[] = ['method' => $metodo_pago, 'amount' => $pago_con, 'referencia' => $_POST['referencia'] ?? null];
        }

        $total_tendered_pre = tender_efectivo_base($payment_list, $total);
        $cambio = max(0, round($total_tendered_pre - $total, 2));

        // Fetch Points Config
        $stmtPuntosCfg = $conn->query("SELECT * FROM configuracion_puntos LIMIT 1");
        $puntosCfg = $stmtPuntosCfg->fetch(PDO::FETCH_ASSOC);
        $valor_punto = 1.00;

        // Validation Loop
        $total_puntos_needed = 0;
        $terminal_refs = [];
        foreach ($payment_list as $pk => $p) {
            $m = $p['method'];
            $a = floatval($p['amount']);
            if (!in_array($m, $metodos_pago_validos, true)) {
                throw new NxUserError("Método de pago no válido.");
            }
            if ($a <= 0) {
                throw new NxUserError("Monto de pago inválido: cada forma de pago debe ser mayor a cero.");
            }
            $payment_list[$pk]['referencia'] = validar_pago_referenciado($m, $p['referencia'] ?? null);
            if ($m === 'credito' && !modulo_licenciado($conn, 'credito')) {
                throw new NxUserError("El pago a crédito no está incluido en tu plan.");
            }
            if ($m === 'puntos' && !modulo_licenciado($conn, 'puntos')) {
                throw new NxUserError("El pago con puntos no está incluido en tu plan.");
            }
            if ($m === 'vale' && !modulo_licenciado($conn, 'vales')) {
                throw new NxUserError("Los vales no están incluidos en tu plan.");
            }
            if (($m === 'credito' || $m === 'puntos') && !$cliente_id) {
                throw new NxUserError("Para pagos con Crédito o Puntos debe seleccionar un cliente.");
            }
            if ($m === 'puntos') {
                $total_puntos_needed += $a;
            }
            if ($m === 'tarjeta' && !empty($p['terminal_tx_id'])) {
                $t_tx_id = (int)$p['terminal_tx_id'];
                $forUpdate = ($conn->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') ? '' : ' FOR UPDATE';
                $stmtTx = $conn->prepare("SELECT id, monto, status, venta_id, provider_tx_id FROM pagos_terminal_tx WHERE id = ?" . $forUpdate);
                $stmtTx->execute([$t_tx_id]);
                $txData = $stmtTx->fetch(PDO::FETCH_ASSOC);
                if (!$txData) {
                    throw new NxUserError("Transacción de terminal no encontrada.");
                }
                if ($txData['status'] !== 'finished') {
                    throw new NxUserError("La transacción de terminal aún no está aprobada o fue cancelada.");
                }
                if ($txData['venta_id'] !== null) {
                    throw new NxUserError("La transacción de terminal ya fue usada en otra venta.");
                }
                if (nx_centavos_difieren((float)$txData['monto'], $a, 5)) {
                    throw new NxUserError("El monto reportado por la terminal no coincide.");
                }
                $pref = (string)($txData['provider_tx_id'] ?? '');
                $terminal_refs[$t_tx_id] = terminal_ref_marcar($pref);
            }
        }
        
        if ($total_puntos_needed > 0) {
            $stmtClient = $conn->prepare("SELECT puntos FROM clientes WHERE id = ?");
            $stmtClient->execute([$cliente_id]);
            $clientData = $stmtClient->fetch(PDO::FETCH_ASSOC);
            if (!$clientData || floatval($clientData['puntos']) < $total_puntos_needed) {
                throw new NxUserError("Saldo de puntos insuficiente (Requerido: $total_puntos_needed, Disponible: " . ($clientData ? $clientData['puntos'] : 0) . ").");
            }
        }

        // Comision por tarjeta: S sale de la configuracion y de los pagos, antes de
        // escribir nada. Un recargo que no coincide con la configuracion rechaza la
        // venta aqui, sin fila en ventas.
        $comision_cfg   = nx_comision_tarjeta_config($conn);
        $comision_total = nx_comision_tarjeta_pagos($comision_cfg, $payment_list)['total'];
        $comision_paga  = $comision_total > 0 ? $comision_cfg['paga'] : null;
        $comision_recargo = $comision_paga === 'cliente' ? $comision_total : 0.0;

        $estado_entrega = ($es_entrega_pendiente || $es_apartado) ? 'pendiente' : 'entregado';

        if (($es_apartado || $es_entrega_pendiente) && !$cliente_id) {
            throw new NxUserError("Un apartado o entrega pendiente requiere seleccionar un cliente.");
        }

        // Insert Venta. Audit T1: la idempotency_key entra en el INSERT; si
        // una petición concurrente con la misma llave ya insertó, el índice
        // UNIQUE hace fallar este INSERT y el catch lo trata como venta ya
        // registrada.
        $corte_abierto = corte_abierto_id($conn, pos_caja_id(), (int) $_SESSION['user_id']);
        $stmt = $conn->prepare("INSERT INTO ventas (usuario_id, cliente_id, total, metodo_pago, pago_con, cambio, estado, detalles_pago, estado_entrega, idempotency_key, sesion_id, caja_id, corte_id, comision_tarjeta, comision_tarjeta_paga, fecha) VALUES (?, ?, ?, ?, ?, ?, 'completada', ?, ?, ?, ?, ?, ?, ?, ?, NOW())");
        $stmt->execute([$_SESSION['user_id'], $cliente_id, $total, $metodo_pago, $pago_con, $cambio, $detalles_pago, $estado_entrega, $idem_supported ? $idempotency_key : null, $caja_sesion_id, pos_caja_id(), $corte_abierto, $comision_total, $comision_paga]);
        $venta_id = $conn->lastInsertId();

        require_once __DIR__ . '/../includes/sync/poblar_uid.php';
        try {
            $venta_uid = nx_sync_poblar_uid($conn, 'ventas', (int) $venta_id);
            require_once __DIR__ . '/../includes/sync/log.php';
            require_once __DIR__ . '/../includes/sync/emision.php';
            nx_sync_log_registrar($conn, 'ventas', $venta_uid, 'insert', [
                'usuario_uid'    => nx_sync_uid_de($conn, 'usuarios', (int) $_SESSION['user_id']),
                'cliente_uid'    => nx_sync_uid_de($conn, 'clientes', $cliente_id ? (int) $cliente_id : null),
                'total'          => (float) $total,
                'metodo_pago'    => $metodo_pago,
                'estado'         => 'completada',
                'estado_entrega' => $estado_entrega,
                'fecha'          => date('Y-m-d H:i:s'),
            ] + nx_sync_venta_comision_campos((float) $comision_total, $comision_paga));
        } catch (\Throwable $e) {
            error_log('sync venta event: ' . $e->getMessage());
        }

        if ($es_apartado) {
            $plazo_meses = isset($_POST['apartado_plazo_meses']) ? intval($_POST['apartado_plazo_meses']) : 1;
            if ($plazo_meses < 1) $plazo_meses = 1;
            if ($plazo_meses > 36) $plazo_meses = 36;
            $fecha_vencimiento = fecha_hoy_local('Y-m-d', '+' . $plazo_meses . ' month');

            $stmtApartado = $conn->prepare("INSERT INTO apartados (venta_id, plazo_meses, fecha_vencimiento, estado, created_at) VALUES (?, ?, ?, 'pendiente', NOW())");
            $stmtApartado->execute([$venta_id, $plazo_meses, $fecha_vencimiento]);
        }

        $total_tendered = tender_efectivo_base($payment_list, $total);
        $change_remaining = max(0, round($total_tendered - $total, 2));
        
        $stmt_payment = $conn->prepare("INSERT INTO pagos_ventas (venta_id, metodo_pago, monto, referencia, created_at) VALUES (?, ?, ?, ?, NOW())");
        require_once __DIR__ . '/../includes/sync/emision.php';
        $registrar_pago = function (string $metodo, float $monto, $referencia) use ($conn, $stmt_payment, $venta_id) {
            $stmt_payment->execute([$venta_id, $metodo, $monto, $referencia]);
            nx_sync_emitir_pago($conn, (int) $conn->lastInsertId(), [
                'venta_id'    => (int) $venta_id,
                'metodo_pago' => $metodo,
                'monto'       => $monto,
                'referencia'  => $referencia,
            ]);
        };
        $puntos_usados_total = 0;
        $monto_credito_total = 0;
        $vale_remanente = null;
        $cubierto = 0.0;

        foreach ($payment_list as $p) {
            $method = $p['method'];
            $amount = floatval($p['amount']);

            // Adjust for change (attributed to cash)
            if ($method === 'efectivo' && $change_remaining > 0) {
                if ($amount >= $change_remaining) {
                    $amount -= $change_remaining;
                    $change_remaining = 0;
                } else {
                    $change_remaining -= $amount;
                    $amount = 0;
                }
            }

            if ($method === 'vale') {
                $vale_pid = isset($p['vale_id']) ? (int)$p['vale_id'] : 0;
                $forUpdate = ($conn->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') ? '' : ' FOR UPDATE';
                $stV = $conn->prepare("SELECT * FROM vales WHERE id = ?" . $forUpdate);
                $stV->execute([$vale_pid]);
                $valeRow = $stV->fetch(PDO::FETCH_ASSOC);
                if (!$valeRow || !vale_esta_vigente($valeRow)) {
                    throw new NxUserError("Vale inválido, vencido o sin saldo suficiente.");
                }
                $restante = max(0, round($total - $cubierto, 2));
                $aplicado = min($amount, (float)$valeRow['saldo'], $restante);
                if ($aplicado <= 0.009) {
                    throw new NxUserError("El vale no aplica: la venta ya está cubierta.");
                }
                $registrar_pago($method, round($aplicado, 2), null);
                $cubierto = round($cubierto + $aplicado, 2);
                $conn->prepare("INSERT INTO vale_redenciones (vale_id, venta_id, monto, fecha) VALUES (?, ?, ?, NOW())")
                     ->execute([$vale_pid, $venta_id, round($aplicado, 2)]);
                $sobra = round((float)$valeRow['saldo'] - $aplicado, 2);
                $stZeroVale = $conn->prepare("UPDATE vales SET saldo = 0, estado = 'usado' WHERE id = ? AND estado = 'vigente' AND saldo >= ?");
                $stZeroVale->execute([$vale_pid, round($aplicado, 2)]);
                if ($stZeroVale->rowCount() === 0) {
                    throw new NxUserError("Vale inválido, vencido o sin saldo suficiente.");
                }
                if ($sobra > 0.009) {
                    $vale_remanente = emitir_vale($conn, [
                        'origen_venta_id' => (int)$valeRow['origen_venta_id'],
                        'cliente_id' => $valeRow['cliente_id'],
                        'monto' => $sobra,
                        'descuento_porcentaje' => 0,
                        'fecha_expiracion' => $valeRow['fecha_expiracion'],
                        'vale_padre_id' => $vale_pid,
                        'origen_devolucion_id' => $valeRow['origen_devolucion_id'] ?? null,
                        'usuario_id' => (int)$_SESSION['user_id'],
                    ]);
                }
                continue;
            }

            if ($method === 'credito' || $method === 'puntos') {
                $restante_venta = max(0, round($total - $cubierto, 2));
                if ($amount > $restante_venta) {
                    $amount = $restante_venta;
                }
            }

            if ($amount > 0.009) {
                $ref_pago = $p['referencia'] ?? null;
                if ($method === 'tarjeta' && !empty($p['terminal_tx_id'])) {
                    $ref_pago = $terminal_refs[(int)$p['terminal_tx_id']] ?? $ref_pago;
                }
                $registrar_pago($method, (float) $amount, $ref_pago);
                $cubierto = round($cubierto + $amount, 2);

                if ($method === 'tarjeta' && !empty($p['terminal_tx_id'])) {
                    $t_tx_id = (int)$p['terminal_tx_id'];
                    $conn->prepare("UPDATE pagos_terminal_tx SET venta_id = ? WHERE id = ?")->execute([$venta_id, $t_tx_id]);
                }

                if ($method === 'credito') {
                    $monto_credito_total += $amount;
                }

                if ($method === 'puntos') {
                     $stmtDed = $conn->prepare("UPDATE clientes SET puntos = puntos - ? WHERE id = ? AND puntos >= ?");
                     $stmtDed->execute([$amount, $cliente_id, $amount]);
                     if ($stmtDed->rowCount() === 0) {
                         throw new NxUserError("Saldo de puntos insuficiente para completar el pago.");
                     }
                     $puntos_usados_total += $amount;
                }
            }
        }
        
        if (!$es_apartado && $cubierto + 0.009 < $total) {
            throw new NxUserError("Pago insuficiente: la venta no queda cubierta (faltan $" . number_format($total - $cubierto, 2) . ").");
        }

        if ($es_apartado && $cubierto < 0.01) {
            throw new NxUserError("Un apartado requiere un abono inicial mayor a \$0.00.");
        }

        // Registrar cambio entregado como flujo negativo de efectivo
        // Esto cubre casos donde se da cambio de un pago no-efectivo (ej. cheque)
        // o cuando el cálculo de cambio excedió el monto en efectivo recibido
        if ($change_remaining > 0.009) {
             $stmt_payment->execute([$venta_id, 'efectivo', -$change_remaining, null]);
        }
        
        // Single Credit Record
        if ($monto_credito_total > 0 && $cliente_id) {
             $exceso_limite = nx_cxc_limite_credito_verificar($conn, (int) $cliente_id, (float) $monto_credito_total, nx_cxc_puede_exceder_limite());
             if ($exceso_limite !== null) {
                 audit_log('credito.limite_excedido_autorizado', 'ventas', $venta_id, $exceso_limite + [
                     'origen'     => 'venta',
                     'cliente_id' => (int) $cliente_id,
                     'usuario_id' => $_SESSION['user_id'] ?? null,
                 ]);
             }
             $fecha_limite = nx_venta_fecha_limite_credito($conn, (int) $cliente_id);

             crear_credito($conn, $venta_id, (int) $cliente_id, $monto_credito_total, $_SESSION['user_id'] ?? null, $fecha_limite);
        }

        if ($es_apartado) {
            apartado_sincronizar_estado($conn, (int) $venta_id);
        }

        // Update puntos_usados
        if ($puntos_usados_total > 0) {
             $conn->prepare("UPDATE ventas SET puntos_usados = ? WHERE id = ?")->execute([$puntos_usados_total, $venta_id]);
        }

        // Points Earning Logic
        // Earn on amount paid by money (Total - Puntos Used). El recargo por tarjeta que
        // paga el cliente no es compra: no da puntos.
        $monto_para_puntos = $total - $puntos_usados_total - $comision_recargo;
        
        if ($cliente_id && !$es_apartado && $monto_para_puntos > 0) {
            try {
                if ($puntosCfg && isset($puntosCfg['habilitado']) && $puntosCfg['habilitado']) {
                    $puntos_ganados = 0;
                    $tipo = $puntosCfg['tipo_acumulacion'] ?? 'porcentaje';
                    
                    if ($tipo === 'monto_fijo') {
                        $monto_req = floatval($puntosCfg['monto_para_punto'] ?? 0);
                        $puntos_otorgar = floatval($puntosCfg['puntos_otorgados'] ?? 0);
                        
                        if ($monto_req > 0 && $puntos_otorgar > 0) {
                            $bloques = floor($monto_para_puntos / $monto_req);
                            $puntos_ganados = $bloques * $puntos_otorgar;
                        }
                    } else {
                        // Default to porcentaje
                        $porcentaje = floatval($puntosCfg['porcentaje_compra'] ?? 0);
                        if ($porcentaje > 0) {
                            $puntos_ganados = $monto_para_puntos * ($porcentaje / 100);
                        }
                    }

                    $puntos_ganados = round($puntos_ganados, 2);
                    
                    if ($puntos_ganados > 0) {
                        $stmtUpd = $conn->prepare("UPDATE clientes SET puntos = puntos + ? WHERE id = ?");
                        $stmtUpd->execute([$puntos_ganados, $cliente_id]);
                        
                        $stmtLog = $conn->prepare("UPDATE ventas SET puntos_ganados = ? WHERE id = ?");
                        $stmtLog->execute([$puntos_ganados, $venta_id]);
                    }
                }
            } catch (Exception $e) {
                error_log(LOG_BRAND_PREFIX . ' puntos ganados de la venta ' . $venta_id . ': ' . $e->getMessage());
            }
        }

        // Insert Details and Update Stock
        $stmt_prod_lote = $conn->prepare("SELECT costo, maneja_lotes FROM productos WHERE id = ?");
        $stmt_vlc = $conn->prepare("INSERT INTO venta_lote_consumo (venta_id, detalle_id, lote_id, cantidad, costo_unitario) VALUES (?, ?, ?, ?, ?)");

        $detalle_cols = ['venta_id', 'producto_id', 'nombre_producto', 'cantidad', 'precio_unitario', 'subtotal', 'promo_info', 'cantidad_entregada', 'nivel_precio',
                         'base_gravable', 'iva_importe', 'ieps_importe', 'tasa_iva', 'objeto_impuesto', 'iva_exento', 'costo_unitario', 'comision_tarjeta'];
        $detalle_ph  = implode(', ', array_fill(0, count($detalle_cols), '?'));
        $stmt_detail = $conn->prepare("INSERT INTO detalle_ventas (" . implode(', ', $detalle_cols) . ") VALUES ($detalle_ph)");

        $stmt_prod_tax  = $conn->prepare("SELECT tasa_iva, iva_exento, tasa_ieps, objeto_impuesto FROM productos WHERE id = ?");
        $venta_subtotal = 0.0;
        $venta_iva      = 0.0;
        $venta_ieps     = 0.0;

        $stmt_prod_price = $conn->prepare("SELECT id, nombre, precio, precio2, precio3, categoria FROM productos WHERE id = ?");
        $suma_lineas_server = 0.0;

        $autoridad = nx_venta_autoridad_precios($conn, (int) $venta_id, $override_presencial);
        $override_valido    = $autoridad['override_valido'];
        $puede_descuento    = $autoridad['puede_descuento'];
        $puede_nivel_precio = $autoridad['puede_nivel'];
        $nivel_cliente      = nx_cliente_nivel_precio($conn, $cliente_id);
        // Promociones ilegibles: la venta con descuento se rechaza como siempre, antes de
        // decidir lineas; la bandeja no la convierte en "pide autorizacion".
        nx_venta_promos_ilegibles_rechazar($cart, $autoridad);
        // Descuento sobre el techo de promociones o nivel ajeno al cliente, sin la llave:
        // una sola decision para toda la venta, la misma funcion que arma la solicitud de
        // la bandeja. Sin solicitud se contesta REQUIERE_AUTORIZACION; con ella se gasta
        // aqui, dentro de la transaccion de la venta (si la venta falla despues, vuelve).
        $lineas_privilegiadas = nx_venta_lineas_privilegiadas($conn, $cart, $nivel_cliente, $autoridad['promos'], $puede_descuento, $puede_nivel_precio);
        $autorizado_remoto = null;
        if ($lineas_privilegiadas) {
            $solicitud_id = isset($_POST['solicitud_id']) && is_numeric($_POST['solicitud_id']) ? (int) $_POST['solicitud_id'] : 0;
            if ($solicitud_id <= 0) {
                throw new NxAutorizacionRequerida('precio_venta', 'Esta venta lleva descuentos o precios que necesitan la autorización de un encargado.');
            }
            $autorizado_remoto = nx_autorizacion_consumir($conn, $solicitud_id, 'precio_venta',
                nx_aut_params_precio_venta($cliente_id, $lineas_privilegiadas), (int) $_SESSION['user_id'], 'ventas', (int) $venta_id);
        }
        $override_dependio = $override_valido && $autorizado_remoto === null
            && nx_venta_override_fue_necesario($conn, $cart, $nivel_cliente, nx_venta_autoridad_precios($conn, (int) $venta_id, null));
        $descuento_total_lineas = 0.0;
        $negativos = [];
        $stmt_stock_post = $conn->prepare("SELECT stock, nombre FROM productos WHERE id = ?");

        $entregas_al_vender = [];
        $lineas_diferidas_venta = [];

        // Precio y subtotal de cada linea ANTES de la comision por tarjeta: el reparto
        // necesita todas las lineas antes de escribir la primera, y va despues del
        // chequeo de privilegios para que un recargo nunca parezca cambio de precio.
        $lineas_venta = [];
        foreach ($cart as $cart_idx => $item) {
            $discount   = isset($item['discount'])   ? floatval($item['discount'])   : 0;
            $promoLabel = isset($item['promoLabel']) ? $item['promoLabel']            : null;

            $isGeneric = !empty($item['isGeneric']) || (isset($item['id']) && strpos((string)$item['id'], 'gen') === 0);

            $price    = isset($item['price']) ? floatval($item['price']) : 0;
            $cantidad = isset($item['qty'])   ? floatval($item['qty'])   : 1;

            if ($cantidad <= 0) {
                continue;
            }

            $nombre_producto = isset($item['nombre']) ? $item['nombre'] : null;
            $nivel_precio = null;
            if (isset($item['priceLevel']) && in_array($item['priceLevel'], ['p1','p2','p3'], true)) {
                $nivel_precio = $item['priceLevel'];
            }

            $prod_id = $isGeneric ? null : intval($item['id'] ?? 0);

            if (!$isGeneric && $prod_id) {
                $stmt_prod_price->execute([$prod_id]);
                $prow = $stmt_prod_price->fetch(PDO::FETCH_ASSOC);
                if (!$prow) {
                    throw new NxUserError("Producto inválido en el carrito (#$prod_id).");
                }
                $price = nx_venta_precio_nivel($prow, $nivel_precio);
            }

            if ($discount < 0) { $discount = 0; }
            if ($discount > $price * $cantidad) { $discount = $price * $cantidad; }

            $subtotal = ($price * $cantidad) - $discount;
            if ($subtotal < 0) { $subtotal = 0; }

            $lineas_venta[$cart_idx] = [
                'discount' => $discount, 'promoLabel' => $promoLabel, 'isGeneric' => $isGeneric,
                'price' => $price, 'cantidad' => $cantidad, 'nombre_producto' => $nombre_producto,
                'nivel_precio' => $nivel_precio, 'prod_id' => $prod_id, 'subtotal' => $subtotal,
            ];
        }

        $comision_lineas = nx_comision_tarjeta_repartir(
            array_map(function ($lv) { return $lv['subtotal']; }, $lineas_venta),
            $comision_total
        );

        foreach ($lineas_venta as $cart_idx => $lv) {
            $discount        = $lv['discount'];
            $promoLabel      = $lv['promoLabel'];
            $isGeneric       = $lv['isGeneric'];
            $price           = $lv['price'];
            $cantidad        = $lv['cantidad'];
            $nombre_producto = $lv['nombre_producto'];
            $nivel_precio    = $lv['nivel_precio'];
            $prod_id         = $lv['prod_id'];
            $subtotal        = $lv['subtotal'];

            $descuento_total_lineas += $discount;

            // La comision siempre es costo de la linea; en modo cliente ademas sube su
            // subtotal antes del snapshot fiscal, para que IVA/IEPS/exento la sigan.
            $comision_linea = $comision_lineas[$cart_idx];
            if ($comision_paga === 'cliente') {
                $subtotal += $comision_linea;
            }
            $suma_lineas_server += $subtotal;

            $cantidad_entregada_inicial = ($es_apartado || $es_entrega_pendiente) ? 0 : $cantidad;

            if (!$isGeneric && $prod_id) {
                $stK = $conn->prepare("SELECT p.tipo, k.vigencia_inicio, k.vigencia_fin FROM productos p LEFT JOIN kits_venta k ON k.producto_id = p.id WHERE p.id = ?");
                $stK->execute([$prod_id]);
                $krow = $stK->fetch(PDO::FETCH_ASSOC);
                if ($krow && $krow['tipo'] === 'kit') {
                    $hoy = fecha_hoy_local('Y-m-d');
                    $iniBad = !empty($krow['vigencia_inicio']) && $hoy < $krow['vigencia_inicio'];
                    $finBad = !empty($krow['vigencia_fin'])    && $hoy > $krow['vigencia_fin'];
                    if ($iniBad || $finBad) {
                        throw new NxUserError("El kit \"" . ($nombre_producto ?: ('#' . $prod_id)) . "\" está fuera de vigencia.");
                    }
                    $promoLabel = 'KIT';
                }
            }

            $fila = [$venta_id, $prod_id, $nombre_producto, $cantidad, $price, $subtotal, $promoLabel, $cantidad_entregada_inicial, $nivel_precio];
            $fiscal = nx_venta_desglose_linea($stmt_prod_tax, $prod_id, $subtotal);
            array_push($fila, $fiscal['base'], $fiscal['iva'], $fiscal['ieps'], $fiscal['tasa'], $fiscal['obj'], $fiscal['exento']);
            $venta_subtotal += $fiscal['base']; $venta_iva += $fiscal['iva']; $venta_ieps += $fiscal['ieps'];
            $costo_unitario_linea = null;
            $capas_consumo = [];
            $es_diferido = $es_apartado || $es_entrega_pendiente;
            if (!$isGeneric && $prod_id) {
                $stmt_prod_lote->execute([$prod_id]);
                $pl = $stmt_prod_lote->fetch(PDO::FETCH_ASSOC);
                $costo_base = $pl ? (float)$pl['costo'] : 0.0;
                if (!$es_diferido && $pl && (int)$pl['maneja_lotes'] === 1) {
                    $fifo = consumir_fifo($conn, $prod_id, $cantidad);
                    $costo_total_linea = $fifo['costo_total'] + ($fifo['faltante'] * $costo_base);
                    $capas_consumo = $fifo['capas'];
                    $costo_unitario_linea = $cantidad > 0 ? $costo_total_linea / $cantidad : 0.0;
                } else {
                    $costo_unitario_linea = $costo_base;
                }
            }
            $fila[] = $costo_unitario_linea;
            $fila[] = $comision_linea;

            $stmt_detail->execute($fila);
            $detalle_id_linea = (int) $conn->lastInsertId();

            if ($es_diferido) {
                $lineas_diferidas_venta[] = ['detalle_id' => $detalle_id_linea, 'pendiente' => $cantidad];
                $entregar_ahora = isset($entregas_iniciales[$cart_idx]) ? floatval($entregas_iniciales[$cart_idx]) : 0.0;
                if ($entregar_ahora > 0) {
                    if ($entregar_ahora > $cantidad) {
                        $entregar_ahora = $cantidad;
                    }
                    $entregas_al_vender[] = ['detalle_id' => $detalle_id_linea, 'cantidad' => $entregar_ahora];
                }
            }

            if (!empty($capas_consumo)) {
                $detalle_id = $detalle_id_linea;
                foreach ($capas_consumo as $cap) {
                    $stmt_vlc->execute([$venta_id, $detalle_id, $cap['lote_id'], $cap['cantidad'], $cap['costo_unitario']]);
                }
            }

            if (!$isGeneric) {
                if ($es_diferido) {
                    if (!reservar_stock_diferido($conn, $prod_id, $cantidad, !$permitir_negativos)) {
                        $label = ($nombre_producto !== null && $nombre_producto !== '') ? $nombre_producto : ('producto #' . $prod_id);
                        throw new NxUserError("No hay existencia suficiente para apartar \"$label\": el stock disponible ya está vendido o reservado.");
                    }
                } else {
                    $hojas_venta = [];
                    $ctx_venta = ['doc_tipo' => 'venta', 'doc_id' => (int) $venta_id, 'usuario_id' => (int) ($_SESSION['user_id'] ?? 0)];
                    $capas_venta = !empty($capas_consumo)
                        ? capas_baja_ledger($capas_consumo, (float) ($fifo['faltante'] ?? 0), (float) $costo_base)
                        : null;
                    if (!descontar_stock_venta($conn, $prod_id, $cantidad, !$permitir_negativos, 0, $hojas_venta, $capas_venta, $ctx_venta)) {
                        $label = ($nombre_producto !== null && $nombre_producto !== '') ? $nombre_producto : ('producto #' . $prod_id);
                        throw new NxUserError("Sin existencia disponible: \"$label\" no está en inventario o sus unidades están reservadas en apartados. Si lo necesitas vender, conviértelo a apartado.");
                    }
                    foreach ($hojas_venta as $hoja) {
                        $hoja_pid = (int) $hoja['producto_id'];
                        $stmt_stock_post->execute([$hoja_pid]);
                        $prow_stock = $stmt_stock_post->fetch(PDO::FETCH_ASSOC);
                        if ($prow_stock && (float) $prow_stock['stock'] < 0) {
                            $negativos[] = [
                                'producto_id' => $hoja_pid,
                                'nombre' => $prow_stock['nombre'],
                                'resultante' => (float) $prow_stock['stock'],
                            ];
                        }
                    }
                }
            }
        }

        if (!nx_venta_cuadra($suma_lineas_server, $total)) {
            throw new NxUserError("Descuadre de venta: el total ($" . number_format($total, 2) . ") no coincide con la suma de las líneas ($" . number_format($suma_lineas_server, 2) . ").");
        }

        if (!empty($entregas_al_vender)) {
            $saldo_al_vender = round($total - $cubierto, 2);
            $entrega_saldo_via_venta = null;

            if ($saldo_al_vender > 0.009
                && entrega_completaria_venta($lineas_diferidas_venta, $entregas_al_vender)) {
                $tienePermisoEntrega = function_exists('user_has_permission')
                    && user_has_permission('apartados.entregar_con_saldo');
                if (!entrega_con_saldo_autorizada(isAdmin(), $tienePermisoEntrega, $override_presencial, time())) {
                    throw new NxUserError(
                        'No puedes entregar el total con saldo pendiente de $'
                        . number_format($saldo_al_vender, 2)
                        . '. Cobra el resto, deja pendiente parte de la mercancía, o conviértelo a crédito.'
                    );
                }
                $entrega_saldo_via_venta = isAdmin() ? 'rol' : ($tienePermisoEntrega ? 'permiso' : 'override');
            }

            $res_entrega = aplicar_entrega_lineas($conn, $venta_id, $entregas_al_vender, $_SESSION['user_id'] ?? null);
            $estado_entrega = $res_entrega['nuevo_estado'];
            audit_log('entrega.parcial_al_vender', 'ventas', $venta_id, [
                'lineas'    => count($entregas_al_vender),
                'estado'    => $estado_entrega,
                'saldo'     => $saldo_al_vender,
                'saldo_via' => $entrega_saldo_via_venta,
                'cajero_id' => $_SESSION['user_id'] ?? null,
            ]);
        }

        // Insert Denominations
        if (isset($_POST['denomination_data'])) {
            $denominations = json_decode($_POST['denomination_data'], true);
            if (is_array($denominations) && count($denominations) > 0) {
                $stmt_denom = $conn->prepare("INSERT INTO ticket_denominaciones (venta_id, denominacion, cantidad, tipo, created_at) VALUES (?, ?, ?, ?, NOW())");
                foreach ($denominations as $amount => $count) {
                    if ($count > 0) {
                        $tipo = ($amount >= 20) ? 'billete' : 'moneda';
                        $stmt_denom->execute([$venta_id, $amount, $count, $tipo]);
                    }
                }
            }
        }

        $conn->prepare("UPDATE ventas SET subtotal = ?, iva_total = ?, ieps_total = ? WHERE id = ?")
             ->execute([round($venta_subtotal, 2), round($venta_iva, 2), round($venta_ieps, 2), $venta_id]);

        $conn->commit();

        if ($override_presencial !== null) {
            nx_override_presencial_consumir();
        }

        $negativos_por_pid = [];
        foreach ($negativos as $neg) {
            $negativos_por_pid[$neg['producto_id']] = $neg;
        }
        $negativos = array_values($negativos_por_pid);

        if ($descuento_total_lineas > 0.009) {
            audit_log('venta.descuento', 'ventas', (int) $venta_id, [
                'usuario_id'      => (int) $_SESSION['user_id'],
                'monto_descuento' => round($descuento_total_lineas, 2),
                'autorizado_por'  => $autorizado_remoto ?? ($override_dependio ? ($override_presencial['by'] ?? null) : null),
                'via'             => $autorizado_remoto !== null ? 'remota' : ($override_dependio ? 'presencial' : null),
            ]);
        }

        if (!empty($_POST['cotizacion_id']) && is_numeric($_POST['cotizacion_id'])) {
            try {
                cotizacion_marcar_convertida($conn, (int) $_POST['cotizacion_id'], (int) $venta_id);
            } catch (Throwable $e) {
                error_log(LOG_BRAND_PREFIX . ' marcar convertida: ' . $e->getMessage());
            }
        }

        $doc_urls = ['venta' => '', 'enganche' => ''];
        try {
            $doc_urls = nx_doc_urls_venta($conn, (int) $venta_id);
        } catch (Throwable $e) {
            error_log(LOG_BRAND_PREFIX . ' post-commit: sin doc_urls para la venta ' . (int) $venta_id . ': ' . $e->getMessage());
        }

        echo json_encode([
            'success' => true,
            'venta_id' => $venta_id,
            'vale_remanente' => $vale_remanente,
            'message' => $es_apartado ? 'Venta apartada registrada correctamente' : 'Venta registrada correctamente',
            'stock_negativo' => $negativos,
            'doc_urls' => $doc_urls,
        ]);
        
    } catch (Exception $e) {
        if ($conn->inTransaction()) {
            $conn->rollBack();
        }
        // Audit T1: si el INSERT chocó contra el índice UNIQUE de
        // idempotency_key, una petición concurrente con la misma llave ya
        // registró la venta. Es éxito: devolvemos su venta_id. La re-consulta
        // ve datos commiteados — encuentra la venta del rival, no la nuestra
        // (ya revertida por el rollBack de arriba).
        if ($idem_supported) {
            try {
                $dupId = nx_venta_id_por_llave($conn, $idempotency_key);
                if ($dupId !== null) {
                    $doc_urls = ['venta' => '', 'enganche' => ''];
                    try {
                        $doc_urls = nx_doc_urls_venta($conn, (int) $dupId);
                    } catch (Throwable $eDoc) { error_log(LOG_BRAND_PREFIX . ' sin doc_urls para la venta rival ' . (int) $dupId . ': ' . $eDoc->getMessage()); }

                    echo json_encode([
                        'success'   => true,
                        'venta_id'  => (int) $dupId,
                        'message'   => 'Venta ya registrada',
                        'duplicate' => true,
                        'doc_urls'  => $doc_urls,
                    ]);
                    exit;
                }
            } catch (Exception $e2) { error_log(LOG_BRAND_PREFIX . ' reconsulta idempotente tras el rollback, cae al manejo de error normal: ' . $e2->getMessage()); }
        }
        // Sprint 22.6: validaciones de negocio (throws line 60, 72) pasan al
        // cliente con su mensaje original; PDOException sería masking.
        $payload = ajax_error_payload($e);
        if ($e instanceof NxAutorizacionRequerida) {
            $payload['code'] = 'REQUIERE_AUTORIZACION';
            $payload['tipo'] = $e->tipo;
        }
        echo json_encode($payload);
    }
} else {
    echo json_encode(['success' => false, 'message' => 'Datos inválidos']);
}
