<?php

/**
 * Dos importes fiscales difieren por MAS de $tolerancia centavos. Se compara en
 * centavos enteros: en flotantes abs(100.01 - 100.00) es 0.010000000000005 y un
 * `<= 0.01` declaraba descuadre un centavo segun los importes, no segun la regla.
 */
function nx_centavos_difieren(float $a, float $b, int $tolerancia = 1): bool
{
    return abs((int) round($a * 100) - (int) round($b * 100)) > $tolerancia;
}

function desglosar_iva_incluido(float $importe, float $tasa_iva, bool $exento, float $tasa_ieps = 0.0): array
{
    $importe = round($importe, 2);

    if ($exento || ($tasa_iva <= 0 && $tasa_ieps <= 0)) {
        return ['base' => $importe, 'iva' => 0.0, 'ieps' => 0.0];
    }

    $base_teorica = $importe / (1 + $tasa_iva + $tasa_ieps);
    $iva  = round($base_teorica * $tasa_iva, 2);
    $ieps = round($base_teorica * $tasa_ieps, 2);
    $base = round($importe - $iva - $ieps, 2);

    return ['base' => $base, 'iva' => $iva, 'ieps' => $ieps];
}

function nx_detalle_iva_exento_snapshot(PDO $conn, array $detalle_ids): array
{
    $ids = [];
    foreach ($detalle_ids as $id) {
        $id = (int) $id;
        if ($id > 0) {
            $ids[$id] = true;
        }
    }
    if (!$ids) {
        return [];
    }
    $out = [];
    foreach (array_chunk(array_keys($ids), 400) as $trozo) {
        $ph = implode(',', array_fill(0, count($trozo), '?'));
        $stmt = $conn->prepare("SELECT id, iva_exento FROM detalle_ventas WHERE id IN ($ph)");
        $stmt->execute($trozo);
        while ($r = $stmt->fetch(PDO::FETCH_ASSOC)) {
            if ($r['iva_exento'] !== null) {
                $out[(int) $r['id']] = (int) $r['iva_exento'] === 1;
            }
        }
    }
    return $out;
}

function nx_producto_tasas(PDO $conn, array $ids): array
{
    $ids = array_values(array_unique(array_map('intval', $ids)));
    if ($ids === []) {
        return [];
    }

    $marcas = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $conn->prepare("SELECT id, tasa_iva, tasa_ieps, iva_exento FROM productos WHERE id IN ($marcas)");
    $stmt->execute($ids);
    $filas = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $out = [];
    foreach ($filas as $f) {
        $out[(int)$f['id']] = [
            'tasa_iva'   => ($f['tasa_iva'] !== null) ? (float)$f['tasa_iva'] : 0.16,
            'tasa_ieps'  => ($f['tasa_ieps'] !== null) ? (float)$f['tasa_ieps'] : 0.0,
            'iva_exento' => (int)($f['iva_exento'] ?? 0),
        ];
    }
    return $out;
}
