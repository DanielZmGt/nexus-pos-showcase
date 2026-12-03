<?php

require_once __DIR__ . '/PacInterface.php';
require_once __DIR__ . '/../http_client.php';

class FacturapiPac implements PacInterface
{
    private string $apiKey;
    private string $base;
    private int $timeout;

    public function __construct(string $apiKey, string $modo = 'sandbox', array $opts = [])
    {
        $this->apiKey  = $apiKey;
        $this->base    = rtrim($opts['base_url'] ?? 'https://www.facturapi.io/v2', '/');
        $this->timeout = (int) ($opts['timeout'] ?? 35);
    }

    // Lo decide la LLAVE, no configuracion.pac_modo: FacturAPI responde en el
    // espacio de la llave con que se le habla, y el modo es una etiqueta que el
    // operador puede dejar desalineada. Todo lo que no sea sk_live_ es pruebas.
    public function esProduccion(): bool
    {
        return strncmp($this->apiKey, 'sk_live_', 8) === 0;
    }

    // Huella de la llave, no la llave: FacturAPI no devuelve la organizacion en
    // la respuesta del timbrado y preguntarla costaria otra llamada. La llave
    // identifica la organizacion y el espacio (pruebas o real) con que se
    // habla; si el negocio rota la llave de la MISMA organizacion, la huella
    // cambia y un 404 sobre una fila timbrada con la anterior deja de
    // autorizar (falla hacia no actuar).
    public function cuenta(): ?string
    {
        if ($this->apiKey === '') {
            return null;
        }
        return 'facturapi:' . ($this->esProduccion() ? 'live' : 'test') . ':' . substr(hash('sha256', 'nexus-pac-cuenta|' . $this->apiKey), 0, 32);
    }

    private function authHeaders(): array
    {
        return ['Authorization: Basic ' . base64_encode($this->apiKey . ':')];
    }

    public function timbrar(array $cfdi): array
    {
        $r = http_post_json($this->base . '/invoices', $cfdi, $this->authHeaders(), $this->timeout);
        return $this->normalizarTimbre($r);
    }

    public function timbrar_pago(array $rep): array
    {
        if (($rep['type'] ?? '') !== 'P') {
            $rep['type'] = 'P';
        }
        unset($rep['meta']);
        $r = http_post_json($this->base . '/invoices', $rep, $this->authHeaders(), $this->timeout);
        return $this->normalizarTimbre($r);
    }

    public function timbrar_egreso(array $nota): array
    {
        $nota['type'] = 'E';
        unset($nota['meta']);
        $r = http_post_json($this->base . '/invoices', $nota, $this->authHeaders(), $this->timeout);
        return $this->normalizarTimbre($r);
    }

    public function cancelar(string $pacId, string $motivo, ?string $uuidSustituto = null): array
    {
        $url = $this->base . '/invoices/' . rawurlencode($pacId) . '?motive=' . rawurlencode($motivo);
        if ($uuidSustituto) {
            $url .= '&substitution=' . rawurlencode($uuidSustituto);
        }
        $r = http_delete_json($url, $this->authHeaders(), $this->timeout);
        return [
            'ok'     => $r['ok'],
            'estado' => $r['ok'] ? 'cancelado' : 'error',
            'error'  => $r['ok'] ? null : $this->mensajeError($r),
            'transporte' => $this->esTransporte($r),
            'raw'    => $r['json'] ?? $r['body'],
        ];
    }

    public function consultarEstatus(string $pacId): array
    {
        $r = http_get_json($this->base . '/invoices/' . rawurlencode($pacId), $this->authHeaders(), $this->timeout);
        $out = $this->normalizarTimbre($r);
        $out['no_existe'] = empty($r['ok']) && (int) ($r['status'] ?? 0) === 404;
        $out['cancelado'] = !empty($r['ok']) && is_array($r['json'] ?? null) && (($r['json']['status'] ?? '') === 'canceled');
        return $out;
    }

    public function validarCredenciales(): array
    {
        $r = http_get_json($this->base . '/invoices?limit=1', $this->authHeaders(), 20);
        return ['ok' => $r['ok'], 'error' => $r['ok'] ? null : $this->mensajeError($r), 'transporte' => $this->esTransporte($r)];
    }

    public function descargarXml(string $pacId): array
    {
        return $this->descargar($pacId, 'xml');
    }

    public function descargarPdf(string $pacId): array
    {
        return $this->descargar($pacId, 'pdf');
    }

    private function descargar(string $pacId, string $tipo): array
    {
        $r = http_get_raw($this->base . '/invoices/' . rawurlencode($pacId) . '/' . $tipo, $this->authHeaders(), $this->timeout);
        return [
            'ok'    => $r['ok'],
            'body'  => $r['body'],
            'error' => $r['ok'] ? null : ($r['error'] ?? ('HTTP ' . $r['status'])),
        ];
    }

    private function normalizarTimbre(array $r): array
    {
        $j = is_array($r['json'] ?? null) ? $r['json'] : [];
        return [
            'ok'     => $r['ok'],
            'pac_id' => $j['id'] ?? null,
            'uuid'   => $j['uuid'] ?? null,
            'serie'  => $j['series'] ?? null,
            'folio'  => isset($j['folio_number']) ? (string) $j['folio_number'] : null,
            'total'  => isset($j['total']) ? (float) $j['total'] : null,
            // La fecha del timbre fiscal (TimbreFiscalDigital/FechaTimbrado), tal como
            // FacturAPI la entrega en stamp.date, sin convertir: la lee
            // cfdi_timbrado_at_recuperado(). null si la respuesta no la trae.
            'fecha_sello' => self::fechaSello($j),
            'estado' => $r['ok'] ? 'timbrado' : 'error',
            'error'  => $r['ok'] ? null : $this->mensajeError($r),
            'transporte' => $this->esTransporte($r),
            'raw'    => $j ?: $r['body'],
        ];
    }

    private static function fechaSello(array $j): ?string
    {
        $f = is_array($j['stamp'] ?? null) ? ($j['stamp']['date'] ?? null) : null;
        return is_string($f) && trim($f) !== '' ? trim($f) : null;
    }

    // Sin respuesta HTTP (DNS, timeout, conexion rechazada: status 0) o con un
    // 5xx, el PAC no emitio veredicto: no es un rechazo del PAC ni del SAT.
    private function esTransporte(array $r): bool
    {
        if (!empty($r['ok'])) {
            return false;
        }
        $status = (int) ($r['status'] ?? 0);
        return $status === 0 || $status >= 500;
    }

    private function mensajeError(array $r): string
    {
        if (is_array($r['json'] ?? null) && isset($r['json']['message'])) {
            return (string) $r['json']['message'];
        }
        if (!empty($r['error'])) {
            return (string) $r['error'];
        }
        return 'Error PAC (HTTP ' . ($r['status'] ?? 0) . ')';
    }
}
