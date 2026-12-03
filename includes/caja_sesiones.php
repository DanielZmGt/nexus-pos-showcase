<?php

require_once __DIR__ . '/nx_errors.php';
require_once __DIR__ . '/audit.php';
require_once __DIR__ . '/sync/identidad.php';
require_once __DIR__ . '/autorizaciones_formato.php';

if (!defined('NX_CAJA_MONTO_CIERRE_DEFAULT')) {
    define('NX_CAJA_MONTO_CIERRE_DEFAULT', 10.00);
}

function caja_reset_cache(): void
{
    $GLOBALS['__caja_cfg_cache'] = null;
}

function _caja_config(PDO $conn): array
{
    if (isset($GLOBALS['__caja_cfg_cache']) && is_array($GLOBALS['__caja_cfg_cache'])) {
        return $GLOBALS['__caja_cfg_cache'];
    }
    // Sin try: si el SELECT falla (p.ej. una migracion de configuracion que no
    // corrio) la falla se propaga. Reportar "sesiones apagadas" dejaria cada venta
    // sin sesion_id, en silencio. Solo la fila ausente vale los defaults.
    $out = ['activa' => false, 'tolerancia' => 0.0, 'compartida' => false];
    $row = $conn->query("SELECT caja_sesiones_activa, caja_tolerancia, caja_sesion_compartida FROM configuracion WHERE id = 1")->fetch(PDO::FETCH_ASSOC);
    if ($row) {
        $out['activa'] = !empty($row['caja_sesiones_activa']);
        $out['tolerancia'] = max(0.0, (float) ($row['caja_tolerancia'] ?? 0));
        $out['compartida'] = $out['activa'] && !empty($row['caja_sesion_compartida']);
    }
    $GLOBALS['__caja_cfg_cache'] = $out;
    return $out;
}

// Corte a ciegas: ventas, esperado y diferencia los ve quien puede aprobar un
// cierre fuera de tolerancia (la misma regla que el esperado de una sesion en
// los reportes impresos); el resto cuenta su cajon sin ver esos montos.
function corte_ve_montos(): bool
{
    return isAdmin() || user_has_permission('cashbox.session.approve');
}

// Quien puede usar la pantalla del corte (pages/corte.php). Una sola regla para su gate
// de entrada y para todo el que decide mandar ahi (el tutor). PAGE_PERMISSION_MAP deja
// entrar con cashbox.cuts o cashbox.session; esto lo afina: cashbox.session es cerrar su
// propia caja y solo existe en modo sesiones; fuera de el la pantalla es el corte global.
function corte_pantalla_permitida(PDO $conn): bool
{
    if (isAdmin() || user_has_permission('cashbox.cuts')) {
        return true;
    }
    return user_has_permission('cashbox.session') && caja_modo_sesiones($conn);
}

// Cajero de un corte = quien lo CONTO. Unica fuente de la regla para toda
// superficie (tickets, historial, Reportes > Cortes, detalle, reportes impresos):
//   - sesion por usuario (caja_sesiones.compartida = 0): quien abrio la sesion; un
//     admin que la cierra por ella no se la lleva.
//   - sesion de caja compartida (compartida = 1): quien la cerro (cortes_caja.usuario_id,
//     que corte_cerrar() estampa con quien cierra).
//   - sesion anterior a la columna (compartida NULL, incluida una que seguia abierta
//     al actualizar): quien la cerro, como se atribuia antes. No se sabe en que modo se
//     abrio, y leerla por usuario le cambiaria el cajero al historial de toda caja
//     compartida. COALESCE(..., 1) y no "= 0" a secas: con NULL, NOT (...) daria NULL
//     y el predicado perderia la fila.
//   - corte global, sin sesion: cortes_caja.usuario_id, tambien quien cerro.
// Devuelve el JOIN a caja_sesiones, la expresion del id del cajero y el predicado
// "este corte es de :uid" escrito columna contra bind (una expresion contra un bind
// de texto nunca iguala en SQLite). El predicado lleva dos marcadores, $ph1 y $ph2,
// que reciben el mismo id: ? para consultas posicionales, :nombre para nombradas.
function nx_corte_cajero_sql(string $cc = 'cc', string $cs = 'cs', string $ph1 = '?', string $ph2 = '?'): array
{
    $porUsuario = "({$cs}.id IS NOT NULL AND COALESCE({$cs}.compartida, 1) = 0)";
    return [
        'join'      => "LEFT JOIN caja_sesiones {$cs} ON {$cs}.id = {$cc}.sesion_id",
        'expr'      => "CASE WHEN {$porUsuario} THEN {$cs}.usuario_id ELSE {$cc}.usuario_id END",
        'predicado' => "(({$porUsuario} AND {$cs}.usuario_id = {$ph1}) OR (NOT {$porUsuario} AND {$cc}.usuario_id = {$ph2}))",
    ];
}

// ?Es el corte $corte_id de $usuario_id segun nx_corte_cajero_sql()? Lo usan los
// gates de reimpresion; un error de lectura se propaga (negar por error no es
// "no es tuyo", y dejar pasar tampoco).
function nx_corte_es_de(PDO $conn, int $corte_id, int $usuario_id): bool
{
    $q = nx_corte_cajero_sql();
    $st = $conn->prepare("SELECT 1 FROM cortes_caja cc {$q['join']} WHERE cc.id = ? AND {$q['predicado']}");
    $st->execute([$corte_id, $usuario_id, $usuario_id]);
    return $st->fetchColumn() !== false;
}

// Corte a ciegas: cada cierre que sale fuera de tolerancia se deshace y solo le dice
// a la cajera "necesitas un aprobador". Sin memoria, eso es un oraculo: bajando el
// conteo de a poco llegaria a uno que cierre sin aprobacion. Por eso cada intento
// fuera de tolerancia se asienta (con el conteo declarado), y desde el primero todo
// cierre ciego de ese periodo exige aprobador. El periodo es la sesion
// (caja_sesiones) o, en el corte global, el corte abierto (cortes_caja).
const NX_CORTE_INTENTO_ACCIONES = [
    'caja_sesiones' => 'caja.conteo_revelado',
    'cortes_caja'   => 'corte.diferencia_revelada',
];

