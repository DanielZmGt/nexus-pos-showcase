<?php

require_once __DIR__ . '/intents.php';
require_once __DIR__ . '/llm_client.php';
require_once __DIR__ . '/descarga.php';

if (!defined('LOG_BRAND_PREFIX')) {
    define('LOG_BRAND_PREFIX', '[Nexus]');
}

const ASIS_PREGUNTA_MAX = 400;
const ASIS_CONTEXTO_MAX_BYTES = 4096;

function asis_resp(bool $success, string $texto = '', array $tabla = ['columnas' => [], 'filas' => []],
                   ?string $intent = null, bool $upsell = false, ?string $error = null,
                   ?array $contexto = null, ?array $descarga = null): array
{
    return ['success' => $success, 'texto' => $texto, 'tabla' => $tabla,
            'intent' => $intent, 'upsell' => $upsell, 'error' => $error, 'contexto' => $contexto,
            'descarga' => $descarga];
}

const ASIS_NOMBRE_FORMATO = ['pdf' => 'PDF', 'xlsx' => 'Excel', 'docx' => 'Word'];

/** Columnas y filas que sí salen al narrar: proyección por intent (§8). */
function asis_para_narrar(string $intent, array $res): array
{
    $cols = ASIS_INTENTS[$intent]['narrar'] ?? null;
    if (!is_array($cols)) {
        return [$res['columnas'], $res['filas']];
    }
    $keep = array_flip($cols);
    return [$cols, array_map(fn ($f) => array_intersect_key($f, $keep), $res['filas'])];
}

/** El modelo ve a lo más ASIS_MAX_FILAS: el total lo dice el POS, no el modelo. */
function asis_nota_recorte(array $res): string
{
    $n = count($res['filas'] ?? []);
    return $n > ASIS_MAX_FILAS
        ? "\n\nEn total son {$n}. Aquí se resumieron los primeros " . ASIS_MAX_FILAS
          . '; el reporte en PDF, Excel o Word los trae todos.'
        : '';
}

/**
 * «Hazme un reporte en PDF» sin decir de qué: exporta la consulta anterior
 * sin preguntarle al modelo. El archivo lo arma ajax_asistente.php?formato=,
 * que vuelve a correr la consulta en el servidor.
 */
function asis_orquestar_solo_descarga(PDO $conn, string $formato, ?array $contexto): array
{
    $ctx = asis_contexto_saneado($conn, $contexto);
    if ($ctx === null) {
        return asis_resp(false, '', ['columnas' => [], 'filas' => []], null, false,
            'Primero dime qué datos quieres, por ejemplo «¿cuánto gané este mes?», y luego te lo doy en '
            . ASIS_NOMBRE_FORMATO[$formato] . '.');
    }
    try {
        $res = asis_ejecutar($conn, $ctx['intent'], $ctx['params']);
    } catch (Throwable $e) {
        error_log(LOG_BRAND_PREFIX . ' asistente: fallo la consulta ' . $ctx['intent'] . ': ' . $e->getMessage());
        return asis_resp(false, '', ['columnas' => [], 'filas' => []], null, false, 'No pude calcular ese dato.');
    }
    if (isset($res['error']) || empty($res['filas'])) {
        return asis_resp(false, '', ['columnas' => [], 'filas' => []], $ctx['intent'], false,
            (string) ($res['mensaje'] ?? 'Esa consulta no tiene datos para el reporte.'));
    }
    return asis_resp(true, 'Listo: tu reporte «' . asis_export_titulo($ctx['intent']) . '» en '
        . ASIS_NOMBRE_FORMATO[$formato] . ' se está descargando.',
        ['columnas' => [], 'filas' => []], $ctx['intent'], false, null, $ctx,
        ['formato' => $formato] + $ctx);
}

function asis_contexto_saneado(PDO $conn, ?array $ctx): ?array
{
    if ($ctx === null || !isset($ctx['intent']) || !is_string($ctx['intent'])) {
        return null;
    }
    if (!isset(asis_intents_disponibles($conn)[$ctx['intent']])) {
        return null;
    }
    $params = isset($ctx['params']) && is_array($ctx['params']) ? $ctx['params'] : [];
    $v = asis_validar($ctx['intent'], $params);
    if (!$v['ok']) {
        return null;
    }
    return ['intent' => $ctx['intent'], 'params' => $v['params']];
}

function asis_orquestar(PDO $conn, string $pregunta, ?array $contexto = null): array
{
    $pregunta = trim($pregunta);
    if ($pregunta === '') {
        return asis_resp(false, '', ['columnas' => [], 'filas' => []], null, false, 'Escribe una pregunta.');
    }
    if (mb_strlen($pregunta) > ASIS_PREGUNTA_MAX) {
        $pregunta = mb_substr($pregunta, 0, ASIS_PREGUNTA_MAX);
    }

    // Solo cuenta como pedido de archivo si se pide («en pdf», «hazme…»): «papel PDF-A4» no descarga nada.
    $formato = asis_pedido_archivo($pregunta);
    if ($formato !== null && asis_pedido_solo_formato($pregunta)) {
        return asis_orquestar_solo_descarga($conn, $formato, $contexto);
    }

    $c = asis_llm_clasificar($conn, $pregunta, asis_contexto_saneado($conn, $contexto));
    if ($c['estado'] === 'upsell') {
        return asis_resp(false, '', ['columnas' => [], 'filas' => []], null, true, $c['mensaje']);
    }
    if ($c['estado'] !== 'ok') {
        return asis_resp(false, '', ['columnas' => [], 'filas' => []], null, false, $c['mensaje']);
    }

    $intent = $c['datos']['intent'];
    $v = asis_validar($intent, $c['datos']['params']);
    if (!$v['ok']) {
        return asis_resp(false, '', ['columnas' => [], 'filas' => []], null, false,
                         $v['error'] . ' Prueba a preguntarlo de otra forma.');
    }

    try {
        $res = asis_ejecutar($conn, $intent, $v['params']);
    } catch (Throwable $e) {
        error_log(LOG_BRAND_PREFIX . ' asistente: fallo la consulta ' . $intent . ': ' . $e->getMessage());
        return asis_resp(false, '', ['columnas' => [], 'filas' => []], null, false,
                         'No pude calcular ese dato.');
    }

    if (isset($res['error'])) {
        return asis_resp(false, '', ['columnas' => [], 'filas' => []], $intent, false,
                         (string) ($res['mensaje'] ?? 'No pude calcular ese dato.'));
    }

    $turno = ['intent' => $intent, 'params' => $v['params']];

    [$colsN, $filasN] = asis_para_narrar($intent, $res);
    $n = asis_llm_narrar($pregunta, $intent, $colsN, $filasN, $res['rango'] ?? null);
    if ($n['estado'] === 'upsell') {
        return asis_resp(false, '', $res, $intent, true, $n['mensaje']);
    }
    if ($n['estado'] !== 'ok') {
        $descarga = ($formato !== null && !empty($res['filas'])) ? ['formato' => $formato] + $turno : null;
        return asis_resp(true, '', $res, $intent, false, null, $turno, $descarga);
    }

    $descarga = ($formato !== null && !empty($res['filas'])) ? ['formato' => $formato] + $turno : null;
    return asis_resp(true, $n['datos']['texto'] . asis_nota_recorte($res), $res, $intent, false, null, $turno, $descarga);
}
