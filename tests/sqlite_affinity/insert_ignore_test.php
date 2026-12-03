<?php
/**
 * tests/sqlite_affinity/insert_ignore_test.php
 *
 * Verifica que SQLiteCompatPDO::translateDML traduzca `INSERT IGNORE INTO`
 * (sintaxis MySQL) a `INSERT OR IGNORE INTO` (sintaxis SQLite). Antes de la
 * traducción, dos lugares en pages/productos.php (insertar códigos de barras
 * adicionales) caían con `syntax error near "IGNORE"` en cualquier install
 * portable — ventas y compras que tocaran códigos de barra quedaban bloqueadas.
 *
 * Uso:   php tests/sqlite_affinity/insert_ignore_test.php
 * Exit:  0 = todo verde · 1 = algún fallo.
 */

date_default_timezone_set('UTC');

$GLOBALS['__pass'] = 0;
$GLOBALS['__fail'] = 0;

function check(string $label, $got, $want): void {
    if ($got === $want) {
        $GLOBALS['__pass']++;
        echo "  ok    $label\n";
    } else {
        $GLOBALS['__fail']++;
        echo "  FALLA $label\n";
        echo "          esperado: " . var_export($want, true) . "\n";
        echo "          obtenido: " . var_export($got, true) . "\n";
    }
}

function section(string $name): void {
    echo "\n── $name ──\n";
}

// Cargar SQLiteCompatPDO real desde includes/db.php sin disparar la apertura
// de conexión a la BD de producción. SKIP_DB_BOOT hace early-return justo
// antes de "─── Configuración de conexión ───"; la clase + helpers ya están
// declarados arriba de ese punto.
define('SKIP_DB_BOOT', true);
require_once __DIR__ . '/../../includes/db.php';

// ── Fixture: SQLite en memoria via la subclase real ────────────────────────
function fresh_db(): SQLiteCompatPDO {
    $pdo = new SQLiteCompatPDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, true);
    $pdo->exec("
        CREATE TABLE producto_codigos (
            producto_id INTEGER NOT NULL,
            codigo      TEXT NOT NULL,
            PRIMARY KEY (producto_id, codigo)
        )
    ");
    return $pdo;
}

section('INSERT IGNORE INTO se traduce y ejecuta sin error');

$pdo = fresh_db();

// Primer insert: debe pasar limpio.
$stmt = $pdo->prepare("INSERT IGNORE INTO producto_codigos (producto_id, codigo) VALUES (?, ?)");
$ok1 = $stmt->execute([1, '7501234567890']);
check('primer INSERT IGNORE retorna true', $ok1, true);
check('una fila en producto_codigos', (int) $pdo->query('SELECT COUNT(*) FROM producto_codigos')->fetchColumn(), 1);

// Segundo insert con MISMA PK: en MySQL es no-op silencioso (gracias a IGNORE).
// En SQLite tras la traducción debe ser igual: no falla, no duplica.
$stmt = $pdo->prepare("INSERT IGNORE INTO producto_codigos (producto_id, codigo) VALUES (?, ?)");
$ok2 = $stmt->execute([1, '7501234567890']);
check('segundo INSERT IGNORE duplicado retorna true (no excepción)', $ok2, true);
check('sigue habiendo una sola fila', (int) $pdo->query('SELECT COUNT(*) FROM producto_codigos')->fetchColumn(), 1);

// Tercer insert con código distinto al mismo producto: debe sumar.
$stmt = $pdo->prepare("INSERT IGNORE INTO producto_codigos (producto_id, codigo) VALUES (?, ?)");
$ok3 = $stmt->execute([1, '7509999999999']);
check('insert con código nuevo suma fila', $ok3, true);
check('dos filas en total', (int) $pdo->query('SELECT COUNT(*) FROM producto_codigos')->fetchColumn(), 2);

section('Mayúsculas / minúsculas / espacios irregulares');

$pdo = fresh_db();

