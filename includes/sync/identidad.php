<?php
require_once __DIR__ . '/../nx_paths.php';

if (!function_exists('nx_caja_id_es_valido')) {
    function nx_caja_id_es_valido(string $id): bool
    {
        return (bool) preg_match('/^C[0-9]{1,3}$/', $id);
    }
}

if (!function_exists('nx_uid')) {
    function nx_uid(string $cajaId, int|string $pkLocal): string
    {
        return $cajaId . '-' . $pkLocal;
    }
}

if (!function_exists('pos_caja_id')) {
    function pos_caja_id(): string
    {
        $file = getenv('NX_CAJA_ID_FILE');
        if (!is_string($file) || $file === '') {
            $file = pos_data_path('caja_id.txt', false);
        }
        $val = @file_get_contents($file);
        if (is_string($val)) {
            $val = trim($val);
            if (nx_caja_id_es_valido($val)) {
                return $val;
            }
        }
        return 'C1';
    }
}
