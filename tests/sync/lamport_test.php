<?php
define('SKIP_DB_BOOT', true);
require_once __DIR__ . '/../../includes/db.php';
require_once __DIR__ . '/../../includes/sync/lamport.php';

$fails = 0;
function check(bool $c, string $m): void {
    global $fails;
    if (!$c) { $fails++; fwrite(STDERR, "FAIL: $m\n"); } else { echo "ok: $m\n"; }
}

function fresh(): SQLiteCompatPDO {
    $pdo = new SQLiteCompatPDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec("CREATE TABLE sync_meta (clave VARCHAR(40) NOT NULL, valor BIGINT NOT NULL DEFAULT 0, PRIMARY KEY (clave))");
    return $pdo;
}

$pdo = fresh();
check(nx_lamport_actual($pdo) === 0, 'sin sembrar → actual 0');
check(nx_lamport_tick($pdo) === 1, 'primer tick → 1');
check(nx_lamport_tick($pdo) === 2, 'segundo tick → 2');
check(nx_lamport_actual($pdo) === 2, 'actual refleja 2');

check(nx_lamport_merge($pdo, 10) === 11, 'merge con 10 (actual 2) → 11');
check(nx_lamport_tick($pdo) === 12, 'tick tras merge → 12');
check(nx_lamport_merge($pdo, 5)  === 13, 'merge con 5 (actual 12, menor) → 13');

echo ($fails === 0) ? "\nPASS\n" : "\nFAILED ($fails)\n";
exit($fails === 0 ? 0 : 1);
