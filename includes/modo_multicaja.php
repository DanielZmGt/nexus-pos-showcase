<?php

require_once __DIR__ . '/sync/lotes_gate.php';
require_once __DIR__ . '/lan_db_config.php';

if (!defined('NX_MODO_SOLO')) {
    define('NX_MODO_SOLO', 'solo');
}
if (!defined('NX_MODO_LAN')) {
    define('NX_MODO_LAN', 'lan');
}
if (!defined('NX_MODO_SUCURSALES')) {
    define('NX_MODO_SUCURSALES', 'sucursales');
}

if (!function_exists('nx_lan_mysql_configurado')) {
    function nx_lan_mysql_configurado(): bool
    {
        if (nx_lan_db_config_leer() !== null) {
            return true;
        }
        foreach (['POS_DB_HOST'] as $clave) {
            $valor = getenv($clave);
            if (is_string($valor) && trim($valor) !== '') {
                return true;
            }
        }
        return false;
    }
}

if (!function_exists('nx_modo_lan_detectado')) {
    function nx_modo_lan_detectado(PDO $conn): bool
    {
        try {
            if ((string) $conn->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
                return true;
            }
        } catch (\Throwable $e) {
            // El motor no contesto; la configuracion LAN en disco decide igual. Se loguea
            // porque una PDO que no sabe su driver es sintoma de otra cosa rota.
            error_log(NX_SYNC_ILEGIBLE . ' nx_modo_lan_detectado: no se pudo leer el driver de la conexion; decide la configuracion LAN: ' . $e->getMessage());
        }
        return nx_lan_mysql_configurado();
    }
}

if (!function_exists('nx_modo_multicaja_reset')) {
    function nx_modo_multicaja_reset(): void
    {
        unset($GLOBALS['__nx_modo_multicaja']);
    }
}

if (!function_exists('nx_modo_multicaja')) {
    function nx_modo_multicaja(PDO $conn): string
    {
        $cache = $GLOBALS['__nx_modo_multicaja'] ?? null;
        if (is_array($cache) && isset($cache['conn']) && $cache['conn'] === $conn) {
            return (string) $cache['modo'];
        }

        $falla      = null;
        $cluster    = nx_cluster_activo_verificado($conn, $falla);
        $verificado = $cluster !== null;
        if ($cluster === true) {
            $modo = NX_MODO_SUCURSALES;
        } elseif ($cluster === null) {
            // Sin poder leer sync_upstream el modo nunca es `solo`: esa es la respuesta que
            // abre las correcciones en sitio, y un UPDATE no viaja. Si la LAN se detecta
            // por su cuenta se queda en `lan` (el gate de degradado pregunta `=== lan`, y
            // `sucursales` lo apagaria sobre el espejo); si no, `sucursales`.
            $modo = nx_modo_lan_detectado($conn) ? NX_MODO_LAN : NX_MODO_SUCURSALES;
            error_log(NX_SYNC_ILEGIBLE . ' nx_modo_multicaja: no se pudo leer sync_upstream; se trata como ' . $modo . ' (nunca solo): ' . ($falla ? $falla->getMessage() : ''));
        } elseif (nx_modo_lan_detectado($conn)) {
            $modo = NX_MODO_LAN;
        } else {
            $modo = NX_MODO_SOLO;
        }

        $GLOBALS['__nx_modo_multicaja'] = ['conn' => $conn, 'modo' => $modo, 'verificado' => $verificado];
        return $modo;
    }
}

if (!function_exists('nx_modo_multicaja_verificado')) {
    /**
     * `false` cuando el modo que contesto nx_modo_multicaja() es la rama segura por
     * sync_upstream ilegible, no una configuracion confirmada. Decide solo la REDACCION
     * de una negativa: la negativa la decide `nx_modo_multicaja() !== NX_MODO_SOLO`, que
     * sigue cerrada. Sin esto el operador lee "con varias cajas conectadas" en una caja
     * que quiza trabaja sola, y busca la otra caja en vez de revisar el registro.
     */
    function nx_modo_multicaja_verificado(PDO $conn): bool
    {
        nx_modo_multicaja($conn);
        return (bool) ($GLOBALS['__nx_modo_multicaja']['verificado'] ?? true);
    }
}

if (!function_exists('nx_multicaja_no_verificado_texto')) {
    /** Texto de la negativa cuando no se pudo verificar el modo; `$accion` nombra lo negado. */
    function nx_multicaja_no_verificado_texto(string $accion): string
    {
        return 'No se pudo verificar si esta caja está conectada a otras cajas; por seguridad no se permite '
            . $accion . '. Recarga e intenta de nuevo; si el aviso sigue, revisa el registro de errores.';
    }
}

if (!function_exists('nx_lan_guardar_bloqueo')) {
    /**
     * Por que no se puede guardar la conexion LAN de esta caja, o `null` si se puede.
     * `cluster_ilegible` no es `conflicto_relevo`: con sync_upstream ilegible no se sabe
     * si hay relevo, y guardar LAN encima podria dejar la caja en los dos modos.
     */
    function nx_lan_guardar_bloqueo(PDO $conn): ?string
    {
        $falla   = null;
        $cluster = nx_cluster_activo_verificado($conn, $falla);
        if ($cluster === true) {
            return 'conflicto_relevo';
        }
        if ($cluster === null) {
            error_log(NX_SYNC_ILEGIBLE . ' nx_lan_guardar_bloqueo: no se pudo leer sync_upstream; no se guarda la conexion LAN: ' . ($falla ? $falla->getMessage() : ''));
            return 'cluster_ilegible';
        }
        return null;
    }
}

if (!function_exists('nx_modo_multicaja_conflicto')) {
    function nx_modo_multicaja_conflicto(PDO $conn): bool
    {
        // Conflicto es una configuracion doble CONFIRMADA; una lectura fallida no lo es.
        return nx_cluster_activo_verificado($conn) === true && nx_modo_lan_detectado($conn);
    }
}