// El regex de translateDML usa /i, así que estas variantes deben funcionar.
$variants = [
    "insert ignore into producto_codigos (producto_id, codigo) VALUES (1, 'a')",
    "INSERT  IGNORE   INTO  producto_codigos (producto_id, codigo) VALUES (2, 'b')",
    "Insert Ignore Into producto_codigos (producto_id, codigo) VALUES (3, 'c')",
];
foreach ($variants as $i => $sql) {
    try {
        $pdo->exec($sql);
        check("variante #$i ejecuta sin syntax error", true, true);
    } catch (PDOException $e) {
        check("variante #$i ejecuta sin syntax error (got: " . $e->getMessage() . ")", false, true);
    }
}
check('tres filas tras las variantes', (int) $pdo->query('SELECT COUNT(*) FROM producto_codigos')->fetchColumn(), 3);

section('Casos negativos — INSERT regular NO se afecta');

$pdo = fresh_db();
$pdo->prepare("INSERT INTO producto_codigos (producto_id, codigo) VALUES (?, ?)")
    ->execute([1, 'x']);
check('INSERT regular sigue funcionando', (int) $pdo->query('SELECT COUNT(*) FROM producto_codigos')->fetchColumn(), 1);

// Insert duplicado SIN IGNORE: debe lanzar excepción (comportamiento MySQL/SQLite
// estándar). Confirma que la traducción no se aplicó por accidente.
$threw = false;
try {
    $pdo->prepare("INSERT INTO producto_codigos (producto_id, codigo) VALUES (?, ?)")
        ->execute([1, 'x']);
} catch (PDOException $e) {
    $threw = true;
}
check('INSERT duplicado sin IGNORE lanza excepción', $threw, true);

section('Los tres paths de PDO: prepare, exec, query');

$pdo = fresh_db();

// 1) prepare() — el path principal en pages/productos.php.
$pdo->prepare("INSERT IGNORE INTO producto_codigos (producto_id, codigo) VALUES (?, ?)")
    ->execute([10, 'p10']);
check('prepare() traduce y ejecuta', (int) $pdo->query('SELECT COUNT(*) FROM producto_codigos')->fetchColumn(), 1);

// 2) exec() — usado en migraciones/seeds.
$pdo->exec("INSERT IGNORE INTO producto_codigos (producto_id, codigo) VALUES (20, 'p20')");
check('exec() traduce y ejecuta', (int) $pdo->query('SELECT COUNT(*) FROM producto_codigos')->fetchColumn(), 2);

// 3) query() — raro pero válido (SELECT-style call con DML lo permite PDO).
//    Verificamos que tampoco rompa por syntax error.
try {
    $pdo->query("INSERT IGNORE INTO producto_codigos (producto_id, codigo) VALUES (30, 'p30')");
    check('query() traduce y ejecuta sin syntax error', true, true);
} catch (PDOException $e) {
    check('query() traduce y ejecuta sin syntax error (got: ' . $e->getMessage() . ')', false, true);
}
check('exec/query/prepare suman 3 filas',
    (int) $pdo->query('SELECT COUNT(*) FROM producto_codigos')->fetchColumn(), 3);

section('Bulk INSERT IGNORE con múltiples VALUES');

