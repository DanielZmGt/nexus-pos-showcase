<?php

if (!defined('LOG_BRAND')) {
    $__log_brand = getenv('POS_LOG_BRAND');
    define('LOG_BRAND', (is_string($__log_brand) && $__log_brand !== '') ? $__log_brand : 'Nexus');
    unset($__log_brand);
}
if (!defined('LOG_BRAND_PREFIX')) {
    define('LOG_BRAND_PREFIX', '[' . LOG_BRAND . ']');
}

// [showcase] Excerpt of includes/db.php (~2,900 lines in the source). Kept: the
// SQLite/MySQL compatibility layer, the idempotent schema helpers, and the engine
// selection + LAN fallback at boot. Omitted: ~60 ensure_schema_* migrations and
// internal markers unrelated to the data layer.

require_once __DIR__ . '/sql_split.php';

class SQLiteCompatPDO extends PDO
{

    public function exec(string $statement): int|false
    {
        return parent::exec(self::translate($statement));
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $query = self::translate($query);
        if ($fetchMode === null) {
            return parent::query($query);
        }
        if (empty($fetchModeArgs)) {
            return parent::query($query, $fetchMode);
        }
        return parent::query($query, $fetchMode, ...$fetchModeArgs);
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return parent::prepare(self::translateDML($query), $options);
    }

    private static function translate(string $sql): string
    {
        $t = ltrim($sql);

        if (preg_match('/^SET\s+(NAMES|FOREIGN_KEY_CHECKS|SQL_MODE|time_zone)\b/i', $t)) {
            return 'SELECT 1';
        }

        if (preg_match('/^SHOW\s+TABLES\b/i', $t)) {
            return "SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%' ORDER BY name";
        }

        if (preg_match('/^SHOW\s+CREATE\s+TABLE\s+`?(\w+)`?/i', $t, $m)) {
            $tbl = $m[1];
            return "SELECT name, sql FROM sqlite_master WHERE type='table' AND name='$tbl'";
        }

        if (preg_match("/^SHOW\s+COLUMNS\s+FROM\s+`?(\\w+)`?\\s+LIKE\\s+'(\\w+)'/i", $t, $m)) {
            return "SELECT name FROM pragma_table_info('" . $m[1] . "') WHERE name='" . $m[2] . "'";
        }

        if (preg_match('/^DESCRIBE\s+`?(\w+)`?/i', $t, $m)) {
            return "SELECT name FROM pragma_table_info('" . $m[1] . "')";
        }

        if (preg_match('/^SHOW\s+COLUMNS\s+FROM\s+`?(\w+)`?\s*;?\s*$/i', $t, $m)) {
            return "SELECT name FROM pragma_table_info('" . $m[1] . "')";
        }

        if (preg_match('/^(?:CREATE|ALTER)\s+TABLE\b/i', $t)) {
            return self::translateDDL($sql);
        }

        return self::translateDML($sql);
    }

    private static function translateDDL(string $sql): string
    {

        $sql = preg_replace(
            '/\)\s*(ENGINE\s*=\s*\S+)?\s*(DEFAULT\s+CHARSET\s*=\s*\S+)?\s*(COLLATE\s*(=\s*)?\S+)?\s*(AUTO_INCREMENT\s*=\s*\d+)?\s*;?\s*\z/i',
            ')',
            $sql
        );

        $sql = preg_replace('/\bENUM\s*\([^)]+\)/i', 'TEXT', $sql);

        $sql = preg_replace('/\bINT\b\s+AUTO_INCREMENT\s+PRIMARY\s+KEY\b/i', 'INTEGER PRIMARY KEY AUTOINCREMENT', $sql);
        $sql = preg_replace('/\bINT\b\s+NOT\s+NULL\s+AUTO_INCREMENT\b/i',     'INTEGER NOT NULL',   $sql);
        $sql = preg_replace('/\s+AUTO_INCREMENT\b/i', '', $sql);

        $sql = preg_replace('/,\s*(?:UNIQUE\s+)?(?:KEY|INDEX)\s+`?\w+`?\s*\([^)]+\)/i', '', $sql);

        $sql = preg_replace('/\s+ON\s+UPDATE\s+CURRENT_TIMESTAMP\b/i', '', $sql);

        $sql = preg_replace('/\bDEFAULT\s+CURRENT_TIMESTAMP\b/i', "DEFAULT (datetime('now','localtime'))", $sql);
        $sql = preg_replace("/\bDEFAULT\s+\(\s*datetime\('now'\)\s*\)/i", "DEFAULT (datetime('now','localtime'))", $sql);

        $sql = preg_replace(
            '/(?<![\w_])(DATETIME|TIMESTAMP|LONGTEXT|MEDIUMTEXT|DATE|TIME)(?![\w_(])/i',
            'TEXT',
            $sql
        );

        return self::translateDML($sql);
    }

