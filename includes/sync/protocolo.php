<?php
require_once __DIR__ . '/identidad.php';
require_once __DIR__ . '/seq.php';
require_once __DIR__ . '/apply.php';

if (!function_exists('nx_sync_feed')) {
    function nx_sync_feed(PDO $conn, int $desde, int $limite = 500): array
    {
        $st = $conn->prepare(
            "SELECT uid, origen_caja, entidad, op, payload, lclock, fecha_wall, sync_seq
             FROM sync_log
             WHERE sync_seq IS NOT NULL AND sync_seq > ?
             ORDER BY sync_seq ASC
             LIMIT ?"
        );
        $st->bindValue(1, $desde, PDO::PARAM_INT);
        $st->bindValue(2, $limite, PDO::PARAM_INT);
        $st->execute();
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $row['sync_seq'] = (int) $row['sync_seq'];
            $row['lclock']   = (int) $row['lclock'];
            $row['payload']  = json_decode($row['payload'], true) ?: [];
            $out[] = $row;
        }
        return $out;
    }
}

if (!function_exists('nx_sync_log_existe')) {
    function nx_sync_log_existe(PDO $conn, string $uid, string $entidad): bool
    {
        $st = $conn->prepare("SELECT 1 FROM sync_log WHERE uid = ? AND entidad = ? LIMIT 1");
        $st->execute([$uid, $entidad]);
        return $st->fetchColumn() !== false;
    }
}

if (!function_exists('nx_sync_log_insertar_recibido')) {
    function nx_sync_log_insertar_recibido(PDO $conn, array $ev): bool
    {
        if (nx_sync_log_existe($conn, $ev['uid'], $ev['entidad'])) {
            return false;
        }
        $payload = $ev['payload'];
        if (is_array($payload)) {
            $payload = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
        }
        $st = $conn->prepare(
            "INSERT INTO sync_log (uid, origen_caja, entidad, op, payload, lclock, fecha_wall, aplicado, sync_seq)
             VALUES (?, ?, ?, ?, ?, ?, ?, 0, NULL)"
        );
        $st->execute([
            $ev['uid'], $ev['origen_caja'], $ev['entidad'], $ev['op'],
            $payload, (int) $ev['lclock'], $ev['fecha_wall'],
        ]);
        return true;
    }
}

if (!function_exists('nx_sync_log_marcar_aplicado')) {
    function nx_sync_log_marcar_aplicado(PDO $conn, string $uid, string $entidad): void
    {
        $st = $conn->prepare("UPDATE sync_log SET aplicado = 1 WHERE uid = ? AND entidad = ?");
        $st->execute([$uid, $entidad]);
    }
}

if (!function_exists('nx_sync_reintentar_pendientes')) {
    function nx_sync_reintentar_pendientes(PDO $conn, int $limite = 200): int
    {
        $st = $conn->prepare(
            "SELECT uid, origen_caja, entidad, op, payload, lclock, fecha_wall
             FROM sync_log
             WHERE aplicado = 0
             ORDER BY lclock ASC, id ASC
             LIMIT ?"
        );
        $st->bindValue(1, $limite, PDO::PARAM_INT);
        $st->execute();

        $reaplicados = 0;
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $ev) {
            $ev['payload'] = json_decode((string) $ev['payload'], true) ?: [];
            $propia = !$conn->inTransaction();
            if ($propia) { $conn->beginTransaction(); }
            try {
                $estado = nx_sync_aplicar_evento($conn, $ev);
                if ($estado !== 'diferido') {
                    nx_sync_log_marcar_aplicado($conn, $ev['uid'], $ev['entidad']);
                    $reaplicados++;
                }
                if ($propia) { $conn->commit(); }
            } catch (Throwable $e) {
                if ($propia && $conn->inTransaction()) { $conn->rollBack(); }
                if (!$propia) { throw $e; }
                error_log('sync_reintento: ' . $ev['entidad'] . ' ' . $ev['uid'] . ': ' . $e->getMessage());
            }
        }
        return $reaplicados;
    }
}

if (!function_exists('nx_sync_recibir_lote')) {
    function nx_sync_recibir_lote(PDO $conn, array $eventos, bool $esCoordinadora, int $desde = 0): array
    {
        $res = ['aplicados' => 0, 'duplicados' => 0, 'ignorados' => 0, 'diferidos' => 0, 'obsoletos' => 0, 'seq_contiguo' => $desde];
        $mapa = ['aplicado' => 'aplicados', 'duplicado' => 'duplicados', 'ignorado' => 'ignorados', 'diferido' => 'diferidos', 'obsoleto' => 'obsoletos'];
        $contiguoRoto = false;
        nx_sync_claves_desconocidas('abrir');

        foreach ($eventos as $ev) {
            if ($esCoordinadora) {
                $propiaRecibo = !$conn->inTransaction();
                if ($propiaRecibo) { $conn->beginTransaction(); }
                try {
                    nx_sync_log_insertar_recibido($conn, $ev);
                    if ($propiaRecibo) { $conn->commit(); }
                } catch (Throwable $e) {
                    if ($propiaRecibo && $conn->inTransaction()) { $conn->rollBack(); }
                    error_log('sync_recibo: ' . ($ev['entidad'] ?? '?') . ' ' . ($ev['uid'] ?? '?') . ': ' . $e->getMessage());
                    throw $e;
                }
            }

            $propia = !$conn->inTransaction();
            if ($propia) { $conn->beginTransaction(); }
            try {
                $estado = nx_sync_aplicar_evento($conn, $ev);
                if ($esCoordinadora && $estado !== 'diferido') {
                    nx_sync_log_marcar_aplicado($conn, $ev['uid'], $ev['entidad']);
                }
                if ($propia) { $conn->commit(); }
            } catch (Throwable $e) {
                if ($propia && $conn->inTransaction()) { $conn->rollBack(); }
                if (!$propia) { throw $e; }
                error_log('sync_aplicar: ' . ($ev['entidad'] ?? '?') . ' ' . ($ev['uid'] ?? '?') . ': ' . $e->getMessage());
                $estado = 'diferido';
            }
            $res[$mapa[$estado]]++;

            if (!$esCoordinadora && isset($ev['sync_seq'])) {
                $seq = (int) $ev['sync_seq'];
                if (!$contiguoRoto && $estado !== 'diferido' && $seq === $res['seq_contiguo'] + 1) {
                    $res['seq_contiguo'] = $seq;
                } elseif ($estado === 'diferido') {
                    $contiguoRoto = true;
                }
            }
        }

        try {
            nx_sync_claves_desconocidas_reportar($res);
        } catch (Throwable $eRep) {
            error_log('sync recibir: post-commit reporte de claves desconocidas: ' . $eRep->getMessage());
        }

        if ($esCoordinadora) {
            $propiaSeq = !$conn->inTransaction();
            if ($propiaSeq) { $conn->beginTransaction(); }
            try {
                nx_sync_seq_asignar_pendientes($conn);
                if ($propiaSeq) { $conn->commit(); }
            } catch (Throwable $e) {
                if ($propiaSeq && $conn->inTransaction()) { $conn->rollBack(); }
                throw $e;
            }
        }

        return $res;
    }
}
