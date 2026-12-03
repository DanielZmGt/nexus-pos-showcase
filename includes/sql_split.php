<?php

function nx_sql_split_statements(string $sql): array
{
    $statements = [];
    $buf = '';
    $len = strlen($sql);
    $i = 0;
    $in_string = false;
    while ($i < $len) {
        $ch = $sql[$i];
        if ($in_string) {
            $buf .= $ch;
            if ($ch === "'") {
                if ($i + 1 < $len && $sql[$i + 1] === "'") {
                    $buf .= "'";
                    $i += 2;
                    continue;
                }
                $in_string = false;
            }
            $i++;
            continue;
        }
        if ($ch === "'") {
            $in_string = true;
            $buf .= $ch;
            $i++;
            continue;
        }
        if ($ch === '-' && $i + 1 < $len && $sql[$i + 1] === '-') {
            $nl = strpos($sql, "\n", $i);
            $i = ($nl === false) ? $len : $nl;
            continue;
        }
        if ($ch === '#') {
            $nl = strpos($sql, "\n", $i);
            $i = ($nl === false) ? $len : $nl;
            continue;
        }
        if ($ch === '/' && $i + 1 < $len && $sql[$i + 1] === '*') {
            $end = strpos($sql, '*/', $i + 2);
            $i = ($end === false) ? $len : $end + 2;
            continue;
        }
        if ($ch === ';') {
            $stmt = trim($buf);
            if ($stmt !== '') {
                $statements[] = $stmt;
            }
            $buf = '';
            $i++;
            continue;
        }
        $buf .= $ch;
        $i++;
    }
    $tail = trim($buf);
    if ($tail !== '') {
        $statements[] = $tail;
    }
    return $statements;
}

function nx_schema_esta_completo(PDO $conn): bool
{
    try {
        return (bool) $conn->query(
            "SELECT 1 FROM sqlite_master WHERE type='table' AND name='audit_log'"
        )->fetchColumn();
    } catch (Throwable $e) {
        return false;
    }
}

function nx_schema_tablas_clave(): array
{
    return ['usuarios', 'configuracion', 'productos', 'ventas', 'detalle_ventas', 'sync_meta', 'db_admin_audit'];
}

function nx_schema_mysql_completo(PDO $conn): bool
{
    try {
        if ($conn->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') {
            return true;
        }
        $presentes = [];
        foreach ($conn->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $nombre) {
            $presentes[strtolower((string) $nombre)] = true;
        }
        foreach (nx_schema_tablas_clave() as $tabla) {
            if (!isset($presentes[strtolower($tabla)])) {
                return false;
            }
        }
        return true;
    } catch (Throwable $e) {
        return false;
    }
}

function nx_schema_statements_reparacion(string $sql): array
{
    $out = [];
    foreach (nx_sql_split_statements($sql) as $stmt) {
        if (preg_match('/^\s*DROP\s+TABLE/i', $stmt)) {
            continue;
        }
        $out[] = $stmt;
    }
    return $out;
}