    private static function translateDML(string $sql): string
    {

        if (!empty($GLOBALS['__pos_tz_local'])) {
            $sql = preg_replace('/\bDATE\s*\(\s*NOW\s*\(\s*\)\s*\)/i', "'" . date('Y-m-d') . "'", $sql);
            $sql = preg_replace('/\bNOW\s*\(\s*\)/i', "'" . date('Y-m-d H:i:s') . "'", $sql);
            $sql = preg_replace('/\bCURRENT_TIMESTAMP\b/i', "'" . date('Y-m-d H:i:s') . "'", $sql);
        } else {
            $sql = preg_replace('/\bDATE\s*\(\s*NOW\s*\(\s*\)\s*\)/i', "date('now')", $sql);
            $sql = preg_replace('/\bNOW\s*\(\s*\)/i', "datetime('now')", $sql);
        }

        $sql = preg_replace_callback(
            '/\bCONCAT\s*\(\s*([^()]+?)\s*\)/i',
            function ($m) {
                $args = preg_split('/\s*,\s*/', $m[1]);
                return '(' . implode(' || ', $args) . ')';
            },
            $sql
        );

        $sql = preg_replace('/\bINSERT\s+IGNORE\s+INTO\b/i', 'INSERT OR IGNORE INTO', $sql);

        return $sql;
    }
}

function db_has_column(PDO $conn, string $table, string $column): bool
{
    try {
        $driver = $conn->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'sqlite') {
            $res = $conn->query("PRAGMA table_info($table)");
            if ($res) {
                while ($row = $res->fetch(PDO::FETCH_ASSOC)) {
                    if (isset($row['name']) && strtolower($row['name']) === strtolower($column)) {
                        return true;
                    }
                }
            }
            return false;
        } else {

            $stmt = $conn->query("SHOW COLUMNS FROM `$table` LIKE '$column'");
            return $stmt && $stmt->rowCount() > 0;
        }
    } catch (Exception $e) {
        return false;
    }
}

function nx_schema_ident_ok(string $ident): bool
{
    return preg_match('/^[A-Za-z0-9_]+$/', $ident) === 1;
}

function nx_schema_brecha_anotar(string $clave, string $detalle): void
{
    if (!isset($GLOBALS['__nx_schema_brechas']) || !is_array($GLOBALS['__nx_schema_brechas'])) {
        $GLOBALS['__nx_schema_brechas'] = [];
    }
    $GLOBALS['__nx_schema_brechas'][$clave] = $detalle;
}

function nx_schema_brechas_reset(): void
{
    $GLOBALS['__nx_schema_brechas'] = [];
    $GLOBALS['__nx_schema_tablas_prometidas'] = [];
}

function nx_schema_columna(PDO $conn, string $tabla, string $col, string $ddl): bool
{
    if (!nx_schema_ident_ok($tabla) || !nx_schema_ident_ok($col)) {
        nx_schema_brecha_anotar($tabla . '.' . $col, 'identificador no soportado');
        return false;
    }
    if (db_has_column($conn, $tabla, $col)) {
        return true;
    }
    $detalle = '';
    try {
        $conn->exec("ALTER TABLE {$tabla} ADD COLUMN {$col} {$ddl}");
    } catch (Throwable $e) {
        $detalle = $e->getMessage();
    }
    if (db_has_column($conn, $tabla, $col)) {
        return true;
    }
    nx_schema_brecha_anotar(
        $tabla . '.' . $col,
        $detalle !== '' ? $detalle : 'la columna sigue ausente despues del ALTER'
    );
    return false;
}