// Asienta un intento fuera de tolerancia. A diferencia de audit_log(), NO falla suave:
// un intento que no quedo escrito reabre el oraculo, asi que el endpoint debe
// responder error en vez de "necesitas un aprobador".
function corte_intento_registrar(PDO $conn, string $entidad_tipo, int $entidad_id, array $payload): void
{
    $accion = NX_CORTE_INTENTO_ACCIONES[$entidad_tipo] ?? null;
    if ($accion === null || $entidad_id <= 0) {
        throw new InvalidArgumentException('corte_intento_registrar: periodo invalido');
    }
    $st = $conn->prepare(
        "INSERT INTO audit_log (usuario_id, accion, entidad_tipo, entidad_id, payload, ip, user_agent, creado)
         VALUES (?, ?, ?, ?, ?, ?, ?, NOW())"
    );
    $st->execute([
        isset($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : null,
        $accion, $entidad_tipo, $entidad_id,
        json_encode($payload, JSON_UNESCAPED_UNICODE),
        isset($_SERVER['REMOTE_ADDR']) ? substr((string) $_SERVER['REMOTE_ADDR'], 0, 45) : null,
        isset($_SERVER['HTTP_USER_AGENT']) ? substr((string) $_SERVER['HTTP_USER_AGENT'], 0, 255) : null,
    ]);
}

// Puede escribirse la bitacora de intentos? Si no, un cierre ciego fuera de tolerancia
// responde error (corte_intento_registrar lanza) y uno dentro cierra: "error" vs "cerro"
// vuelve a ser el oraculo. Por eso el cierre ciego se sondea ANTES de intentar, y si la
// bitacora no se deja escribir se rechaza cuadre o no. La sonda inserta y deshace, sin
// dejar fila; con una transaccion del llamador abierta no puede sondear sin romperla.
function corte_bitacora_escribible(PDO $conn): bool
{
    if ($conn->inTransaction()) {
        return true;
    }
    try {
        $conn->beginTransaction();
        $conn->prepare("INSERT INTO audit_log (accion, entidad_tipo, entidad_id, payload, creado) VALUES ('corte.sonda_bitacora', NULL, NULL, NULL, NOW())")->execute();
        $conn->rollBack();
        return true;
    } catch (Throwable $e) {
        if ($conn->inTransaction()) {
            $conn->rollBack();
        }
        error_log('corte_bitacora_escribible: la bitacora de intentos no se deja escribir; se rechaza el cierre ciego: ' . $e->getMessage());
        return false;
    }
}

// Intentos fuera de tolerancia por periodo: [id => ['intentos' => n, 'primer_conteo' => ?float]].
// primer_conteo es null en intentos asentados antes de guardar el conteo. Un error de
// lectura se propaga: quien llama decide si eso es "exigir aprobador" o "no se sabe".
function corte_intentos_de(PDO $conn, string $entidad_tipo, array $ids): array
{
    $accion = NX_CORTE_INTENTO_ACCIONES[$entidad_tipo] ?? null;
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn ($i) => $i > 0)));
    if ($accion === null || $ids === []) {
        return [];
    }
    $st = $conn->prepare(
        'SELECT entidad_id, payload FROM audit_log WHERE accion = ? AND entidad_tipo = ? AND entidad_id IN ('
        . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY id'
    );
    $st->execute(array_merge([$accion, $entidad_tipo], $ids));
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $id = (int) $r['entidad_id'];
        $p = json_decode((string) $r['payload'], true);
        // Solo cuentan los intentos A CIEGAS: el de quien ve montos (revelado = true)
        // no es un tanteo sin esperado ni debe forzar aprobador a la cajera. Una fila
        // sin la marca es anterior a ella y se cuenta: el cierre de sesion ya era ciego.
        if (is_array($p) && ($p['revelado'] ?? false) === true) {
            continue;
        }
        if (!isset($out[$id])) {
            $out[$id] = [
                'intentos'      => 0,
                'primer_conteo' => (is_array($p) && isset($p['conteo']) && is_numeric($p['conteo'])) ? round((float) $p['conteo'], 2) : null,
            ];
        }
        $out[$id]['intentos']++;
    }
    return $out;
}

// Hubo un intento ciego fuera de tolerancia en la sesion de un corte cerrado? Para el
// papel del corte: true/false, o null si no se pudo leer (nunca false por un fallo, que
// borraria la nota sin avisar).
function corte_intento_previo_de_sesion(PDO $conn, int $sesion_id): ?bool
{
    if ($sesion_id <= 0) {
        return null;
    }
    try {
        return (corte_intentos_de($conn, 'caja_sesiones', [$sesion_id])[$sesion_id]['intentos'] ?? 0) > 0;
    } catch (Throwable $e) {
        error_log('corte_intento_previo_de_sesion: no se pudieron leer los intentos de la sesion ' . $sesion_id . ': ' . $e->getMessage());
        return null;
    }
}

// Debe este cierre ciego pedir aprobador aunque cuadre? Si ya hubo un intento fuera
// de tolerancia en el periodo, si. Si no se puede leer, tambien: fallar hacia pedir
// aprobador es la unica direccion que no reabre el oraculo.
function corte_intento_exige_aprobacion(PDO $conn, string $entidad_tipo, int $entidad_id): bool
{
    try {
        return (corte_intentos_de($conn, $entidad_tipo, [$entidad_id])[$entidad_id]['intentos'] ?? 0) > 0;
    } catch (Throwable $e) {
        error_log('corte_intento_exige_aprobacion: no se pudieron leer los intentos de ' . $entidad_tipo . '/' . $entidad_id . '; se exige aprobador: ' . $e->getMessage());
        return true;
    }
}

// Por que un cierre pide aprobador. 'fondo_sin_referente' e 'intento_previo' salen del
// periodo y nunca del conteo de este intento: con un intento previo el motivo es
// 'intento_previo' cuadre o no, porque un motivo que cambiara con el conteo le diria a
// la cajera si cuadra (el oraculo otra vez). null = nada exigia aprobador (un cierre de
// caja ajena, o un aprobador que firmo sin hacer falta).
function corte_motivo_aprobacion(bool $fondo_sin_referente, bool $intento_previo, bool $fuera_de_tolerancia): ?string
{
    if ($fondo_sin_referente) {
        return 'fondo_sin_referente';
    }
    if ($intento_previo) {
        return 'intento_previo';
    }
    return $fuera_de_tolerancia ? 'diferencia' : null;
}

