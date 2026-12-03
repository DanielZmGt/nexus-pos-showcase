<?php

require_once __DIR__ . '/../../includes/timezone.php';

const ASIS_PERIODOS = [
    'hoy', 'ayer', 'semana_actual', 'semana_pasada', 'mes_actual', 'mes_pasado',
    'ultimos_7_dias', 'ultimos_30_dias', 'anio_actual',
];

const ASIS_DIAS_SEMANA = [
    'domingo' => 0, 'lunes' => 1, 'martes' => 2, 'miercoles' => 3,
    'jueves' => 4, 'viernes' => 5, 'sabado' => 6,
];

function asis_hoy(string $modify = '', ?int $now = null): string
{
    if ($now === null && pos_tz_modo_local()) {
        return fecha_hoy_local('Y-m-d', $modify);
    }
    return fecha_hoy_local_en('Y-m-d', $modify, pos_app_timezone(), pos_tz_offset(), $now);
}

function asis_rango_periodo(string $periodo, ?int $now = null): ?array
{
    if (!in_array($periodo, ASIS_PERIODOS, true)) {
        return null;
    }
    $hoy = asis_hoy('', $now);
    $dow = (int) (new DateTime($hoy))->format('N');

    switch ($periodo) {
        case 'hoy':
            $ini = $fin = $hoy; break;
        case 'ayer':
            $ini = $fin = asis_hoy('-1 day', $now); break;
        case 'semana_actual':
            $ini = (new DateTime($hoy))->modify('-' . ($dow - 1) . ' days')->format('Y-m-d');
            $fin = (new DateTime($ini))->modify('+6 days')->format('Y-m-d'); break;
        case 'semana_pasada':
            $ini = (new DateTime($hoy))->modify('-' . ($dow - 1 + 7) . ' days')->format('Y-m-d');
            $fin = (new DateTime($ini))->modify('+6 days')->format('Y-m-d'); break;
        case 'mes_actual':
            $ini = (new DateTime($hoy))->format('Y-m-01');
            $fin = (new DateTime($ini))->modify('last day of this month')->format('Y-m-d'); break;
        case 'mes_pasado':
            $ini = (new DateTime((new DateTime($hoy))->format('Y-m-01')))->modify('-1 month')->format('Y-m-01');
            $fin = (new DateTime($ini))->modify('last day of this month')->format('Y-m-d'); break;
        case 'ultimos_7_dias':
            $fin = $hoy; $ini = (new DateTime($hoy))->modify('-6 days')->format('Y-m-d'); break;
        case 'ultimos_30_dias':
            $fin = $hoy; $ini = (new DateTime($hoy))->modify('-29 days')->format('Y-m-d'); break;
        default:
            $ini = (new DateTime($hoy))->format('Y-01-01');
            $fin = (new DateTime($hoy))->format('Y-12-31'); break;
    }
    return [$ini . ' 00:00:00', $fin . ' 23:59:59'];
}

function asis_rango_anterior(string $periodo, ?int $now = null): ?array
{
    if (!in_array($periodo, ASIS_PERIODOS, true)) {
        return null;
    }
    switch ($periodo) {
        case 'hoy':
            return asis_rango_periodo('ayer', $now);
        case 'semana_actual':
            return asis_rango_periodo('semana_pasada', $now);
        case 'mes_actual':
            return asis_rango_periodo('mes_pasado', $now);
    }

    $hoy = asis_hoy('', $now);
    $dow = (int) (new DateTime($hoy))->format('N');

    switch ($periodo) {
        case 'ayer':
            $ini = $fin = (new DateTime($hoy))->modify('-2 days')->format('Y-m-d'); break;
        case 'semana_pasada':
            $ini = (new DateTime($hoy))->modify('-' . ($dow - 1 + 14) . ' days')->format('Y-m-d');
            $fin = (new DateTime($ini))->modify('+6 days')->format('Y-m-d'); break;
        case 'mes_pasado':
            $ini = (new DateTime((new DateTime($hoy))->format('Y-m-01')))->modify('-2 months')->format('Y-m-01');
            $fin = (new DateTime($ini))->modify('last day of this month')->format('Y-m-d'); break;
        case 'ultimos_7_dias':
            $fin = (new DateTime($hoy))->modify('-7 days')->format('Y-m-d');
            $ini = (new DateTime($hoy))->modify('-13 days')->format('Y-m-d'); break;
        case 'ultimos_30_dias':
            $fin = (new DateTime($hoy))->modify('-30 days')->format('Y-m-d');
            $ini = (new DateTime($hoy))->modify('-59 days')->format('Y-m-d'); break;
        default:
            $ini = (new DateTime($hoy))->modify('-1 year')->format('Y-01-01');
            $fin = (new DateTime($hoy))->modify('-1 year')->format('Y-12-31'); break;
    }
    return [$ini . ' 00:00:00', $fin . ' 23:59:59'];
}