function nx_schema_tabla(PDO $conn, string $tabla, string $cuerpo, bool $registrar = true): bool
{
    if (!nx_schema_ident_ok($tabla)) {
        nx_schema_brecha_anotar($tabla, 'identificador no soportado');
        return false;
    }
    if ($registrar) {
        if (!isset($GLOBALS['__nx_schema_tablas_prometidas']) || !is_array($GLOBALS['__nx_schema_tablas_prometidas'])) {
            $GLOBALS['__nx_schema_tablas_prometidas'] = [];
        }
        if (!isset($GLOBALS['__nx_schema_tablas_prometidas'][$tabla])) {
            $GLOBALS['__nx_schema_tablas_prometidas'][$tabla] = '';
        }
    }
    try {
        $conn->exec("CREATE TABLE IF NOT EXISTS {$tabla} (\n{$cuerpo}\n)");
        return true;
    } catch (Throwable $e) {
        if ($registrar) {
            $GLOBALS['__nx_schema_tablas_prometidas'][$tabla] = $e->getMessage();
        }
        return false;
    }
}

const NX_SCHEMA_CENSO_FALLIDO = 'censo fallido';

// ... ensure_schema_* migrations omitted ...

class NxBdLanNoDisponible extends RuntimeException
{
}

function nx_bd_degradada(): bool
{
    return !empty($GLOBALS['__nx_bd_degradada']);
}

function nx_bd_degradada_marcar(bool $degradada = true): void
{
    $GLOBALS['__nx_bd_degradada'] = $degradada;
}