// Un intento de cierre de sesion tal como lo hace ajax_caja_cerrar.php: si el periodo ya
// tuvo un intento ciego fuera de tolerancia, quien cierra a ciegas necesita aprobador
// aunque cuadre; si el cierre queda pidiendo aprobador, el intento se asienta por el
// registrador estricto (lanza si no pudo). Devuelve lo de caja_cerrar_sesion() mas
// 'intento_previo' (el turno ya tuvo un intento ciego fuera), 'motivo' (por que pide
// aprobador; null si cerro sin pedirlo) y 'motivo_aprobacion' (por que hizo falta el
// aprobador que firmo; null sin aprobador o si no hacia falta). Quien ve montos no es
// forzado: puede aprobar, y nunca conto a ciegas.
function caja_cierre_intentar(PDO $conn, array $opts, bool $ve_montos): array
{
    $sesion_id = (int) ($opts['sesion_id'] ?? 0);
    $aprobado  = isset($opts['aprobado_por']) && $opts['aprobado_por'] !== null ? (int) $opts['aprobado_por'] : null;
    // Hubo un intento ciego en el turno (lo haya hecho quien lo haya hecho: en caja
    // compartida el turno es del cajon). Solo fuerza a quien cierra a ciegas.
    $hubo_intento = corte_intento_exige_aprobacion($conn, 'caja_sesiones', $sesion_id);
    $intento_previo = !$ve_montos && $hubo_intento;
    // Con una solicitud aprobada a distancia ($opts['solicitud_id']) $forzar no estorba:
    // caja_cerrar_sesion() la consume antes de decidir (hay aprobador) o lanza.
    $forzar = $intento_previo && $aprobado === null;
    // Quien ve montos y cierra un turno con intento ciego previo queda como aprobador: no
    // se le fuerza nada, pero el cierre se hizo sabiendo del intento y el papel lo dice.
    $autoaprobo = $hubo_intento && $ve_montos && $aprobado === null && (int) ($opts['cerrado_por'] ?? 0) > 0;
    // Antes del cierre: si cierra, despues del commit no se lee nada mas.
    $tolerancia = caja_tolerancia($conn);

    $r = caja_cerrar_sesion($conn, array_merge($opts, ['forzar_aprobacion' => $forzar, 'firma_si_cierra' => $autoaprobo ? (int) $opts['cerrado_por'] : null]));
    $aprobado = $r['aprobado_por'] ?? $aprobado;

    $r['intento_previo'] = $hubo_intento;
    $r['motivo'] = null;
    $r['motivo_aprobacion'] = null;
    if (!$r['cerrada'] && $r['requiere_aprobacion']) {
        $r['motivo'] = corte_motivo_aprobacion(false, $intento_previo, true);
        corte_intento_registrar($conn, 'caja_sesiones', $sesion_id, [
            'cerrado_por' => (int) ($opts['cerrado_por'] ?? 0),
            'conteo'      => round((float) ($opts['conteo_total'] ?? 0), 2),
            'esperado'    => $r['esperado'],
            'diferencia'  => $r['diferencia'],
            'revelado'    => $ve_montos,
            'forzado'     => $forzar,
        ]);
    } elseif ($autoaprobo && $r['cerrada'] && (int) ($r['aprobado_por'] ?? 0) === (int) $opts['cerrado_por']) {
        $r['motivo_aprobacion'] = 'intento_previo';
    } elseif ($aprobado !== null) {
        $r['motivo_aprobacion'] = corte_motivo_aprobacion(false, $intento_previo, corte_fuera_de_tolerancia((float) $r['diferencia'], $tolerancia));
    }
    return $r;
}

// La decision de aprobador del corte global (ajax_process_corte.php), con el corte
// abierto como periodo. Va antes de corte_cerrar(), dentro de la transaccion del
// endpoint, que hace el rollback y asienta el intento si 'requiere_aprobacion'. A
// ciegas, un intento previo o un fondo sin referente exigen aprobador cuadre o no.
// Devuelve 'requiere_aprobacion', 'forzado', 'motivo' (para la respuesta; null si no
// requiere) y 'motivo_aprobacion' (null sin aprobador o si nada lo exigia).
function corte_global_aprobacion(PDO $conn, int $corte_id, float $diferencia, ?int $aprobado_por, bool $ve_montos, bool $fondo_sin_referente): array
{
    $intento_previo = !$ve_montos && corte_intento_exige_aprobacion($conn, 'cortes_caja', $corte_id);
    $fondo_sin_referente = !$ve_montos && $fondo_sin_referente;
    $forzado = $aprobado_por === null && ($fondo_sin_referente || $intento_previo);
    $requiere = corte_requiere_aprobacion($conn, $diferencia, $aprobado_por) || $forzado;
    return [
        'requiere_aprobacion' => $requiere,
        'forzado'             => $forzado,
        'motivo'              => $requiere ? corte_motivo_aprobacion($fondo_sin_referente, $intento_previo, true) : null,
        'motivo_aprobacion'   => $aprobado_por !== null
            ? corte_motivo_aprobacion($fondo_sin_referente, $intento_previo, corte_fuera_de_tolerancia($diferencia, caja_tolerancia($conn)))
            : null,
    ];
}

// Lo que los dos cierres le responden al navegador. A ciegas (sin corte_ve_montos())
// nunca va el esperado ni la diferencia, ni como llave ni dentro de otra: con el
// numero en mano la cajera tantearia un conteo que cuadre. Una sola copia por
// respuesta, para que un endpoint no pueda colar el dato en una llave permitida.
// El motivo si va: corte_motivo_aprobacion() no depende del conteo.
function caja_cierre_respuesta(array $r, bool $ve_montos): array
{
    $out = (!$r['cerrada'] && $r['requiere_aprobacion'])
        ? ['success' => true, 'cerrada' => false, 'requiere_aprobacion' => true, 'motivo' => (string) ($r['motivo'] ?? 'diferencia')]
        : ['success' => true, 'cerrada' => true, 'corte_id' => $r['corte_id'], 'deposito' => $r['deposito']];
    if ($ve_montos) {
        $out['esperado'] = $r['esperado'];
        $out['diferencia'] = $r['diferencia'];
    }
    return $out;
}

// $motivo sale de corte_motivo_aprobacion().
function corte_aprobacion_respuesta(bool $ve_montos, float $esperado, float $diferencia, string $motivo): array
{
    return ($ve_montos ? ['esperado' => $esperado, 'diferencia' => $diferencia] : []) + [
        'success' => true, 'cerrada' => false, 'requiere_aprobacion' => true,
        'motivo' => $motivo,
    ];
}

// Resumen del corte global cerrado. $m: ventas, efectivo, egresos, esperado, real, diferencia.
function corte_resumen_respuesta(bool $ve_montos, array $m): array
{
    return $ve_montos
        ? [
            'ventas' => $m['ventas'], 'efectivo' => $m['efectivo'], 'egresos' => $m['egresos'],
            'esperado' => $m['esperado'], 'real' => $m['real'], 'diferencia' => $m['diferencia'],
        ]
        : ['real' => $m['real']];
}

