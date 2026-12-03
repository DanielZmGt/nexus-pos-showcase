<?php

require_once __DIR__ . '/sat_catalogos.php';
require_once __DIR__ . '/../impuestos.php';
require_once __DIR__ . '/notas_credito.php';

class CfdiBuilder
{
    public static function build_cfdi_from_venta(PDO $conn, int $ventaId, array $opts = []): array
    {
        $venta = self::fetchVenta($conn, $ventaId);
        if (!$venta) {
            throw new CfdiNoArmable('Venta no encontrada: ' . $ventaId);
        }
        $emisor  = self::fetchEmisor($conn);
        $cliente = !empty($venta['cliente_id']) ? self::fetchCliente($conn, (int) $venta['cliente_id']) : null;
        // La devolucion previa al timbrado se resta de cada concepto (fetchLineas(), por
        // renglon) y del total (meta_from_venta(), por venta). Lo que no resuelve a un
        // renglon de esta venta solo lo restaria el total: los conceptos sumarian mas.
        // $opts['antes_de']: el corte del timbrado (cfdi_timbrado_corte()); sin el, todo
        // lo devuelto hasta hoy.
        $antesDe = isset($opts['antes_de']) ? (string) $opts['antes_de'] : null;
        $sinRenglon = cfdi_nc_devuelto_sin_renglon($conn, $ventaId, $antesDe);
        if ($sinRenglon['lineas'] > 0) {
            throw new CfdiNoArmable(self::textoVentaConDevolucionSinRenglon($ventaId, $sinRenglon['lineas'], $sinRenglon['importe'], false));
        }
        $lineas  = self::fetchLineas($conn, $ventaId, $antesDe);
        if (!$lineas) {
            throw new CfdiNoArmable('Venta sin lineas: ' . $ventaId);
        }

        $items = [];
        foreach ($lineas as $l) {
            $items[] = self::buildItem($l);
        }

        $metodoPago = self::resolverMetodoPago($conn, $venta);
        $formaPago  = self::resolverFormaPago($conn, $venta, $metodoPago);
        $tieneRfc   = $cliente && !empty($cliente['rfc']);
        $uso = $tieneRfc
            ? (!empty($cliente['uso_cfdi_default']) ? $cliente['uso_cfdi_default'] : CFDI_USO_DEFAULT)
            : CFDI_USO_GLOBAL;

        $cfdi = [
            'customer'       => self::buildCustomer($cliente, $emisor),
            'items'          => $items,
            'payment_form'   => $formaPago,
            'payment_method' => $metodoPago,
            'use'            => $uso,
        ];
        if (!empty($emisor['serie_cfdi'])) {
            $cfdi['series'] = $emisor['serie_cfdi'];
        }
        return $cfdi;
    }

    // $yaSellada: la recuperacion de una global que el PAC ya sello solo rearma para leer
    // la forma de pago; el SAT ya tiene la global y no se niega por lo que hoy no cuadre.
    // $antesDe: el corte del timbrado (cfdi_timbrado_corte()); null = todo lo devuelto.
    public static function build_cfdi_global(PDO $conn, array $ventaIds, array $periodo, bool $yaSellada = false, ?string $antesDe = null): array
    {
        $emisor = self::fetchEmisor($conn);
        $items  = [];
        $formaVotos = [];
        foreach ($ventaIds as $vid) {
            $vid   = (int) $vid;
            if (!$yaSellada) {
                // Mismo motivo que en build_cfdi_from_venta(): lo devuelto que no resuelve
                // a un renglon de la venta no se resta de ningun concepto, y el folio entraria
                // a la global por su valor completo, sin nota de credito que lo compense.
                $sinRenglon = cfdi_nc_devuelto_sin_renglon($conn, $vid, $antesDe);
                if ($sinRenglon['lineas'] > 0) {
                    throw new CfdiNoArmable(self::textoVentaConDevolucionSinRenglon($vid, $sinRenglon['lineas'], $sinRenglon['importe'], true));
                }
            }
            $venta = self::fetchVenta($conn, $vid);
            if ($venta) {
                if (self::resolverMetodoPago($conn, $venta) === 'PPD') {
                    throw new CfdiNoArmable('La factura global no admite ventas a credito (PPD); se facturan individualmente.');
                }
                $formaVenta = self::resolverFormaPago($conn, $venta, 'PUE');
                // La forma de la global la decide lo que cada folio DECLARA: su neto de
                // lo devuelto antes del timbrado, el mismo que sus conceptos y su cuadre
                // (cfdi_nc_total_neto()). Con el bruto, una venta en efectivo casi toda
                // devuelta ganaba la forma a una con tarjeta que declara mas.
                $peso = cfdi_nc_total_neto($conn, $vid, (float) ($venta['total'] ?? 0), $antesDe);
                $formaVotos[$formaVenta] = ($formaVotos[$formaVenta] ?? 0) + ($peso > 0 ? $peso : 1);
            }
            foreach (self::grupos_global_de_venta($conn, $vid, $antesDe) as $grupo) {
                $items[] = self::buildGlobalItem($vid, $grupo);
            }
        }
        if (!$items) {
            throw new CfdiNoArmable('Factura global sin lineas');
        }

        $metodoPago = 'PUE';
        $formaPago  = '01';
        if ($formaVotos) {
            arsort($formaVotos);
            $formaPago = (string) array_key_first($formaVotos);
        }

        $cfdi = [
            'customer'       => self::buildCustomer(null, $emisor),
            'items'          => $items,
            'payment_form'   => $formaPago,
            'payment_method' => $metodoPago,
            'use'            => CFDI_USO_GLOBAL,
            'global'         => [
                'periodicity' => cfdi_periodicidad_facturapi((string) ($periodo['periodicidad'] ?? '04')),
                'months'      => (string) ($periodo['meses'] ?? ''),
                'year'        => (int) ($periodo['anio'] ?? 0),
            ],
        ];
        if (!empty($emisor['serie_cfdi'])) {
            $cfdi['series'] = $emisor['serie_cfdi'];
        }
        return $cfdi;
    }