const ASIS_RANGO_MAX_DIAS = 366;

function asis_rango_partes(array $r): ?array
{
    $desde = isset($r['desde']) && is_string($r['desde']) ? trim($r['desde']) : '';
    $hasta = isset($r['hasta']) && is_string($r['hasta']) ? trim($r['hasta']) : '';
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $desde) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $hasta)) {
        return null;
    }
    [$ay, $am, $ad] = array_map('intval', explode('-', $desde));
    [$by, $bm, $bd] = array_map('intval', explode('-', $hasta));
    if (!checkdate($am, $ad, $ay) || !checkdate($bm, $bd, $by)) {
        return null;
    }
    if (strcmp($desde, $hasta) > 0) {
        return null;
    }
    $dias = (int) (new DateTime($desde))->diff(new DateTime($hasta))->days + 1;
    if ($dias > ASIS_RANGO_MAX_DIAS) {
        return null;
    }
    return ['desde' => $desde, 'hasta' => $hasta, 'dias' => $dias];
}

function asis_rango_explicito(array $r, ?int $now = null): ?array
{
    $p = asis_rango_partes($r);
    if ($p === null) {
        return null;
    }
    if (strcmp($p['hasta'], asis_hoy('', $now)) > 0) {
        return null;
    }
    return [$p['desde'] . ' 00:00:00', $p['hasta'] . ' 23:59:59'];
}

function asis_rango_explicito_anterior(array $r, ?int $now = null): ?array
{
    $p = asis_rango_partes($r);
    if ($p === null || asis_rango_explicito($r, $now) === null) {
        return null;
    }
    $fin = (new DateTime($p['desde']))->modify('-1 day');
    $ini = (clone $fin)->modify('-' . ($p['dias'] - 1) . ' days');
    return [$ini->format('Y-m-d') . ' 00:00:00', $fin->format('Y-m-d') . ' 23:59:59'];
}

function asis_ventana(array $p): array
{
    $now = $GLOBALS['__asis_now'] ?? null;
    $r = (isset($p['rango']) && is_array($p['rango'])) ? asis_rango_explicito($p['rango'], $now) : null;
    if ($r === null) {
        $r = asis_rango_periodo((string) ($p['periodo'] ?? 'mes_actual'), $now);
        if ($r === null) {
            throw new InvalidArgumentException('periodo fuera del catalogo');
        }
    }
    return ['sql' => $r, 'desde' => substr($r[0], 0, 10), 'hasta' => substr($r[1], 0, 10)];
}

function asis_ventana_anterior(array $p): ?array
{
    $now = $GLOBALS['__asis_now'] ?? null;
    $r = (isset($p['rango']) && is_array($p['rango'])) ? asis_rango_explicito_anterior($p['rango'], $now) : null;
    if ($r === null) {
        $r = asis_rango_anterior((string) ($p['periodo'] ?? 'mes_actual'), $now);
    }
    if ($r === null) {
        return null;
    }
    return ['sql' => $r, 'desde' => substr($r[0], 0, 10), 'hasta' => substr($r[1], 0, 10)];
}

function asis_dia_indice(string $dia): ?int
{
    $n = mb_strtolower(trim($dia), 'UTF-8');
    $n = strtr($n, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u']);
    return ASIS_DIAS_SEMANA[$n] ?? null;
}

function asis_frag_dia_semana(string $driver, string $col): string
{
    if ($driver === 'mysql') {
        return "(DAYOFWEEK({$col}) - 1)";
    }
    return "CAST(strftime('%w', {$col}) AS INTEGER)";
}