// Cajas (C1, C2...) que tienen cortes guardados: las propias y las que llegan de
// otras cajas o sucursales conectadas. Alimenta el filtro del historial.
function corte_cajas_con_cortes(PDO $conn): array
{
    try {
        $st = $conn->query("SELECT DISTINCT caja_id FROM cortes_caja WHERE estado = 'cerrado' AND caja_id IS NOT NULL AND caja_id <> '' ORDER BY caja_id");
        return array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN));
    } catch (Throwable $e) {
        error_log('corte_cajas_con_cortes: no se pudieron leer las cajas del historial: ' . $e->getMessage());
        return [];
    }
}

// Piezas que conto la cajera en un corte ya cerrado: en sesiones viven en
// caja_sesiones.conteo_detalle; en el corte clasico, en la bitacora (corte.conteo).
// null si no se guardaron o no se pudieron leer.
function corte_conteo_guardado(PDO $conn, array $corte): ?array
{
    try {
        if (!empty($corte['sesion_id'])) {
            $st = $conn->prepare('SELECT conteo_detalle FROM caja_sesiones WHERE id = ?');
            $st->execute([(int) $corte['sesion_id']]);
            $conteo = json_decode((string) $st->fetchColumn(), true);
        } else {
            $st = $conn->prepare("SELECT payload FROM audit_log WHERE accion = 'corte.conteo' AND entidad_tipo = 'cortes_caja' AND entidad_id = ? ORDER BY id DESC LIMIT 1");
            $st->execute([(int) ($corte['id'] ?? 0)]);
            $conteo = (json_decode((string) $st->fetchColumn(), true) ?: [])['detalle'] ?? null;
        }
    } catch (Throwable $e) {
        error_log('corte_conteo_guardado: no se pudo leer el conteo del corte ' . (int) ($corte['id'] ?? 0) . ': ' . $e->getMessage());
        return null;
    }
    return is_array($conteo) && $conteo !== [] ? $conteo : null;
}

// Piezas por denominacion que capturo la cajera, solo denominaciones validas y
// cantidades enteras positivas. Devuelve null si no hay nada que guardar.
function corte_conteo_limpio($detalle): ?array
{
    if (!is_array($detalle)) {
        return null;
    }
    $validas = ['1000', '500', '200', '100', '50', '20', '10', '5', '2', '1', '0.5'];
    $out = [];
    foreach ($detalle as $denom => $piezas) {
        $clave = (string) (float) $denom;
        $n = filter_var($piezas, FILTER_VALIDATE_INT);
        if (in_array($clave, $validas, true) && $n !== false && $n > 0 && $n <= 100000) {
            $out[$clave] = $n;
        }
    }
    return $out === [] ? null : $out;
}

function caja_modo_sesiones(PDO $conn): bool
{
    return _caja_config($conn)['activa'];
}

/**
 * Shared-register mode: one open session per physical register, stamped by
 * anyone with cashbox.session. Implies caja_modo_sesiones(). Absent column or
 * flag = 0 means today's per-user sessions.
 */
function caja_modo_compartido(PDO $conn): bool
{
    return _caja_config($conn)['compartida'];
}

function caja_tolerancia(PDO $conn): float
{
    return _caja_config($conn)['tolerancia'];
}

// La regla de tolerancia, una sola vez: la usan corte_requiere_aprobacion() y el
// motivo de una aprobacion. Pura, para poder usarla despues del commit con la
// tolerancia leida antes.
function corte_fuera_de_tolerancia(float $diferencia, float $tolerancia): bool
{
    return abs($diferencia) > $tolerancia + 0.005;
}

function caja_id_actual(): ?string
{
    try {
        $id = pos_caja_id();
        return $id === '' ? null : $id;
    } catch (Throwable $e) {
        error_log('caja_id_actual: pos_caja_id() failed; the shared-register lookup will only see rows without caja_id: ' . $e->getMessage());
        return null;
    }
}

function caja_sesion_columnas(): string
{
    return 'id, usuario_id, estado, fondo_declarado, fondo_esperado, sesion_anterior_id,
            apertura_fecha, cierre_fecha, conteo_final, conteo_detalle, esperado_final,
            diferencia, monto_dejado, monto_deposito, aprobado_por, observaciones';
}

function caja_pendientes_count(PDO $conn): int
{
    require_once __DIR__ . '/corte_calc.php';
    return (int) corte_pendientes_desglose($conn)['total'];
}

function caja_activar_sesiones_si_seguro(PDO $conn): array
{
    if (caja_modo_sesiones($conn)) {
        return ['activado' => true, 'ya_estaba' => true];
    }
    if (caja_pendientes_count($conn) > 0) {
        return ['activado' => false, 'ya_estaba' => false];
    }
    $conn->prepare("UPDATE configuracion SET caja_sesiones_activa = 1 WHERE id = 1")->execute();
    caja_reset_cache();
    return ['activado' => true, 'ya_estaba' => false];
}

function nx_corte_post_cierre(PDO $conn, bool $en_multicaja, float $monto_inicial, ?float $apertura_esperada, int $corte_id): bool
{
    $activadas = false;
    try {
        if ($en_multicaja) {
            $act = caja_activar_sesiones_si_seguro($conn);
            if (!empty($act['activado']) && empty($act['ya_estaba'])) {
                $activadas = true;
                audit_log('caja.config', 'configuracion', 1, ['activa' => 1, 'motivo' => 'auto_post_corte_multicaja']);
            }
        }
        if ($apertura_esperada !== null && abs($monto_inicial - $apertura_esperada) > 0.009) {
            audit_log('corte.apertura_divergente', 'cortes_caja', $corte_id, [
                'monto_inicial_declarado' => $monto_inicial,
                'apertura_esperada'       => $apertura_esperada,
                'delta'                   => round($monto_inicial - $apertura_esperada, 2),
            ]);
        }
    } catch (Throwable $e) {
        error_log('post-commit corte.cerrado (corte_id=' . $corte_id . '): ' . $e->getMessage());
    }
    return $activadas;
}

/**
 * Per-user primitive. Nothing outside this file calls it: readers and
 * stampers go through caja_sesion_vigente(), which is what makes the shared
 * mode a single decision instead of one per call site
 * (tests/corte/caja_sesion_abierta_solo_interna_test.php).
 */