    public static function build_cfdi_from_pago(PDO $conn, int $abonoId, array $opts = []): array
    {
        $abono = self::fetchAbono($conn, $abonoId);
        if (!$abono) {
            throw new CfdiNoArmable('Abono no encontrado: ' . $abonoId);
        }
        $credito = self::fetchCredito($conn, (int) $abono['credito_id']);
        if (!$credito) {
            throw new CfdiNoArmable('Credito no encontrado para el abono: ' . $abonoId);
        }

        $facturaUuid = (string) ($opts['factura_uuid'] ?? '');
        if ($facturaUuid === '' && !empty($credito['venta_id'])) {
            $factura = self::fetchFacturaDeVenta($conn, (int) $credito['venta_id']);
            $facturaUuid = $factura['uuid'] ?? '';
        }
        if ($facturaUuid === '') {
            throw new CfdiNoArmable('El credito no tiene una factura PPD timbrada que referenciar (UUID faltante)');
        }

        $cliente = !empty($credito['cliente_id']) ? self::fetchCliente($conn, (int) $credito['cliente_id']) : null;
        $emisor  = self::fetchEmisor($conn);

        $montoPago    = round((float) $abono['monto'], 2);
        $formaPago    = cfdi_forma_pago_sat((string) ($abono['metodo_pago'] ?? ''));
        $totalDoc     = round((float) ($credito['monto_total'] ?? 0) - cfdi_nc_total_timbrado($conn, (int) ($credito['venta_id'] ?? 0)), 2);
        $pagadoPrevio = round(self::pagosPreviosCredito($conn, (int) $abono['credito_id'], $abonoId - 1), 2);
        $saldoAnt     = round($totalDoc - $pagadoPrevio, 2);
        $saldoIns     = round($saldoAnt - $montoPago, 2);
        $parcial      = self::numeroParcialidad($conn, (int) $abono['credito_id'], $abonoId);

        $taxesDR = self::impuestosDoctoRelacionado($conn, (int) $credito['venta_id'], $totalDoc, $montoPago);

        $related = [
            'uuid'         => $facturaUuid,
            'amount'       => $montoPago,
            'installment'  => $parcial,
            'last_balance' => max($saldoAnt, 0.0),
            'taxes'        => $taxesDR,
        ];

        return [
            'type'     => 'P',
            'customer' => self::buildCustomer($cliente, $emisor),
            'complements' => [[
                'type' => 'pago',
                'data' => [[
                    'payment_form'      => $formaPago,
                    'date'              => $opts['fecha'] ?? (function_exists('fecha_hoy_local') ? fecha_hoy_local('Y-m-d\TH:i:s') : gmdate('Y-m-d\TH:i:s')),
                    'related_documents' => [$related],
                ]],
            ]],
            'meta' => [
                'abono_id'       => $abonoId,
                'credito_id'     => (int) $abono['credito_id'],
                'factura_uuid'   => $facturaUuid,
                'forma_pago'     => $formaPago,
                'monto'          => $montoPago,
                'total_doc'      => $totalDoc,
                'saldo_anterior' => max($saldoAnt, 0.0),
                'saldo_insoluto' => max($saldoIns, 0.0),
                'parcialidad'    => $parcial,
            ],
        ];
    }

    public static function build_cfdi_from_devolucion(PDO $conn, int $devolucionId): array
    {
        return self::armarNotaDevolucion($conn, $devolucionId, false);
    }

    /**
     * Los datos que se guardan de una nota que el PAC YA sello (recuperacion de un sello
     * previo). No exige que todas las lineas de la devolucion resuelvan: esa exigencia es
     * para decidir si se timbra, y aqui ya se timbro; el SAT tiene ese CFDI y el registro
     * local tiene que reflejarlo. 'importe_devuelto' es el valor integro de las lineas
     * devueltas (SUM de devolucion_detalle.importe), para comparar con lo timbrado.
     */
    public static function meta_from_devolucion(PDO $conn, int $devolucionId): array
    {
        return self::armarNotaDevolucion($conn, $devolucionId, true)['meta'];
    }

    private static function armarNotaDevolucion(PDO $conn, int $devolucionId, bool $yaSellada): array
    {
        $st = $conn->prepare("SELECT * FROM devoluciones WHERE id = ?");
        $st->execute([$devolucionId]);
        $dev = $st->fetch(PDO::FETCH_ASSOC);
        if (!$dev) {
            throw new CfdiNoArmable('Devolucion no encontrada: ' . $devolucionId);
        }
        $ventaId = (int) $dev['venta_id'];
        $rel = cfdi_nc_relacionado($conn, $ventaId);
        if (!$rel) {
            throw new CfdiNoArmable('La venta ' . $ventaId . ' no tiene un CFDI timbrado con el que relacionar la nota de credito');
        }
        $lineas = self::fetchLineasDevolucion($conn, $devolucionId, !$yaSellada);
        if (!$lineas && !$yaSellada) {
            throw new CfdiNoArmable('Devolucion sin lineas: ' . $devolucionId);
        }

        $emisor   = self::fetchEmisor($conn);
        $venta    = self::fetchVenta($conn, $ventaId);
        $esGlobal = empty($rel['venta_id']) || (int) $rel['venta_id'] !== $ventaId;
        $cliente  = (!$esGlobal && !empty($venta['cliente_id'])) ? self::fetchCliente($conn, (int) $venta['cliente_id']) : null;
        $tieneRfc = $cliente && !empty($cliente['rfc']);

        $items = [];
        $total = 0.0;
        foreach ($lineas as $l) {
            $items[] = self::buildItem($l);
            $total  += (float) $l['subtotal'];
        }

        $formaPago = !empty($rel['forma_pago']) ? (string) $rel['forma_pago'] : '01';
        $uso       = $tieneRfc ? 'G02' : CFDI_USO_GLOBAL;
        $nota = [
            'type'              => 'E',
            'customer'          => self::buildCustomer($cliente, $emisor),
            'items'             => $items,
            'payment_form'      => $formaPago,
            'payment_method'    => 'PUE',
            'use'               => $uso,
            'related_documents' => [['relationship' => '03', 'documents' => [(string) $rel['uuid']]]],
            'meta' => [
                'devolucion_id'       => $devolucionId,
                'venta_id'            => $ventaId,
                'relacionado_cfdi_id' => (int) $rel['id'],
                'relacionado_uuid'    => (string) $rel['uuid'],
                'forma_pago'          => $formaPago,
                'metodo_pago'         => 'PUE',
                'uso_cfdi'            => $uso,
                'rfc_receptor'        => $tieneRfc ? strtoupper(trim((string) $cliente['rfc'])) : CFDI_RFC_GENERICO,
                'total'               => round($total, 2),
                'importe_devuelto'    => self::importeDevuelto($conn, $devolucionId),
            ],
        ];
        if (!empty($emisor['serie_cfdi'])) {
            $nota['series'] = $emisor['serie_cfdi'];
        }
        return $nota;
    }

