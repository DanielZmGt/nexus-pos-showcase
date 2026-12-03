<?php
require_once __DIR__ . '/identidad.php';
require_once __DIR__ . '/lamport.php';

if (!function_exists('nx_sync_log_registrar')) {
    function nx_sync_log_registrar(PDO $conn, string $entidad, string $uid, string $op, array $payload): int
    {
        $lclock = nx_lamport_tick($conn);
        $stmt = $conn->prepare(
            "INSERT INTO sync_log (uid, origen_caja, entidad, op, payload, lclock, fecha_wall, aplicado)
             VALUES (?, ?, ?, ?, ?, ?, ?, 1)"
        );
        $stmt->execute([
            $uid,
            pos_caja_id(),
            $entidad,
            $op,
            json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION),
            $lclock,
            date('Y-m-d H:i:s'),
        ]);
        return (int) $conn->lastInsertId();
    }
}