function nx_bd_lan_configurado(): bool
{
    require_once __DIR__ . '/lan_db_config.php';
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

function nx_bd_timeout_mysql(): int
{
    $crudo = getenv('POS_DB_TIMEOUT');
    if (!is_string($crudo) || !preg_match('/^\s*\d+\s*$/', $crudo)) {
        return 3;
    }
    $segundos = (int) trim($crudo);
    if ($segundos < 1) {
        return 1;
    }
    if ($segundos > 30) {
        return 30;
    }
    return $segundos;
}

function nx_bd_fatal(int $http, string $html): void
{
    http_response_code($http);
    echo $html;
    exit(PHP_SAPI === 'cli' ? 1 : 0);
}

function nx_espejo_ruta(): string
{
    $override = getenv('NX_ESPEJO_FILE');
    if (is_string($override) && trim($override) !== '') {
        return trim($override);
    }
    require_once __DIR__ . '/nx_paths.php';
    return rtrim(pos_data_dir(), "/\\") . DIRECTORY_SEPARATOR . 'espejo.sqlite';
}

function nx_espejo_utilizable(string $ruta): bool
{
    clearstatcache(true, $ruta);
    if (!is_file($ruta) || (int) @filesize($ruta) <= 0) {
        return false;
    }
    try {
        $pdo = new PDO('sqlite:' . $ruta);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        foreach (['productos', 'usuarios'] as $tabla) {
            $st = $pdo->prepare("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = ?");
            $st->execute([$tabla]);
            if ((int) $st->fetchColumn() === 0) {
                return false;
            }
        }
    } catch (Throwable $e) {
        return false;
    }
    return true;
}

function nx_bd_abrir_espejo(string $ruta): PDO
{
    $pdo = new SQLiteCompatPDO('sqlite:' . $ruta);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec("PRAGMA foreign_keys = ON");
    $pdo->exec("PRAGMA journal_mode = WAL");
    $pdo->exec("PRAGMA busy_timeout = 5000");
    $pdo->exec("PRAGMA synchronous = NORMAL");
    return $pdo;
}

function nx_bd_falta_driver_mysql(Throwable $e): bool
{
    return stripos($e->getMessage(), 'could not find driver') !== false;
}

function nx_bd_mysql_inalcanzable(Throwable $e): bool
{
    return in_array((int) $e->getCode(), [0, 2002, 2003, 2004, 2005, 2006, 2013], true);
}

function nx_bd_abrir_lan(callable $abrir_mysql, string $espejo): PDO
{
    try {
        $conn = $abrir_mysql();
        nx_bd_degradada_marcar(false);
        return $conn;
    } catch (Throwable $e) {
        nx_bd_degradada_marcar(false);

        if (nx_bd_falta_driver_mysql($e)) {
            throw new NxBdLanNoDisponible(
                'Esta caja apunta al servidor de la tienda pero el conector pdo_mysql no está habilitado en php.ini',
                0,
                $e
            );
        }

        if (!nx_bd_mysql_inalcanzable($e)) {
            throw $e;
        }

        if (!nx_espejo_utilizable($espejo)) {
            throw new NxBdLanNoDisponible(
                'El servidor de la tienda no responde y esta caja no tiene un espejo local utilizable en ' . $espejo,
                0,
                $e
            );
        }

        $conn = nx_bd_abrir_espejo($espejo);
        nx_bd_degradada_marcar(true);
        error_log(LOG_BRAND_PREFIX . ' Servidor de la tienda inalcanzable (' . $e->getMessage() . '); la caja opera degradada contra ' . $espejo);
        return $conn;
    }
}

if (defined('SKIP_DB_BOOT') && SKIP_DB_BOOT) return;

require_once __DIR__ . '/nx_paths.php';

$_app_root   = __DIR__ . '/../';
$_portable   = file_exists($_app_root . '.portable');
$_lan_espejo = null;

if ($_portable) {

    $data_dir_app = rtrim(pos_app_root() . DIRECTORY_SEPARATOR . 'data', "/\\");
    $app_sqlite   = $data_dir_app . DIRECTORY_SEPARATOR . 'proyecto.sqlite';
    $canonical    = rtrim(pos_data_dir(), "/\\");
    $canon_sqlite = $canonical . DIRECTORY_SEPARATOR . 'proyecto.sqlite';

    if ($canonical !== $data_dir_app && is_file($app_sqlite)) {
        nx_db_grandfather_migrate($data_dir_app, $canonical);
    }

    $sqlite_file = (is_file($app_sqlite) && !is_file($canon_sqlite)) ? $app_sqlite : $canon_sqlite;
    $use_sqlite  = true;
} else {

    $sqlite_file = $_app_root . 'proyecto.sqlite';
    $use_sqlite  = file_exists($sqlite_file);
}

if (nx_bd_lan_configurado()) {
    $_lan_espejo = nx_espejo_ruta();
    $use_sqlite  = false;
}

if ($use_sqlite) {

    try {
        $data_dir = dirname($sqlite_file);
        if (!is_dir($data_dir)) {
            @mkdir($data_dir, 0700, true);
        } else {

            @chmod($data_dir, 0700);
        }

        $conn = new SQLiteCompatPDO("sqlite:$sqlite_file");
        $conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $conn->exec("PRAGMA foreign_keys = ON");
        $conn->exec("PRAGMA journal_mode = WAL");

        $conn->exec("PRAGMA busy_timeout = 5000");

        $conn->exec("PRAGMA synchronous = NORMAL");

        $schema_complete = nx_schema_esta_completo($conn);

        if (!$schema_complete) {
            $schema_file = $_app_root . 'db/install_sqlite.sql';
            if (file_exists($schema_file)) {

                try {
                    $conn->exec('BEGIN EXCLUSIVE');

                    $still_missing = !nx_schema_esta_completo($conn);
                    if ($still_missing) {
                        $schema_sql = file_get_contents($schema_file);

                        $statements = nx_sql_split_statements($schema_sql);
                        foreach ($statements as $stmt_sql) {
                            if (stripos($stmt_sql, 'PRAGMA') === 0) {
                                continue;
                            }
                            try {
                                $conn->exec($stmt_sql);
                            } catch (PDOException $e) {
                                if (strpos($e->getMessage(), 'already exists') === false
                                    && strpos($e->getMessage(), 'duplicate column') === false) {
                                    error_log('DB Init warning: ' . $e->getMessage());
                                }
                            }
                        }
                    }
                    $conn->exec('COMMIT');
                } catch (PDOException $e) {

                    nx_schema_exec_tolerante($conn, 'ROLLBACK');
                    error_log(LOG_BRAND_PREFIX . ' Bootstrap de esquema SQLite incompleto: ' . $e->getMessage());
                }
            }
        }

        nx_schema_bootstrap($conn);
        nx_tz_boot($conn);

    } catch (PDOException $e) {
        error_log(LOG_BRAND_PREFIX . ' Error de conexión SQLite (' . $sqlite_file . '): ' . $e->getMessage());
        nx_bd_fatal(500, "<h2>Error de conexión a la base de datos</h2>"
            . "<p>No fue posible inicializar el almacenamiento local. Revise los logs del servidor o contacte al administrador.</p>");
    }

} else {

    $_lan_cfg_archivo = nx_lan_db_config_leer();
    if ($_lan_cfg_archivo !== null) {
        $host   = $_lan_cfg_archivo['host'];
        $port   = $_lan_cfg_archivo['port'];
        $user   = $_lan_cfg_archivo['user'];
        $pass   = $_lan_cfg_archivo['pass'];
        $dbname = $_lan_cfg_archivo['db'];
    } else {
        $host   = getenv('POS_DB_HOST') ?: 'localhost';
        $port   = getenv('POS_DB_PORT') ?: '3307';
        $user   = getenv('POS_DB_USER') ?: 'root';
        $pass   = getenv('POS_DB_PASS') ?: '';
        $dbname = getenv('POS_DB_NAME') ?: 'pos_data';
    }

    $_abrir_mysql = static function () use ($host, $port, $user, $pass, $dbname) {
        $pdo = new PDO(
            "mysql:host=$host;port=$port;dbname=$dbname;charset=utf8",
            $user, $pass,
            [PDO::ATTR_TIMEOUT => nx_bd_timeout_mysql()]
        );
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        return $pdo;
    };

    try {
        $conn = ($_lan_espejo === null)
            ? $_abrir_mysql()
            : nx_bd_abrir_lan($_abrir_mysql, $_lan_espejo);

        try {
            $__tzoff = $conn->query(
                "SELECT TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(), NOW())"
            )->fetchColumn();
            if ($__tzoff !== false && $__tzoff !== null) {
                $GLOBALS['__pos_db_tz_offset'] = (int) $__tzoff;
            }
        } catch (Throwable $e) {}

        $conn->exec("SET time_zone = '+00:00'");

        if (!nx_schema_mysql_completo($conn)) {
            $schema_file = $_app_root . 'db/install.sql';
            if (file_exists($schema_file)) {
                $schema_sql = file_get_contents($schema_file);
                $statements = nx_schema_statements_reparacion($schema_sql);
                foreach ($statements as $stmt_sql) {
                    try {
                        $conn->exec($stmt_sql);
                    } catch (PDOException $e) {
                        $msg = $e->getMessage();
                        if (strpos($msg, 'already exists') === false
                            && strpos($msg, 'Duplicate entry') === false) {
                            error_log(LOG_BRAND_PREFIX . ' MySQL schema init warning: ' . $msg);
                        }
                    }
                }
            }
        }

        nx_schema_bootstrap($conn);
        nx_tz_boot($conn);

    } catch (NxBdLanNoDisponible $e) {
        $nx_eid = substr(sha1(microtime(true) . random_bytes(4)), 0, 8);
        error_log(LOG_BRAND_PREFIX . ' err_id=' . $nx_eid . ' host=' . $host . ':' . $port . ' ' . $e->getMessage());
        nx_bd_fatal(503, "<h2>Sin conexi&oacute;n al servidor de la tienda</h2>"
            . "<p>Esta caja usa la base de datos de la caja servidor y no fue posible conectarse, "
            . "as&iacute; que no puede operar todav&iacute;a en modo local.</p>"
            . "<p>Verifique que la caja servidor est&eacute; encendida y en la misma red, y vuelva a abrir el programa.</p>"
            . "<p>Referencia: " . htmlspecialchars($nx_eid, ENT_QUOTES) . "</p>");

    } catch (PDOException $e) {

        if ($e->getCode() == 1049) {
            try {
                $conn = new PDO(
                    "mysql:host=$host;port=$port;charset=utf8",
                    $user, $pass,
                    [PDO::ATTR_TIMEOUT => nx_bd_timeout_mysql()]
                );
                $conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
                try {
                    $__tzoff = $conn->query(
                        "SELECT TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(), NOW())"
                    )->fetchColumn();
                    if ($__tzoff !== false && $__tzoff !== null) {
                        $GLOBALS['__pos_db_tz_offset'] = (int) $__tzoff;
                    }
                } catch (Throwable $e) {}
                $conn->exec("SET time_zone = '+00:00'");
            } catch (PDOException $ex) {
                error_log(LOG_BRAND_PREFIX . ' Error de conexión MySQL (host=' . $host . ':' . $port . ', user=' . $user . '): ' . $ex->getMessage());
                nx_bd_fatal(500, "<h2>Error de conexión a la base de datos</h2>"
                    . "<p>No fue posible conectar al servidor MySQL. Revise los logs del servidor o contacte al administrador.</p>");
            }
        } else {
            error_log(LOG_BRAND_PREFIX . ' Error de conexión MySQL (host=' . $host . ':' . $port . ', user=' . $user . ', db=' . $dbname . '): ' . $e->getMessage());
            nx_bd_fatal(500, "<h2>Error de conexión a la base de datos</h2>"
                . "<p>No fue posible conectar al servidor MySQL. Revise los logs del servidor o contacte al administrador.</p>");
        }
    }
}
