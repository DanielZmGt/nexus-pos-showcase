<?php

require_once __DIR__ . '/../../includes/http_client.php';
require_once __DIR__ . '/intents.php';

const ASIS_IA_ENDPOINT_DEFAULT = 'https://ai-gateway.example.com';
const ASIS_TIMEOUT   = 45;
const ASIS_MAX_FILAS = 50;

function asis_endpoint(): string
{
    $env = getenv('NX_IA_ENDPOINT');
    $base = (is_string($env) && $env !== '') ? $env : ASIS_IA_ENDPOINT_DEFAULT;
    return rtrim($base, '/') . '/pos-asistente';
}

function asis_fp(): string
{
    // [showcase] The real implementation returns this install's device identity,
    // which the gateway uses to check the add-on subscription. That code belongs to
    // the licensing subsystem and is omitted from this excerpt.
    return function_exists('asis_addon_fp') ? (string) asis_addon_fp() : '';
}

function asis_post(array $payload): array
{
    $payload['fp']     = asis_fp();
    $payload['modulo'] = 'pos_asistente';
    $payload['origen'] = 'nexus-pos';

    if (array_key_exists('asis_http_override', $GLOBALS)) {
        if (!is_callable($GLOBALS['asis_http_override'])) {
            error_log('asis_post: asis_http_override esta seteado pero no es invocable, se aborta sin salir a la red');
            return ['estado' => 'error', 'datos' => [],
                    'mensaje' => 'El transporte de prueba esta mal configurado.'];
        }
        $r = ($GLOBALS['asis_http_override'])(asis_endpoint(), $payload);
    } else {
        $r = http_post_json(asis_endpoint(), $payload, [], ASIS_TIMEOUT);
    }

    $status = (int) ($r['status'] ?? 0);
    $json   = is_array($r['json'] ?? null) ? $r['json'] : [];

    if ($status === 402 || $status === 403) {
        return ['estado' => 'upsell', 'datos' => [],
                'mensaje' => (string) ($json['error'] ?? 'Tu suscripción de IA no está activa.')];
    }
    if ($status < 200 || $status >= 300 || empty($json['ok'])) {
        return ['estado' => 'error', 'datos' => [],
                'mensaje' => (string) ($json['error'] ?? 'No pude consultar al asistente ahora mismo.')];
    }
    return ['estado' => 'ok', 'datos' => $json, 'mensaje' => ''];
}

function asis_llm_clasificar(PDO $conn, string $pregunta, ?array $contexto = null): array
{
    $payload = [
        'fase'     => 'clasificar',
        'pregunta' => $pregunta,
        'catalogo' => asis_catalogo_para_llm($conn),
    ];
    if ($contexto !== null) {
        $payload['contexto'] = $contexto;
    }
    $r = asis_post($payload);
    if ($r['estado'] !== 'ok') return $r;

    $intent = $r['datos']['intent'] ?? null;
    if (!is_string($intent) || $intent === '') {
        return ['estado' => 'error', 'datos' => [], 'mensaje' => 'No entendí la pregunta.'];
    }
    $params = $r['datos']['params'] ?? [];
    return ['estado' => 'ok',
            'datos' => ['intent' => $intent, 'params' => is_array($params) ? $params : []],
            'mensaje' => ''];
}

function asis_llm_narrar(string $pregunta, string $intent, array $columnas, array $filas,
                         ?array $rango = null): array
{
    $payload = [
        'fase'     => 'narrar',
        'pregunta' => $pregunta,
        'intent'   => $intent,
        'columnas' => array_values($columnas),
        'filas'    => array_slice(array_values($filas), 0, ASIS_MAX_FILAS),
    ];
    if ($rango !== null) {
        $payload['rango'] = $rango;
    }
    $r = asis_post($payload);
    if ($r['estado'] !== 'ok') return $r;

    $texto = $r['datos']['texto'] ?? null;
    if (!is_string($texto) || trim($texto) === '') {
        return ['estado' => 'error', 'datos' => [], 'mensaje' => 'La respuesta llegó vacía.'];
    }
    return ['estado' => 'ok', 'datos' => ['texto' => $texto], 'mensaje' => ''];
}
