<?php

if (!function_exists('nx_lamport_actual')) {
    function nx_lamport_actual(PDO $conn): int
    {
        $v = $conn->query("SELECT valor FROM sync_meta WHERE clave = 'lclock'")->fetchColumn();
        return $v === false ? 0 : (int) $v;
    }
}

if (!function_exists('nx_lamport_set')) {
    function nx_lamport_set(PDO $conn, int $nuevo): int
    {
        $upd = $conn->prepare("UPDATE sync_meta SET valor = ? WHERE clave = 'lclock'");
        $upd->execute([$nuevo]);
        if ($upd->rowCount() === 0) {
            $ins = $conn->prepare("INSERT IGNORE INTO sync_meta (clave, valor) VALUES ('lclock', ?)");
            $ins->execute([$nuevo]);
        }
        return $nuevo;
    }
}

if (!function_exists('nx_lamport_tick')) {
    function nx_lamport_tick(PDO $conn): int
    {
        return nx_lamport_set($conn, nx_lamport_actual($conn) + 1);
    }
}

if (!function_exists('nx_lamport_merge')) {
    function nx_lamport_merge(PDO $conn, int $recibido): int
    {
        return nx_lamport_set($conn, max(nx_lamport_actual($conn), $recibido) + 1);
    }
}
