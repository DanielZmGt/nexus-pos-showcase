<?php

const CFDI_RFC_GENERICO     = 'XAXX010101000';
const CFDI_REGIMEN_GENERICO = '616';
const CFDI_USO_GLOBAL       = 'S01';
const CFDI_USO_DEFAULT      = 'G03';
const CFDI_CLAVE_SAT_GLOBAL = '01010101';
const CFDI_UNIDAD_DEFAULT   = 'H87';
const CFDI_UNIDAD_GLOBAL    = 'ACT';

const CFDI_FORMA_PAGO_MAP = [
    'efectivo'        => '01',
    'cheque'          => '02',
    'transferencia'   => '03',
    'tarjeta'         => '04',
    'tarjeta_credito' => '04',
    'tarjeta_debito'  => '28',
    'monedero'        => '05',
    'puntos'          => '05',
    'vales'           => '08',
    'credito'         => '99',
];

function cfdi_forma_pago_sat(string $metodo): string
{
    $m = strtolower(trim($metodo));
    if (isset(CFDI_FORMA_PAGO_MAP[$m])) {
        return CFDI_FORMA_PAGO_MAP[$m];
    }
    if (cfdi_es_metodo_tarjeta($m)) {
        return str_contains($m, 'debito') ? '28' : '04';
    }
    return '99';
}

function cfdi_es_metodo_credito(string $metodo): bool
{
    return strtolower(trim($metodo)) === 'credito';
}

function cfdi_es_metodo_tarjeta(string $metodo): bool
{
    $m = strtolower(trim($metodo));
    return str_contains($m, 'tarjeta') || str_contains($m, 'tdc') || str_contains($m, 'tdd');
}

const CFDI_PERIODICIDAD_FACTURAPI_MAP = [
    '01' => 'day',
    '02' => 'week',
    '03' => 'fortnight',
    '04' => 'month',
    '05' => 'two_months',
];

function cfdi_periodicidad_facturapi(string $codigoSat): string
{
    return CFDI_PERIODICIDAD_FACTURAPI_MAP[$codigoSat] ?? 'month';
}