    private static function impuestosDoctoRelacionado(PDO $conn, int $ventaId, float $totalDoc, float $montoPago): array
    {
        if ($ventaId <= 0 || $totalDoc <= 0.0) {
            return [];
        }
        $proporcion = $montoPago / $totalDoc;
        if ($proporcion <= 0.0) {
            return [];
        }

        $taxes = [];
        foreach (self::grupos_global_de_venta($conn, $ventaId) as $grupo) {
            if ($grupo['objImp'] === '01') {
                continue;
            }
            $importeInc = (float) $grupo['importe'];
            if ($importeInc <= 0.0) {
                continue;
            }
            $exento = !empty($grupo['exento']);
            $tasa   = $exento ? 0.0 : round((float) $grupo['tasa'], 6);
            $tasaIeps  = round((float) ($grupo['tasa_ieps'] ?? 0.0), 6);
            $desglose  = desglosar_iva_incluido($importeInc, $tasa, $exento, $tasaIeps);
            $base = round($desglose['base'] * $proporcion, 2);
            if ($base <= 0.0) {
                continue;
            }
            if ($exento) {
                $taxes[] = [
                    'base'        => $base,
                    'type'        => 'IVA',
                    'factor'      => 'Exento',
                    'rate'        => 0,
                    'withholding' => false,
                ];
                continue;
            }
            $taxes[] = [
                'base'        => $base,
                'type'        => 'IVA',
                'factor'      => 'Tasa',
                'rate'        => $tasa,
                'withholding' => false,
            ];
        }
        return $taxes;
    }

