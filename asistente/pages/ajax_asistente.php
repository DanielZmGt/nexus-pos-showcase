<?php
ob_start();
require_once '../../includes/db.php';
require_once '../../includes/functions.php';
require_once '../../includes/asistente_addon.php';
require_once __DIR__ . '/../includes/orquestador.php';
require_once __DIR__ . '/../includes/xlsx.php';
require_once __DIR__ . '/../includes/exportable.php';
require_once __DIR__ . '/../includes/descarga.php';
ob_clean();

requireLogin();
checkLogin();
csrf_verify();
require_permission('reports.asistente_ia');

$formato = isset($_GET['formato']) ? (string) $_GET['formato'] : '';

// Cualquier `formato` es un pedido de archivo; cuáles existen lo decide el paquete
// (asis_export_archivo responde 400 a uno que no soporta). El chat nunca lo manda.
if ($formato !== '') {
    if (!asis_addon_enabled()) {
        http_response_code(409);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'El asistente de IA no está activo en este equipo.';
        exit;
    }

    $intent = isset($_GET['intent']) ? (string) $_GET['intent'] : '';
    $params = asis_export_params_desde_json(isset($_GET['params']) ? (string) $_GET['params'] : '');
    $arch = asis_export_archivo($conn, $formato, $intent, $params, fecha_hoy_local('Y-m-d'));
    if (!$arch['ok']) {
        http_response_code($arch['status']);
        header('Content-Type: ' . $arch['mime']);
        echo $arch['mensaje'];
        exit;
    }

    $tmp = $arch['ruta'];
    header('Content-Type: ' . $arch['mime']);
    header('Content-Disposition: attachment; filename="' . $arch['nombre'] . '"');
    header('Content-Length: ' . (string) filesize($tmp));
    header('X-Content-Type-Options: nosniff');
    readfile($tmp);
    @unlink($tmp);
    exit;
}

header('Content-Type: application/json; charset=utf-8');

if (!asis_addon_enabled()) {
    http_response_code(409);
    echo json_encode(asis_resp(false, '', ['columnas' => [], 'filas' => []], null, true,
        'El asistente de IA no está activo en este equipo.'), JSON_UNESCAPED_UNICODE);
    exit;
}

$pregunta = isset($_POST['pregunta']) ? (string) $_POST['pregunta'] : '';
$contexto = null;
if (isset($_POST['contexto']) && is_string($_POST['contexto'])
    && $_POST['contexto'] !== '' && strlen($_POST['contexto']) <= ASIS_CONTEXTO_MAX_BYTES) {
    $dec = json_decode($_POST['contexto'], true);
    if (is_array($dec)) {
        $contexto = $dec;
    }
}

try {
    echo json_encode(asis_orquestar($conn, $pregunta, $contexto), JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(ajax_error_payload($e, 'No se pudo procesar la pregunta.'), JSON_UNESCAPED_UNICODE);
}