function caja_sesion_abierta(PDO $conn, int $usuario_id): ?array
{
    $stmt = $conn->prepare("SELECT " . caja_sesion_columnas() . " FROM caja_sesiones WHERE usuario_id = ? AND estado = 'abierta' ORDER BY id DESC LIMIT 1");
    $stmt->execute([$usuario_id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

/**
 * Shared-mode primitive: the open session of one physical register. A NULL
 * caja_id (row older than the column) belongs to the register that reads it.
 */
function caja_sesion_abierta_de_caja(PDO $conn, ?string $caja_id): ?array
{
    $stmt = $conn->prepare(
        "SELECT " . caja_sesion_columnas() . ", caja_id FROM caja_sesiones
         WHERE estado = 'abierta' AND (caja_id = ? OR caja_id IS NULL)
         ORDER BY id DESC LIMIT 1"
    );
    $stmt->execute([(string) $caja_id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

/**
 * The one resolver: which session does this user operate on.
 *   per-user mode -> their own open session
 *   shared mode   -> the open session of this register, whoever opened it
 */
function caja_sesion_vigente(PDO $conn, int $usuario_id): ?array
{
    if (caja_modo_compartido($conn)) {
        return caja_sesion_abierta_de_caja($conn, caja_id_actual());
    }
    return caja_sesion_abierta($conn, $usuario_id);
}

function caja_sesion_con_cajero(PDO $conn, ?array $sesion): ?array
{
    if ($sesion === null) {
        return null;
    }
    $st = $conn->prepare("SELECT nombre FROM usuarios WHERE id = ?");
    $st->execute([(int) ($sesion['usuario_id'] ?? 0)]);
    $nombre = $st->fetchColumn();
    $sesion['cajero'] = is_string($nombre) ? $nombre : '';
    return $sesion;
}

function caja_sesiones_abiertas(PDO $conn): array
{
    $stmt = $conn->query(
        "SELECT s.*, u.nombre AS cajero
         FROM caja_sesiones s JOIN usuarios u ON s.usuario_id = u.id
         WHERE s.estado = 'abierta' ORDER BY s.apertura_fecha ASC"
    );
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function caja_sesiones_abiertas_de_otros(PDO $conn, int $usuario_id): array
{
    if (caja_modo_compartido($conn)) {
        return [];
    }
    $stmt = $conn->prepare(
        "SELECT s.id, s.usuario_id, s.fondo_declarado, s.apertura_fecha, u.nombre AS cajero
         FROM caja_sesiones s JOIN usuarios u ON s.usuario_id = u.id
         WHERE s.estado = 'abierta' AND s.usuario_id <> ?
         ORDER BY s.apertura_fecha ASC, s.id ASC"
    );
    $stmt->execute([$usuario_id]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * La frase del aviso se arma aqui, una sola vez, para los tres modales de
 * apertura (escritorio, corte y movil): dos viajan en el paquete de la app y uno en el
 * actualizador, y una copia por modal es la receta para que diverjan.
 */
function caja_aviso_apertura_concurrente(array $otras): ?string
{
    if ($otras === []) {
        return null;
    }
    $partes = [];
    foreach ($otras as $s) {
        $fecha = (string) ($s['apertura_fecha'] ?? '');
        $hora  = function_exists('fecha_local') ? fecha_local($fecha, 'H:i') : substr($fecha, 11, 5);
        $partes[] = sprintf('%s (desde las %s, fondo de $%s)',
            (string) ($s['cajero'] ?? 'otro usuario'), $hora, number_format((float) ($s['fondo_declarado'] ?? 0), 2));
    }
    $quien = count($partes) === 1
        ? $partes[0] . ' ya tiene una caja abierta.'
        : implode(' y ', $partes) . ' ya tienen una caja abierta.';
    return $quien . ' Si abres otra sesión sobre el mismo cajón, lo que cobres o pagues desde tu usuario irá a tu corte, no al suyo.';
}

function caja_fondo_sugerido(PDO $conn): array
{
    try {
        $rowCfg = $conn->query("SELECT caja_monto_inicio FROM configuracion WHERE id = 1")->fetch(PDO::FETCH_ASSOC);
        if ($rowCfg && $rowCfg['caja_monto_inicio'] !== null) {
            return ['sesion_anterior_id' => null, 'fondo' => (float) $rowCfg['caja_monto_inicio']];
        }
    } catch (Exception $e) {
        error_log('caja_fondo_sugerido: no se pudo leer el fondo fijo de configuracion; el sugerido cae al nivel siguiente: ' . $e->getMessage());
    }

    $stmt = $conn->query(
        "SELECT s.id, s.monto_dejado
         FROM caja_sesiones s
         WHERE s.estado = 'cerrada' AND s.monto_dejado IS NOT NULL
           AND NOT EXISTS (SELECT 1 FROM caja_sesiones h WHERE h.sesion_anterior_id = s.id)
         ORDER BY s.cierre_fecha DESC, s.id DESC LIMIT 1"
    );
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row) {
        return ['sesion_anterior_id' => (int) $row['id'], 'fondo' => (float) $row['monto_dejado']];
    }

    try {
        $stmtC = $conn->query(
            "SELECT monto_dejado FROM cortes_caja
             WHERE estado = 'cerrado' AND monto_dejado IS NOT NULL
             ORDER BY fecha_corte DESC, id DESC LIMIT 1"
        );
        $rowC = $stmtC->fetch(PDO::FETCH_ASSOC);
        if ($rowC) {
            return ['sesion_anterior_id' => null, 'fondo' => (float) $rowC['monto_dejado']];
        }
    } catch (Exception $e) {
        error_log('caja_fondo_sugerido: no se pudo leer el ultimo corte con monto dejado; se devuelve fondo sin referente: ' . $e->getMessage());
    }

    return ['sesion_anterior_id' => null, 'fondo' => null];
}

function caja_abrir_sesion(PDO $conn, int $usuario_id, float $fondo): array
{
    if ($fondo < 0 || !is_finite($fondo)) {
        throw new RuntimeException('CAJA_FONDO_INVALIDO');
    }
    if (caja_modo_compartido($conn)) {
        if (caja_sesion_abierta_de_caja($conn, caja_id_actual()) !== null) {
            throw new RuntimeException('CAJA_YA_ABIERTA');
        }
    } elseif (caja_sesion_abierta($conn, $usuario_id) !== null) {
        throw new RuntimeException('CAJA_YA_ABIERTA');
    }
    $sug = caja_fondo_sugerido($conn);
    $stmt = $conn->prepare(
        "INSERT INTO caja_sesiones (usuario_id, estado, fondo_declarado, fondo_esperado, sesion_anterior_id, apertura_fecha, caja_id, compartida)
         VALUES (?, 'abierta', ?, ?, ?, NOW(), ?, ?)"
    );
    // compartida fija el modo de ESTA sesion: quien conto su corte depende de el
    // (nx_corte_cajero_sql) y la configuracion puede cambiar despues.
    $stmt->execute([$usuario_id, round($fondo, 2), $sug['fondo'], $sug['sesion_anterior_id'], caja_id_actual(), caja_modo_compartido($conn) ? 1 : 0]);
    $id = (int) $conn->lastInsertId();
    $stmtSel = $conn->prepare("SELECT " . caja_sesion_columnas() . ", caja_id FROM caja_sesiones WHERE id = ?");
    $stmtSel->execute([$id]);
    $sesion = $stmtSel->fetch(PDO::FETCH_ASSOC);
    $discrepancia = ($sug['fondo'] !== null) ? round($fondo - $sug['fondo'], 2) : null;
    return ['sesion' => $sesion, 'fondo_esperado' => $sug['fondo'], 'discrepancia' => $discrepancia];
}

function caja_sesion_id_para(PDO $conn, int $usuario_id): ?int
{
    if (!caja_modo_sesiones($conn)) {
        return null;
    }
    $sesion = caja_sesion_vigente($conn, $usuario_id);
    if ($sesion === null) {
        throw new RuntimeException('CAJA_SIN_SESION');
    }
    return (int) $sesion['id'];
}

/**
 * Sesion a la que se estampa el efectivo que SALE por una venta ya cobrada
 * (reembolso de devolucion, diferencia a favor de un cambio).
 *
 * El dinero pertenece al cajon que lo entrego, y ese cajon es el de la sesion
 * que cobro la venta mientras siga abierta en esta misma caja. Quien autoriza
 * el reembolso —tipicamente un admin con su propia sesion abierta sobre el
 * mismo cajon— no es quien lo entrega. Si esa sesion ya cerro, o la venta se
 * cobro en otra caja, el efectivo sale de la sesion de quien reembolsa, con el
 * mismo fail-closed de siempre (CAJA_SIN_SESION si no tiene una abierta).
 */
function caja_sesion_id_para_reembolso(PDO $conn, int $usuario_id, array $venta): ?int
{
    if (!caja_modo_sesiones($conn)) {
        return null;
    }
    $sesion_venta = (int) ($venta['sesion_id'] ?? 0);
    if ($sesion_venta > 0 && caja_venta_es_de_esta_caja($venta)) {
        $st = $conn->prepare("SELECT id FROM caja_sesiones WHERE id = ? AND estado = 'abierta'");
        $st->execute([$sesion_venta]);
        if ($st->fetchColumn() !== false) {
            return $sesion_venta;
        }
    }
    return caja_sesion_id_para($conn, $usuario_id);
}

function caja_venta_es_de_esta_caja(array $venta): bool
{
    $caja_venta = trim((string) ($venta['caja_id'] ?? ''));
    if ($caja_venta === '') {
        return true;
    }
    $caja_actual = function_exists('pos_caja_id_seguro') ? pos_caja_id_seguro() : null;
    return $caja_actual === null || $caja_actual === $caja_venta;
}

function caja_corte_de_sesion(PDO $conn, int $sesion_id, int $usuario_id): int
{
    require_once __DIR__ . '/corte_calc.php';
    $caja_id = pos_caja_id_seguro();
    $abierto = corte_abierto_buscar($conn, $caja_id);

    $corte_id = ($abierto !== null && corte_dinero_ajeno_al_turno($conn, $abierto, $sesion_id))
        ? corte_abrir($conn, $caja_id, $usuario_id)
        : corte_abierto_id($conn, $caja_id, $usuario_id);

    $conn->prepare("UPDATE cortes_caja SET sesion_id = ? WHERE id = ?")->execute([$sesion_id, $corte_id]);
    return $corte_id;
}

function caja_cerrar_sesion(PDO $conn, array $opts): array
{
    $sesion_id   = (int) ($opts['sesion_id'] ?? 0);
    $cerrado_por = (int) ($opts['cerrado_por'] ?? 0);
    $conteo      = (float) ($opts['conteo_total'] ?? -1);
    $detalle     = $opts['conteo_detalle'] ?? null;
    $dejado      = (float) ($opts['monto_dejado'] ?? 0);
    $obs         = trim((string) ($opts['observaciones'] ?? ''));
    $aprobado    = isset($opts['aprobado_por']) && $opts['aprobado_por'] !== null ? (int) $opts['aprobado_por'] : null;
    // Corte a ciegas con un intento previo fuera de tolerancia: exige aprobador aunque cuadre.
    $forzar      = !empty($opts['forzar_aprobacion']);

    if (!is_finite($conteo) || $conteo < 0) {
        throw new RuntimeException('CAJA_CONTEO_INVALIDO');
    }
    if (!is_finite($dejado) || $dejado < 0 || $dejado > $conteo + 0.005) {
        throw new RuntimeException('CAJA_DEJADO_INVALIDO');
    }

    $ownTx = !$conn->inTransaction();
    if ($ownTx) {
        $conn->beginTransaction();
    }
    try {
        $forUpdate = ($conn->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') ? '' : ' FOR UPDATE';
        $stmt = $conn->prepare("SELECT " . caja_sesion_columnas() . " FROM caja_sesiones WHERE id = ?" . $forUpdate);
        $stmt->execute([$sesion_id]);
        $sesion = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$sesion || $sesion['estado'] !== 'abierta') {
            throw new RuntimeException('CAJA_SESION_NO_ABIERTA');
        }
        $fondo = (float) $sesion['fondo_declarado'];

        $fecha_corte = $conn->query("SELECT NOW()")->fetchColumn();
        require_once __DIR__ . '/sync/identidad.php';
        require_once __DIR__ . '/corte_calc.php';
        $corte_id = caja_corte_de_sesion($conn, $sesion_id, $cerrado_por);

        $sinRendir = corte_frontera_sin_rendir();
        $conn->prepare("UPDATE ventas SET corte_id = ? WHERE sesion_id = ? AND {$sinRendir} AND estado IN ('completada', 'cancelada')")->execute([$corte_id, $sesion_id]);
        $conn->prepare("UPDATE egresos_caja SET corte_id = ? WHERE sesion_id = ? AND {$sinRendir} AND estado = 'activo' AND afecta_caja = 1")->execute([$corte_id, $sesion_id]);
        $conn->prepare("UPDATE abonos_credito SET corte_id = ? WHERE sesion_id = ? AND {$sinRendir}")->execute([$corte_id, $sesion_id]);
        $conn->prepare("UPDATE abonos_apartado SET corte_id = ? WHERE sesion_id = ? AND {$sinRendir}")->execute([$corte_id, $sesion_id]);

        $tot = corte_totales_de_corte($conn, $corte_id);
        $stmtV = $conn->prepare(
            "SELECT COALESCE(SUM(CASE WHEN estado = 'completada' THEN total ELSE 0 END), 0) AS total_ventas
             FROM ventas WHERE corte_id = ?"
        );
        $stmtV->execute([$corte_id]);
        $vg = $stmtV->fetch(PDO::FETCH_ASSOC) ?: [];
        $canc = corte_cancelaciones_de_corte($conn, (int) $corte_id);

        $efectivo_cancelado = corte_efectivo_cancelado_de_corte($conn, (int) $corte_id);

        $abonos  = getAbonosBreakdown($conn, '', null, $corte_id);
        $egresos = getEgresosBreakdown($conn, null, null, $corte_id, null, true);

        $monto_efectivo = $tot['efectivo'] + (float) $abonos['efectivo'] + $efectivo_cancelado;
        $monto_egresos  = (float) ($egresos['efectivo'] ?? 0);
        $esperado   = round($fondo + $monto_efectivo - $monto_egresos, 2);
        $diferencia = round($conteo - $esperado, 2);
        $deposito   = round($conteo - $dejado, 2);

        // Aprobacion a distancia: se gasta aqui, con el esperado recien calculado. Si el
        // cajon cambio desde que se pidio, la huella no casa y el rollback la deja viva.
        if ($aprobado === null && !empty($opts['solicitud_id'])) {
            $aprobado = nx_autorizacion_consumir($conn, (int) $opts['solicitud_id'], 'cierre_caja',
                nx_aut_params_cierre('caja_sesiones', $sesion_id, $conteo, $esperado), $cerrado_por, 'caja_sesiones', (int) $sesion_id);
        }

        if (corte_requiere_aprobacion($conn, $diferencia, $aprobado) || ($forzar && $aprobado === null)) {
            if ($ownTx) {
                $conn->rollBack();
            }
            return [
                'cerrada' => false, 'requiere_aprobacion' => true,
                'esperado' => $esperado, 'diferencia' => $diferencia,
                'corte_id' => null, 'deposito' => null,
                'aprobado_por' => $aprobado,
            ];
        }

        // Cierra sin aprobador (dentro de tolerancia): si la firma se pidio, quien cierra
        // queda como aprobador. Va despues de la decision, nunca antes: no salta la tolerancia.
        if ($aprobado === null && !empty($opts['firma_si_cierra'])) {
            $aprobado = (int) $opts['firma_si_cierra'];
        }

        // Mismo congelado que el corte global: cuantos bauches y vales tenia el sistema
        // al cerrar, junto con lo que sumo la cajera en los pasos de "Cerrar mi caja"
        // ($opts['comprobantes']; null si no los conto). Va aqui, en la transaccion del
        // cierre, y no despues del commit: una segunda fila sin la cifra del sistema
        // seria la ultima que lee la hoja, y diria "No registrado al cerrar".
        corte_comprobantes_congelar($conn, (int) $corte_id, corte_comprobantes_limpio($opts['comprobantes'] ?? null));

        corte_cerrar($conn, $corte_id, $fecha_corte, $cerrado_por, [
            'monto_ventas'         => (float) ($vg['total_ventas'] ?? 0),
            'monto_efectivo'       => $monto_efectivo,
            'monto_tarjeta'        => $tot['tarjeta'] + (float) $abonos['tarjeta'],
            'monto_transferencia'  => $tot['transferencia'] + (float) $abonos['transferencia'],
            'monto_credito'        => $tot['credito'],
            'monto_puntos'         => $tot['puntos'],
            'monto_vale'           => $tot['vale'],
            'monto_egresos'        => $monto_egresos,
            'monto_inicial'        => $fondo,
            'monto_final_esperado' => $esperado,
            'monto_final_real'     => round($conteo, 2),
            'diferencia'           => $diferencia,
            'monto_dejado'         => round($dejado, 2),
            'monto_deposito'       => $deposito,
            'observaciones'        => $obs,
            'total_cancelaciones'  => $canc['conteo'],
            'monto_cancelado'      => $canc['monto'],
        ]);

        $ventasUids = $conn->prepare("SELECT uid FROM ventas WHERE corte_id = ? AND uid IS NOT NULL");
        $ventasUids->execute([$corte_id]);
        $ventasUids = $ventasUids->fetchAll(PDO::FETCH_COLUMN);
        $egresosUids = $conn->prepare("SELECT uid FROM egresos_caja WHERE corte_id = ? AND uid IS NOT NULL");
        $egresosUids->execute([$corte_id]);
        $egresosUids = $egresosUids->fetchAll(PDO::FETCH_COLUMN);

        require_once __DIR__ . '/sync/emision.php';
        nx_sync_emitir_corte($conn, $corte_id, [
            'caja_id'              => pos_caja_id(),
            'usuario_id'           => $cerrado_por,
            'fecha_corte'          => $fecha_corte,
            'monto_inicial'        => $fondo,
            'monto_final_real'     => round($conteo, 2),
            'observaciones'        => $obs,
            'monto_ventas'         => (float) ($vg['total_ventas'] ?? 0),
            'monto_efectivo'       => $monto_efectivo,
            'monto_tarjeta'        => $tot['tarjeta'] + (float) $abonos['tarjeta'],
            'monto_transferencia'  => $tot['transferencia'] + (float) $abonos['transferencia'],
            'monto_credito'        => $tot['credito'],
            'monto_puntos'         => $tot['puntos'],
            'monto_vale'           => $tot['vale'],
            'monto_egresos'        => $monto_egresos,
            'monto_final_esperado' => $esperado,
            'diferencia'           => $diferencia,
            'total_cancelaciones'  => $canc['conteo'],
            'monto_cancelado'      => $canc['monto'],
            'ventas_uids'          => $ventasUids,
            'egresos_uids'         => $egresosUids,
        ]);

        $conn->prepare(
            "UPDATE caja_sesiones SET
                estado = 'cerrada', cierre_fecha = ?, conteo_final = ?, conteo_detalle = ?,
                esperado_final = ?, diferencia = ?, monto_dejado = ?, monto_deposito = ?,
                aprobado_por = ?, observaciones = ?
             WHERE id = ?"
        )->execute([
            $fecha_corte, round($conteo, 2),
            $detalle !== null ? json_encode($detalle) : null,
            $esperado, $diferencia, round($dejado, 2), $deposito,
            $aprobado, $obs !== '' ? $obs : null, $sesion_id,
        ]);

        if ($ownTx) {
            $conn->commit();
        }
        return [
            'cerrada' => true, 'requiere_aprobacion' => false,
            'esperado' => $esperado, 'diferencia' => $diferencia,
            'corte_id' => $corte_id, 'deposito' => $deposito,
            'aprobado_por' => $aprobado,
        ];
    } catch (Throwable $e) {
        if ($ownTx && $conn->inTransaction()) {
            $conn->rollBack();
        }
        throw $e;
    }
}

/**
 * Operator-facing copy for the session card and the open/close buttons. It
 * lives here, once, because three surfaces paint it: pages/corte.php and
 * pages/mobile_pos.php and js/pos-caja.js (shipped separately). The JS
 * receives it in ajax_caja_estado.php; an old JS simply keeps its own strings.
 */
function caja_textos_sesion(bool $compartida): array
{
    if ($compartida) {
        return [
            'titulo_tarjeta' => 'Caja de este equipo',
            'sin_sesion'     => 'Nadie ha abierto la caja de este equipo.',
            'btn_abrir'      => 'Abrir la caja',
            'btn_cerrar'     => 'Cerrar la caja',
            'titulo_abrir'   => 'Abrir la caja',
        ];
    }
    return [
        'titulo_tarjeta' => 'Mi caja',
        'sin_sesion'     => 'No tienes una caja abierta.',
        'btn_abrir'      => 'Abrir mi caja',
        'btn_cerrar'     => 'Cerrar mi caja',
        'titulo_abrir'   => 'Abrir mi caja',
    ];
}

function _caja_hora_de(array $sesion): string
{
    $fecha = (string) ($sesion['apertura_fecha'] ?? '');
    return function_exists('fecha_local') ? fecha_local($fecha, 'H:i') : substr($fecha, 11, 5);
}

function caja_frase_abierta(bool $compartida, array $sesion): string
{
    $hora = _caja_hora_de($sesion);
    if ($compartida) {
        return sprintf('Abierta por %s desde las %s', (string) ($sesion['cajero'] ?? 'otro usuario'), $hora);
    }
    return 'Abierta desde las ' . $hora;
}

function caja_mensaje_ya_abierta(?array $sesion): string
{
    if ($sesion === null) {
        return 'La caja ya está abierta. Sigue trabajando en esa sesión.';
    }
    return sprintf('La caja ya está abierta (%s, desde las %s). Sigue trabajando en esa sesión.',
        (string) ($sesion['cajero'] ?? 'otro usuario'), _caja_hora_de($sesion));
}

/**
 * Switching the register split (per-user <-> shared) requires zero open
 * sessions, in both directions: a session cannot change meaning mid-life.
 * Same pattern as turning the sessions mode off.
 */
function caja_cambio_reparto_bloqueado(PDO $conn, bool $compartida_nueva): bool
{
    if (!caja_modo_sesiones($conn)) {
        return false;
    }
    if (caja_modo_compartido($conn) === $compartida_nueva) {
        return false;
    }
    return count(caja_sesiones_abiertas($conn)) > 0;
}

// Lo que liga una aprobacion de cierre: el periodo, lo contado y lo esperado. El cierre
// la consume con el esperado que calcula en ese momento, asi que una venta o un gasto
// en ese cajon mientras se esperaba deja la aprobacion sin efecto.
function nx_aut_params_cierre(string $entidad_tipo, int $entidad_id, float $contado, float $esperado): array
{
    return ['contado' => nx_aut_dinero($contado), 'entidad_id' => $entidad_id,
            'entidad_tipo' => $entidad_tipo, 'esperado' => nx_aut_dinero($esperado)];
}

// Builder de la bandeja para un cierre (lo llama ajax_autorizacion.php por nombre). Los
// montos salen del ultimo intento del propio cajero en audit_log, nunca del cliente; y
// el cajero solo recibe el id de la solicitud: el resumen con esperado y diferencia lo
// ve la bandeja, el corte sigue a ciegas. Para el corte global se BUSCA el corte abierto
// (corte_abierto_id() abriria uno); para el cierre de la propia caja la pantalla manda
// sesion_id = null y la sesion se resuelve como en ajax_caja_cerrar.php.
function nx_aut_solicitud_cierre(PDO $conn, string $tipo, array $entrada, int $uid): array
{
    $entidad_tipo = (string) ($entrada['entidad_tipo'] ?? '');
    $accion = NX_CORTE_INTENTO_ACCIONES[$entidad_tipo] ?? null;
    if ($accion === null) {
        throw new NxUserArgumentError('Cierre no válido.');
    }
    if ($entidad_tipo === 'cortes_caja') {
        $entidad_id = corte_abierto_buscar($conn, pos_caja_id());
    } else {
        $entidad_id = isset($entrada['entidad_id']) && is_numeric($entrada['entidad_id']) ? (int) $entrada['entidad_id'] : 0;
        if ($entidad_id <= 0) {
            $propia = caja_sesion_vigente($conn, $uid);
            $entidad_id = $propia ? (int) $propia['id'] : null;
        }
    }
    $intento = null;
    if ($entidad_id) {
        $st = $conn->prepare("SELECT payload FROM audit_log WHERE accion = ? AND entidad_tipo = ? AND entidad_id = ? AND usuario_id = ?
                              ORDER BY id DESC LIMIT 1");
        $st->execute([$accion, $entidad_tipo, (int) $entidad_id, $uid]);
        $intento = json_decode((string) $st->fetchColumn(), true);
    }
    if (!is_array($intento) || !isset($intento['conteo'], $intento['esperado'])
        || !is_numeric($intento['conteo']) || !is_numeric($intento['esperado'])) {
        throw new NxUserError('Primero intenta cerrar la caja; la solicitud usa ese conteo.');
    }
    $entidad_id = (int) $entidad_id;
    $contado  = round((float) $intento['conteo'], 2);
    $esperado = round((float) $intento['esperado'], 2);
    $quien = $entidad_tipo === 'cortes_caja' ? 'Corte de la caja ' . pos_caja_id() : 'Cierre de la sesión #' . $entidad_id;
    return ['entidad_tipo' => $entidad_tipo, 'entidad_id' => $entidad_id,
            'parametros' => nx_aut_params_cierre($entidad_tipo, $entidad_id, $contado, $esperado),
            'resumen' => $quien . ': contado ' . nx_aut_monto_texto($contado) . ', esperado ' . nx_aut_monto_texto($esperado)
                . ', diferencia ' . nx_aut_monto_texto($contado - $esperado)];
}