    private static function fetchAbono(PDO $conn, int $abonoId): ?array
    {
        $stmt = $conn->prepare("SELECT id, credito_id, venta_id, cliente_id, monto, metodo_pago, fecha FROM abonos_credito WHERE id = ?");
        $stmt->execute([$abonoId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private static function fetchCredito(PDO $conn, int $creditoId): ?array
    {
        $stmt = $conn->prepare("SELECT id, venta_id, cliente_id, monto_total, monto_pagado FROM creditos WHERE id = ?");
        $stmt->execute([$creditoId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private static function fetchFacturaDeVenta(PDO $conn, int $ventaId): ?array
    {
        $stmt = $conn->prepare("SELECT id, uuid FROM cfdi_emitidos WHERE venta_id = ? AND tipo <> 'egreso' AND estado = 'timbrado' AND uuid IS NOT NULL ORDER BY id DESC LIMIT 1");
        $stmt->execute([$ventaId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    // Si la venta tiene una factura PPD timbrada a la cual un REP puede
    // referirse. Es la regla por nota que aplica el armado del REP; la pantalla
    // de creditos la pregunta aqui en vez de escribir su propio SELECT. Una
    // falla de lectura se propaga: quien pregunta decide que hacer con ella.
    public static function venta_tiene_factura_ppd(PDO $conn, int $ventaId): bool
    {
        return (string) (self::fetchFacturaPpdDeVenta($conn, $ventaId)['uuid'] ?? '') !== '';
    }

    private static function fetchFacturaPpdDeVenta(PDO $conn, int $ventaId): array
    {
        $stmt = $conn->prepare("SELECT id, uuid FROM cfdi_emitidos WHERE venta_id = ? AND tipo <> 'egreso' AND estado = 'timbrado' AND metodo_pago = 'PPD' AND uuid IS NOT NULL ORDER BY id DESC LIMIT 1");
        $stmt->execute([$ventaId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    }

    // ¿Queda algun abono con REP por timbrar? Elegible: la regla de
    // fetchFacturaPpdDeVenta. Cubierto: su REP suelto o el de su grupo TIMBRADO
    // (rep_propio_de_abono / cfdi_rep_estado_de_abonos). Una falla se propaga.
    public static function hay_abono_sin_rep(PDO $conn): bool
    {
        $st = $conn->query("SELECT 1
                              FROM abonos_credito a
                              JOIN creditos c ON c.id = a.credito_id
                             WHERE a.monto > 0
                               AND EXISTS (SELECT 1 FROM cfdi_emitidos e
                                            WHERE e.venta_id = c.venta_id AND e.tipo <> 'egreso' AND e.estado = 'timbrado'
                                              AND e.metodo_pago = 'PPD' AND e.uuid IS NOT NULL)
                               AND NOT EXISTS (SELECT 1 FROM cfdi_rep r
                                                WHERE r.abono_id = a.id AND r.pago_grupo_id IS NULL AND r.estado = 'timbrado')
                               AND NOT EXISTS (SELECT 1 FROM cfdi_rep g
                                                WHERE a.pago_grupo_id IS NOT NULL AND g.pago_grupo_id = a.pago_grupo_id AND g.estado = 'timbrado')
                             LIMIT 1");
        return $st->fetchColumn() !== false;
    }

    private static function pagosPreviosCredito(PDO $conn, int $creditoId, int $hastaAbonoId): float
    {
        $stmt = $conn->prepare("SELECT COALESCE(SUM(monto),0) FROM abonos_credito WHERE credito_id = ? AND id <= ?");
        $stmt->execute([$creditoId, $hastaAbonoId]);
        return (float) $stmt->fetchColumn();
    }

    private static function numeroParcialidad(PDO $conn, int $creditoId, int $abonoId): int
    {
        $stmt = $conn->prepare("SELECT COUNT(*) FROM abonos_credito WHERE credito_id = ? AND id <= ?");
        $stmt->execute([$creditoId, $abonoId]);
        return (int) $stmt->fetchColumn();
    }

    public static function grupos_global_de_venta(PDO $conn, int $ventaId, ?string $antesDe = null): array
    {
        $grupos = [];
        foreach (self::fetchLineas($conn, $ventaId, $antesDe) as $l) {
            $objImp = !empty($l['objeto_impuesto']) ? $l['objeto_impuesto'] : '02';
            $exento = !empty($l['iva_exento_efectivo']);
            $tasa   = (float) $l['tasa_iva_efectiva'];
            if ($objImp === '01' || $exento) {
                $tasa = 0.0;
            }
            $tasaBp = (int) round($tasa * 10000);
            $key    = "{$objImp}|" . ($exento ? '1' : '0') . "|{$tasaBp}";
            if (!isset($grupos[$key])) {
                $grupos[$key] = ['objImp' => $objImp, 'exento' => $exento, 'tasa' => $tasaBp / 10000.0, 'importe' => 0.0];
            }
            $grupos[$key]['importe'] += round((float) $l['subtotal'], 2);
        }
        $out = [];
        foreach ($grupos as $grupo) {
            $grupo['importe'] = round($grupo['importe'], 2);
            $out[] = $grupo;
        }
        return $out;
    }

    public static function cuadre_global_por_venta(PDO $conn, array $ventaIds, ?string $antesDe = null): array
    {
        $out = [];
        foreach ($ventaIds as $vid) {
            $vid   = (int) $vid;
            $venta = self::fetchVenta($conn, $vid);
            if (!$venta) {
                continue;
            }
            $importeConcepto = 0.0;
            foreach (self::grupos_global_de_venta($conn, $vid, $antesDe) as $grupo) {
                $importeConcepto += (float) $grupo['importe'];
            }
            // Neto de lo devuelto antes del timbrado, como los conceptos
            // (fetchLineas()) y como la factura individual (meta_from_venta()).
            $out[$vid] = [
                'total_venta'      => cfdi_nc_total_neto($conn, $vid, (float) $venta['total'], $antesDe),
                'total_conceptos'  => round($importeConcepto, 2),
            ];
        }
        return $out;
    }

    public static function meta_from_venta(PDO $conn, int $ventaId, ?string $antesDe = null): array
    {
        $venta = self::fetchVenta($conn, $ventaId);
        if (!$venta) {
            throw new CfdiNoArmable('Venta no encontrada: ' . $ventaId);
        }
        $cliente    = !empty($venta['cliente_id']) ? self::fetchCliente($conn, (int) $venta['cliente_id']) : null;
        $metodoPago = self::resolverMetodoPago($conn, $venta);
        return [
            'forma_pago'   => self::resolverFormaPago($conn, $venta, $metodoPago),
            'metodo_pago'  => $metodoPago,
            'uso_cfdi'     => ($cliente && !empty($cliente['rfc']))
                ? (!empty($cliente['uso_cfdi_default']) ? $cliente['uso_cfdi_default'] : CFDI_USO_DEFAULT)
                : CFDI_USO_GLOBAL,
            'rfc_receptor' => ($cliente && !empty($cliente['rfc'])) ? strtoupper(trim($cliente['rfc'])) : CFDI_RFC_GENERICO,
            'total'        => cfdi_nc_total_neto($conn, $ventaId, (float) $venta['total'], $antesDe),
        ];
    }

    private static function buildCustomer(?array $cliente, array $emisor): array
    {
        if ($cliente && !empty($cliente['rfc'])) {
            $nombre = !empty($cliente['razon_social']) ? $cliente['razon_social'] : (string) ($cliente['nombre'] ?? '');
            $c = [
                'legal_name' => mb_strtoupper(trim($nombre)),
                'tax_id'     => strtoupper(trim((string) $cliente['rfc'])),
                'tax_system' => !empty($cliente['regimen_fiscal_sat']) ? $cliente['regimen_fiscal_sat'] : CFDI_REGIMEN_GENERICO,
                'address'    => ['zip' => !empty($cliente['codigo_postal']) ? $cliente['codigo_postal'] : (string) ($emisor['cp_emisor'] ?? '')],
            ];
            if (!empty($cliente['email'])) {
                $c['email'] = $cliente['email'];
            }
            return $c;
        }
        return [
            'legal_name' => 'PUBLICO EN GENERAL',
            'tax_id'     => CFDI_RFC_GENERICO,
            'tax_system' => CFDI_REGIMEN_GENERICO,
            'address'    => ['zip' => (string) ($emisor['cp_emisor'] ?? '')],
        ];
    }

    private static function taxFields(string $objImp, bool $exento, float $tasa): array
    {
        if ($objImp === '01') {
            return ['taxes' => [], 'tax_included' => false, 'taxability' => '01'];
        }
        if ($exento) {
            return ['taxes' => [['type' => 'IVA', 'factor' => 'Exento', 'rate' => 0]], 'tax_included' => true];
        }
        return ['taxes' => [['type' => 'IVA', 'rate' => $tasa, 'factor' => 'Tasa']], 'tax_included' => true];
    }

    private static function buildItem(array $l): array
    {
        $cantidad  = (float) $l['cantidad'];
        $precio    = (float) $l['precio_unitario'];
        $subtotal  = (float) $l['subtotal'];
        $comision  = (float) ($l['comision_tarjeta'] ?? 0);
        if ($comision > 0 && $cantidad > 0) {
            $bruto     = ($precio * $cantidad) + $comision;
            $precio    = round($bruto / $cantidad, 6);
            $descuento = round($bruto - $subtotal, 2);
        } else {
            $descuento = round(($precio * $cantidad) - $subtotal, 2);
        }

        $objImp = !empty($l['objeto_impuesto']) ? $l['objeto_impuesto'] : '02';

        $product = [
            'description'  => $l['descripcion'] !== '' ? $l['descripcion'] : '(sin descripcion)',
            'product_key'  => !empty($l['clave_sat']) ? $l['clave_sat'] : CFDI_CLAVE_SAT_GLOBAL,
            'unit_key'     => !empty($l['unidad_sat']) ? $l['unidad_sat'] : CFDI_UNIDAD_DEFAULT,
            'price'        => $precio,
            'tax_included' => true,
        ];
        $product = array_merge($product, self::taxFields($objImp, !empty($l['iva_exento_efectivo']), (float) $l['tasa_iva_efectiva']));

        $item = ['quantity' => $cantidad, 'product' => $product];
        if ($descuento > 0) {
            $item['discount'] = $descuento;
        }
        return $item;
    }

    private static function buildGlobalItem(int $vid, array $grupo): array
    {
        $product = [
            'description'  => "Venta · Folio {$vid}",
            'product_key'  => CFDI_CLAVE_SAT_GLOBAL,
            'unit_key'     => CFDI_UNIDAD_GLOBAL,
            'price'        => $grupo['importe'],
        ];
        $product = array_merge($product, self::taxFields($grupo['objImp'], $grupo['exento'], $grupo['tasa']));
        return ['quantity' => 1, 'product' => $product];
    }

    private static function resolverMetodoPago(PDO $conn, array $venta): string
    {
        if (cfdi_es_metodo_credito((string) ($venta['metodo_pago'] ?? ''))) {
            return 'PPD';
        }
        try {
            $stmt = $conn->prepare("SELECT COUNT(*) FROM pagos_ventas WHERE venta_id = ? AND LOWER(metodo_pago) = 'credito'");
            $stmt->execute([(int) $venta['id']]);
            if ((int) $stmt->fetchColumn() > 0) {
                return 'PPD';
            }
        } catch (Throwable $e) {
            error_log('CfdiBuilder::resolverMetodoPago(venta=' . ((int) ($venta['id'] ?? 0)) . ') no pudo leer los pagos: se timbra PUE: ' . $e->getMessage());
        }
        return 'PUE';
    }

    private static function resolverFormaPago(PDO $conn, array $venta, string $metodoPago): string
    {
        if ($metodoPago === 'PPD') {
            return '99';
        }
        $metodoVenta = (string) ($venta['metodo_pago'] ?? '');
        $formaVenta  = cfdi_forma_pago_sat($metodoVenta);
        try {
            $stmt = $conn->prepare("SELECT metodo_pago, SUM(monto) AS tot FROM pagos_ventas WHERE venta_id = ? GROUP BY metodo_pago ORDER BY tot DESC");
            $stmt->execute([(int) $venta['id']]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row && !empty($row['metodo_pago'])) {
                $formaPagos = cfdi_forma_pago_sat((string) $row['metodo_pago']);
                if ($formaPagos === '99' && cfdi_es_metodo_tarjeta($metodoVenta)) {
                    return $formaVenta;
                }
                return $formaPagos;
            }
        } catch (Throwable $e) {
            error_log('CfdiBuilder::resolverFormaPago(venta=' . ((int) ($venta['id'] ?? 0)) . ') no pudo leer los pagos: se timbra la forma de la venta: ' . $e->getMessage());
        }
        return $formaVenta;
    }

    private static function fetchVenta(PDO $conn, int $ventaId): ?array
    {
        $stmt = $conn->prepare("SELECT id, cliente_id, total, metodo_pago, fecha, subtotal, iva_total FROM ventas WHERE id = ?");
        $stmt->execute([$ventaId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    private static function fetchEmisor(PDO $conn): array
    {
        try {
            $stmt = $conn->query("SELECT rfc_emisor, regimen_emisor, cp_emisor, razon_social_emisor, serie_cfdi FROM configuracion WHERE id = 1");
            $row  = $stmt ? $stmt->fetch(PDO::FETCH_ASSOC) : null;
            return $row ?: [];
        } catch (Throwable $e) {
            error_log('CfdiBuilder::fetchEmisor no pudo leer configuracion: el CFDI se arma sin datos de emisor: ' . $e->getMessage());
            return [];
        }
    }

    private static function fetchCliente(PDO $conn, int $clienteId): ?array
    {
        $stmt = $conn->prepare("SELECT id, nombre, rfc, razon_social, regimen_fiscal_sat, codigo_postal, uso_cfdi_default, email FROM clientes WHERE id = ?");
        $stmt->execute([$clienteId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    private static function fetchLineas(PDO $conn, int $ventaId, ?string $antesDe = null): array
    {
        $sql = "SELECT dv.id AS linea_id, dv.cantidad, dv.precio_unitario, dv.subtotal, dv.nombre_producto,
                       dv.comision_tarjeta AS comision, v.comision_tarjeta_paga AS comision_paga,
                       dv.tasa_iva AS snap_tasa, dv.objeto_impuesto AS snap_obj,
                       p.nombre AS prod_nombre, p.clave_sat, p.unidad_sat,
                       p.tasa_iva AS prod_tasa, p.iva_exento AS prod_exento, p.objeto_impuesto AS prod_obj
                FROM detalle_ventas dv
                JOIN ventas v ON v.id = dv.venta_id
                LEFT JOIN productos p ON p.id = dv.producto_id
                WHERE dv.venta_id = ?
                ORDER BY dv.id ASC";
        $stmt = $conn->prepare($sql);
        $stmt->execute([$ventaId]);
        $filas = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $snapExento = nx_detalle_iva_exento_snapshot($conn, array_column($filas, 'linea_id'));
        $devuelto = cfdi_nc_devuelto_antes($conn, $ventaId, $antesDe);
        $out = [];
        foreach ($filas as $r) {
            $lineaId  = (int) $r['linea_id'];
            $cantidad = (float) $r['cantidad'];
            $subtotal = (float) $r['subtotal'];
            $comision = self::comisionDelCliente($r);
            if (!empty($devuelto[$lineaId])) {
                $restante = round($cantidad - (float) $devuelto[$lineaId], 4);
                if ($restante <= 0.0001) {
                    continue;
                }
                $subtotal = round($subtotal / $cantidad * $restante, 2);
                $comision = round($comision / $cantidad * $restante, 2);
                $cantidad = $restante;
            }
            $out[] = array_merge(
                ['cantidad' => $cantidad, 'precio_unitario' => (float) $r['precio_unitario'], 'subtotal' => $subtotal, 'comision_tarjeta' => $comision],
                self::lineaFiscal($r, $snapExento)
            );
        }
        return $out;
    }

    private static function importeDevuelto(PDO $conn, int $devolucionId): float
    {
        $st = $conn->prepare("SELECT COALESCE(SUM(importe), 0) FROM devolucion_detalle WHERE devolucion_id = ?");
        $st->execute([$devolucionId]);
        $importe = round((float) $st->fetchColumn(), 2);
        $st->closeCursor();
        return $importe;
    }

    private static function fetchLineasDevolucion(PDO $conn, int $devolucionId, bool $exigirCompletas = true): array
    {
        $sql = "SELECT dv.id AS linea_id, dd.cantidad, dv.precio_unitario, dd.importe AS subtotal, dv.nombre_producto,
                       dv.comision_tarjeta AS comision, v.comision_tarjeta_paga AS comision_paga, dv.cantidad AS cantidad_venta,
                       dv.tasa_iva AS snap_tasa, dv.objeto_impuesto AS snap_obj,
                       p.nombre AS prod_nombre, p.clave_sat, p.unidad_sat,
                       p.tasa_iva AS prod_tasa, p.iva_exento AS prod_exento, p.objeto_impuesto AS prod_obj
                FROM devolucion_detalle dd
                JOIN devoluciones d ON d.id = dd.devolucion_id
                JOIN detalle_ventas dv ON dv.id = dd.detalle_venta_id AND dv.venta_id = d.venta_id
                JOIN ventas v ON v.id = dv.venta_id
                LEFT JOIN productos p ON p.id = dv.producto_id
                WHERE dd.devolucion_id = ?
                ORDER BY dd.id ASC";
        $stmt = $conn->prepare($sql);
        $stmt->execute([$devolucionId]);
        $filas = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // El INNER JOIN es a proposito: sin el renglon de venta no hay precio ni snapshot
        // fiscal con que declarar la linea. Pero una linea que no resuelve, o que resuelve a
        // un renglon de OTRA venta (sin FK; datos heredados, migrados o espejados; la misma
        // regla que cfdi_nc_devuelto_sin_renglon()), no puede caerse callada: la nota saldria por
        // menos de lo devuelto. Si falta alguna, no se arma. Solo antes de timbrar: una nota
        // que el PAC ya sello se registra como se sello (meta_from_devolucion()).
        $st = $conn->prepare("SELECT COUNT(*) FROM devolucion_detalle WHERE devolucion_id = ?");
        $st->execute([$devolucionId]);
        $esperadas = (int) $st->fetchColumn();
        $st->closeCursor();
        if ($exigirCompletas && count($filas) < $esperadas) {
            throw new CfdiNoArmable(self::textoDevolucionIncompleta($devolucionId, $esperadas - count($filas), $esperadas));
        }

        $snapExento = nx_detalle_iva_exento_snapshot($conn, array_column($filas, 'linea_id'));
        $out = [];
        foreach ($filas as $r) {
            $comision = self::comisionDelCliente($r);
            $cantVenta = (float) $r['cantidad_venta'];
            if ($comision > 0 && $cantVenta > 0) {
                $comision = round($comision / $cantVenta * (float) $r['cantidad'], 2);
            }
            $out[] = array_merge(
                ['cantidad' => (float) $r['cantidad'], 'precio_unitario' => (float) $r['precio_unitario'], 'subtotal' => (float) $r['subtotal'], 'comision_tarjeta' => $comision],
                self::lineaFiscal($r, $snapExento)
            );
        }
        return $out;
    }

    private static function textoVentaConDevolucionSinRenglon(int $ventaId, int $lineas, float $importe, bool $enGlobal): string
    {
        $cuales = $lineas === 1 ? '1 línea devuelta' : $lineas . ' líneas devueltas';
        $texto = 'La venta #' . $ventaId . ' tiene ' . $cuales . ' antes de facturar ($' . number_format($importe, 2, '.', ',') . ') '
            . 'cuyo renglón de venta ya no está en la base de datos, así que no se puede restar de ningún concepto. '
            . 'Timbrar la factura así declararía conceptos por más del total de la venta. '
            . 'Exporta el diagnóstico desde Ayuda y mándalo a soporte antes de facturar esta venta.';
        if ($enGlobal) {
            $texto .= ' Mientras tanto, la factura global no se puede timbrar con ella: elige un rango de fechas que no la incluya.';
        }
        return $texto;
    }

    private static function textoDevolucionIncompleta(int $devolucionId, int $faltan, int $total): string
    {
        if ($faltan < $total) {
            $cuales = $faltan . ' de sus ' . $total . ' líneas';
        } elseif ($total === 1) {
            $cuales = 'su única línea';
        } else {
            $cuales = 'sus ' . $total . ' líneas';
        }
        return 'La devolución #' . $devolucionId . ' tiene ' . $cuales . ' sin su renglón de venta en la base de datos, '
            . 'y sin ese renglón no hay precio ni impuestos con qué declarar lo devuelto. '
            . 'Timbrar la nota así le declararía al SAT menos de lo que devolviste. '
            . 'Exporta el diagnóstico desde Ayuda y mándalo a soporte; mientras tanto, avísale a tu contador '
            . 'que esta devolución sigue sin nota de crédito.';
    }

    private static function comisionDelCliente(array $r): float
    {
        if (($r['comision_paga'] ?? null) !== 'cliente') {
            return 0.0;
        }
        return max(0.0, (float) ($r['comision'] ?? 0));
    }

    private static function lineaFiscal(array $r, array $snapExento): array
    {
        $lineaId = (int) $r['linea_id'];
        $tasa = $r['snap_tasa'];
        if ($tasa === null) {
            $tasa = $r['prod_tasa'];
        }
        if ($tasa === null) {
            $tasa = 0.16;
        }
        $obj = !empty($r['snap_obj']) ? $r['snap_obj'] : (!empty($r['prod_obj']) ? $r['prod_obj'] : '02');
        return [
            'descripcion'         => $r['nombre_producto'] ?: (string) ($r['prod_nombre'] ?? ''),
            'clave_sat'           => $r['clave_sat'] ?? null,
            'unidad_sat'          => $r['unidad_sat'] ?? null,
            'tasa_iva_efectiva'   => (float) $tasa,
            'iva_exento_efectivo' => array_key_exists($lineaId, $snapExento)
                ? $snapExento[$lineaId]
                : !empty($r['prod_exento']),
            'objeto_impuesto'     => $obj,
        ];
    }


    private static function relatedDocDeAbono(PDO $conn, array $abono, array $credito, string $facturaUuid): array
    {
        $abonoId      = (int) $abono['id'];
        $montoPago    = round((float) $abono['monto'], 2);
        $totalDoc     = round((float) ($credito['monto_total'] ?? 0) - cfdi_nc_total_timbrado($conn, (int) ($credito['venta_id'] ?? 0)), 2);
        $pagadoPrevio = round(self::pagosPreviosCredito($conn, (int) $abono['credito_id'], $abonoId - 1), 2);
        $saldoAnt     = round($totalDoc - $pagadoPrevio, 2);
        $saldoIns     = round($saldoAnt - $montoPago, 2);
        $parcial      = self::numeroParcialidad($conn, (int) $abono['credito_id'], $abonoId);
        $taxesDR      = self::impuestosDoctoRelacionado($conn, (int) $credito['venta_id'], $totalDoc, $montoPago);

        return [
            'related' => [
                'uuid'         => $facturaUuid,
                'amount'       => $montoPago,
                'installment'  => $parcial,
                'last_balance' => max($saldoAnt, 0.0),
                'taxes'        => $taxesDR,
            ],
            'meta' => [
                'abono_id'           => $abonoId,
                'credito_id'         => (int) $abono['credito_id'],
                'factura_uuid'       => $facturaUuid,
                'num_parcialidad'    => $parcial,
                'imp_saldo_ant'      => max($saldoAnt, 0.0),
                'imp_pagado'         => $montoPago,
                'imp_saldo_insoluto' => max($saldoIns, 0.0),
                'objeto_imp'         => $taxesDR ? '02' : '01',
            ],
        ];
    }

    // Que abonos de un pago agrupado entran en su REP: los de una nota cuya
    // venta tiene una factura PPD timbrada. Es LA regla: la usa el armado del
    // REP y la pantalla que decide si ofrecer "Timbrar REP" (pago_grupo_elegible),
    // para que la pantalla no ofrezca lo que el armado va a rechazar con 422.
    //
    // Un abono agrupado puede traer su propio REP suelto, de antes de que el REP
    // se ruteara por grupo. Esa fila es inalcanzable por el camino del abono
    // (cfdi_rep_timbrar_abono lo manda al grupo), asi que lo que diga no se
    // termina nunca por si solo. Por eso se clasifica (rep_propio_de_abono):
    //  - 'cubierto': su REP propio esta TIMBRADO. Ese pago ya se declaro y no
    //    entra al REP del grupo (seria un segundo complemento por el mismo
    //    dinero).
    //  - 'muerto': no hay REP propio, o el que hay se da por no declarado
    //    (cfdi_sql_muerto, cancelado, o 'pendiente' sin pac_id). Entra al REP
    //    del grupo. Ni el reclamo vencido ni el 'pendiente' prueban que el PAC
    //    no haya timbrado: un 'pendiente' escrito antes del reclamo (el REP
    //    suelto se insertaba 'pendiente' y llamaba al PAC sin pasar por
    //    'timbrando') es un proceso que murio durante la llamada al PAC, el
    //    mismo riesgo que un reclamo vencido. Es el trato que ya les daba el
    //    reintento, y cfdi_rep_propio_muerto_al_grupo deja el mismo rastro
    //    (cfdi.reclamo_vencido) para rastrear el doble si ocurrio.
    //  - 'sin_resolver': el REP propio tiene un sello del PAC sin confirmar, un
    //    reclamo vigente o una cancelacion en curso. No entra y el armado se
    //    niega: incluirlo puede declararlo dos veces y excluirlo puede no
    //    declararlo nunca. cfdi_rep_resolver_propios_de_grupo lo resuelve antes.
    // Una falla de lectura se propaga: quien pregunta decide que hacer con ella.
    public static function abonos_referenciables_de_pago_grupo(PDO $conn, string $pagoGrupoId): array
    {
        $stmt = $conn->prepare("SELECT id, credito_id, venta_id, cliente_id, monto, metodo_pago, fecha
                                FROM abonos_credito WHERE pago_grupo_id = ? ORDER BY id ASC");
        $stmt->execute([$pagoGrupoId]);
        $abonos = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $referenciables = [];
        $conRepPropio   = 0;
        $sinResolver    = [];
        foreach ($abonos as $abono) {
            $credito = self::fetchCredito($conn, (int) $abono['credito_id']);
            if (!$credito || empty($credito['venta_id'])) {
                continue;
            }
            $factura     = self::fetchFacturaPpdDeVenta($conn, (int) $credito['venta_id']);
            $facturaUuid = $factura['uuid'] ?? '';
            if ($facturaUuid === '') {
                continue;
            }
            $propio = self::rep_propio_de_abono($conn, (int) $abono['id']);
            if ($propio['clase'] === 'cubierto') {
                $conRepPropio++;
                continue;
            }
            if ($propio['clase'] === 'sin_resolver') {
                $sinResolver[] = ['abono' => $abono, 'filas' => $propio['filas']];
                continue;
            }
            $referenciables[] = ['abono' => $abono, 'credito' => $credito, 'factura_uuid' => $facturaUuid, 'propios_muertos' => $propio['filas']];
        }
        return ['abonos' => count($abonos), 'referenciables' => $referenciables, 'con_rep_propio' => $conRepPropio, 'sin_resolver' => $sinResolver];
    }

    // Clasifica los REP sueltos (pago_grupo_id NULL) de un abono agrupado; ver
    // abonos_referenciables_de_pago_grupo. 'filas' trae las filas que deciden
    // la clase, cada una con 'muerto' = cfdi_sql_muerto.
    public static function rep_propio_de_abono(PDO $conn, int $abonoId): array
    {
        $st = $conn->prepare("SELECT r.id, r.abono_id, r.estado, r.pac_id, r.rep_uuid, r.reclamado_at, r.reclamo_ficha, r.error_mensaje,
                                     CASE WHEN " . cfdi_sql_muerto('r') . " THEN 1 ELSE 0 END AS muerto
                                FROM cfdi_rep r WHERE r.abono_id = ? AND r.pago_grupo_id IS NULL ORDER BY r.id ASC");
        $st->execute([cfdi_reclamo_limite($conn), $abonoId]);
        $filas = $st->fetchAll(PDO::FETCH_ASSOC);
        $st->closeCursor();
        $sinResolver = [];
        $muertas     = [];
        foreach ($filas as $f) {
            $estado = (string) ($f['estado'] ?? 'pendiente');
            $pacId  = (string) ($f['pac_id'] ?? '');
            if ($estado === 'timbrado') {
                return ['clase' => 'cubierto', 'filas' => [$f]];
            }
            if ($estado === 'cancelado' || (int) $f['muerto'] === 1 || ($estado === 'pendiente' && $pacId === '')) {
                $muertas[] = $f;
                continue;
            }
            $sinResolver[] = $f;
        }
        if ($sinResolver) {
            return ['clase' => 'sin_resolver', 'filas' => $sinResolver];
        }
        return ['clase' => 'muerto', 'filas' => $muertas];
    }

    // Lo que la pantalla necesita para decir POR QUE un pago no lleva REP de
    // grupo, con la misma lectura que el armado: 'ppd' = abonos cuya nota tiene
    // factura PPD timbrada, 'con_rep_propio' = cuantos de esos ya se declararon
    // en su propio REP TIMBRADO, 'sin_resolver' = cuantos tienen un REP propio
    // sin terminar (se resuelve al pulsar Timbrar REP). Elegible = queda alguno
    // por declarar o por resolver. Una falla de lectura se propaga, igual que en
    // abonos_referenciables_de_pago_grupo.
    public static function pago_grupo_estado(PDO $conn, string $pagoGrupoId): array
    {
        $grupo = self::abonos_referenciables_de_pago_grupo($conn, $pagoGrupoId);
        $pendientes  = count($grupo['referenciables']);
        $sinResolver = count($grupo['sin_resolver']);
        return [
            'elegible'       => $pendientes + $sinResolver > 0,
            'ppd'            => $pendientes + $grupo['con_rep_propio'] + $sinResolver,
            'con_rep_propio' => $grupo['con_rep_propio'],
            'sin_resolver'   => $sinResolver,
        ];
    }

    public static function pago_grupo_elegible(PDO $conn, string $pagoGrupoId): bool
    {
        return self::pago_grupo_estado($conn, $pagoGrupoId)['elegible'];
    }

    public static function build_cfdi_from_pago_grupo(PDO $conn, string $pagoGrupoId, array $opts = []): array
    {
        $grupo = self::abonos_referenciables_de_pago_grupo($conn, $pagoGrupoId);
        if ($grupo['abonos'] === 0) {
            throw new CfdiNoArmable('Grupo de pago sin abonos: ' . $pagoGrupoId);
        }

        $related   = [];
        $metaDocs  = [];
        $cliente   = null;
        $formaPago = null;
        $montoRep  = 0.0;

        foreach ($grupo['referenciables'] as $ref) {
            $abono       = $ref['abono'];
            $credito     = $ref['credito'];
            $facturaUuid = $ref['factura_uuid'];
            $doc        = self::relatedDocDeAbono($conn, $abono, $credito, $facturaUuid);
            $related[]  = $doc['related'];
            $metaDocs[] = $doc['meta'];
            $montoRep  += (float) $doc['related']['amount'];
            if ($cliente === null && !empty($credito['cliente_id'])) {
                $cliente = self::fetchCliente($conn, (int) $credito['cliente_id']);
            }
            if ($formaPago === null) {
                $formaPago = cfdi_forma_pago_sat((string) ($abono['metodo_pago'] ?? ''));
            }
        }

        if ($grupo['sin_resolver']) {
            $ids = implode(', ', array_map(fn($x) => (string) $x['abono']['id'], $grupo['sin_resolver']));
            throw new CfdiNoArmable('Un abono de este pago (id ' . $ids . ') tiene su propio REP sin terminar: no se arma el REP del pago agrupado sin saber si ese pago ya se declaró. Vuelve a pulsar Timbrar REP para resolverlo.');
        }
        if (!$related && $grupo['con_rep_propio'] > 0) {
            throw new CfdiNoArmable('Las notas de este pago con factura PPD ya tienen su propio REP timbrado; no se declaran otra vez en el REP del pago agrupado.');
        }
        if (!$related) {
            throw new CfdiNoArmable('El grupo no cubre ninguna factura PPD timbrada referenciable');
        }

        $emisor   = self::fetchEmisor($conn);
        $montoRep = round($montoRep, 2);

        return [
            'type'     => 'P',
            'customer' => self::buildCustomer($cliente, $emisor),
            'complements' => [[
                'type' => 'pago',
                'data' => [[
                    'payment_form'      => $formaPago,
                    'date'              => $opts['fecha'] ?? (function_exists('fecha_hoy_local') ? fecha_hoy_local('Y-m-d\TH:i:s') : gmdate('Y-m-d\TH:i:s')),
                    'related_documents' => $related,
                ]],
            ]],
            'meta' => [
                'pago_grupo_id' => $pagoGrupoId,
                'forma_pago'    => $formaPago,
                'monto'         => $montoRep,
                'documentos'    => $metaDocs,
            ],
        ];
    }
}