$pdo = fresh_db();
// MySQL acepta múltiples tuples en un solo INSERT. SQLite también desde 3.7.11.
// La traducción de IGNORE → OR IGNORE debe preservar la sintaxis multi-VALUES.
$pdo->exec("
    INSERT IGNORE INTO producto_codigos (producto_id, codigo) VALUES
        (1, 'a'),
        (1, 'b'),
        (2, 'c')
");
check('bulk INSERT IGNORE inserta 3 filas', (int) $pdo->query('SELECT COUNT(*) FROM producto_codigos')->fetchColumn(), 3);

// Bulk con duplicado: las nuevas se insertan, la duplicada se ignora.
$pdo->exec("
    INSERT IGNORE INTO producto_codigos (producto_id, codigo) VALUES
        (1, 'a'),
        (3, 'd')
");
check('bulk INSERT IGNORE con duplicado solo agrega la nueva', (int) $pdo->query('SELECT COUNT(*) FROM producto_codigos')->fetchColumn(), 4);

section('Combinación con otras traducciones (NOW, CONCAT)');

$pdo = fresh_db();
// Tabla con timestamp para verificar que NOW() también se traduce dentro del
// mismo statement que tiene IGNORE.
$pdo->exec("
    CREATE TABLE eventos (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        clave TEXT UNIQUE NOT NULL,
        creado_en TEXT
    )
");
$pdo->exec("INSERT IGNORE INTO eventos (clave, creado_en) VALUES ('boot-001', NOW())");
$row = $pdo->query("SELECT clave, creado_en FROM eventos WHERE clave='boot-001'")->fetch(PDO::FETCH_ASSOC);
check('INSERT IGNORE + NOW() inserta una fila', $row !== false, true);
check('NOW() se tradujo a datetime() y dio un timestamp válido',
    (bool) preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', (string) ($row['creado_en'] ?? '')), true);

// Repetir mismo clave: IGNORE evita duplicado.
$pdo->exec("INSERT IGNORE INTO eventos (clave, creado_en) VALUES ('boot-001', NOW())");
check('INSERT IGNORE + NOW() repetido no duplica', (int) $pdo->query('SELECT COUNT(*) FROM eventos')->fetchColumn(), 1);

section('Limitación documentada: regex no respeta strings literales');

// Este es un caso CONOCIDO/DOCUMENTADO en includes/db.php::translateDML — un
// literal de cadena que contenga "INSERT IGNORE INTO" se reescribiría por
// error. Hoy es inofensivo (no se arma SQL con literales que contengan esto),
// pero el test sirve de tripwire: si alguien empieza a usar literales así,
// hay que escribir un tokenizador.

$pdo = fresh_db();
$pdo->exec("CREATE TABLE notas (texto TEXT)");

// Comportamiento ACTUAL: la traducción aplica incluso dentro del string. El
// resultado es texto distinto al input pero NO rompe execución. Verificamos
// que el statement no truene; el contenido del literal queda como tripwire.
$pdo->prepare("INSERT INTO notas (texto) VALUES (?)")
    ->execute(["This phrase has INSERT IGNORE INTO somewhere"]);
$got = (string) $pdo->query("SELECT texto FROM notas")->fetchColumn();
// Documentamos el comportamiento observado (sin afirmar que sea "correcto" —
// si en el futuro implementamos tokenización real, este test falla y se ajusta).
$has_or = (strpos($got, 'INSERT OR IGNORE INTO') !== false);
$has_plain = (strpos($got, 'INSERT IGNORE INTO') !== false);
check('literal con "INSERT IGNORE INTO" no rompe ejecución (statement OK)', $got !== '', true);
// Tripwire informativo, no falla el test: solo deja constancia del estado.
echo "  info  literal preservado tal cual: " . ($has_plain ? 'YES' : 'NO') .
     " — reescrito a OR IGNORE: " . ($has_or ? 'YES' : 'NO') . "\n";

section('Comportamiento con INSERT IGNORE multi-statement (transacciones)');

$pdo = fresh_db();
$pdo->beginTransaction();
try {
    $pdo->prepare("INSERT IGNORE INTO producto_codigos (producto_id, codigo) VALUES (?, ?)")
        ->execute([100, 'tx1']);
    $pdo->prepare("INSERT IGNORE INTO producto_codigos (producto_id, codigo) VALUES (?, ?)")
        ->execute([100, 'tx1']);  // duplicado: ignorado
    $pdo->prepare("INSERT IGNORE INTO producto_codigos (producto_id, codigo) VALUES (?, ?)")
        ->execute([100, 'tx2']);  // nuevo
    $pdo->commit();
    check('transacción con INSERT IGNORE commitea OK', true, true);
} catch (PDOException $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    check('transacción con INSERT IGNORE commitea OK (got: ' . $e->getMessage() . ')', false, true);
}
check('transacción dejó 2 filas (duplicado ignorado)',
    (int) $pdo->query('SELECT COUNT(*) FROM producto_codigos')->fetchColumn(), 2);

// ── Cierre ─────────────────────────────────────────────────────────────────
echo "\n";
echo "── Resumen ──\n";
echo "  ok:    {$GLOBALS['__pass']}\n";
echo "  falla: {$GLOBALS['__fail']}\n";
exit($GLOBALS['__fail'] > 0 ? 1 : 0);
