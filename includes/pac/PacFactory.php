<?php

require_once __DIR__ . '/PacInterface.php';
require_once __DIR__ . '/FacturapiPac.php';
require_once __DIR__ . '/../secret_box.php';

class PacFactory
{
    public static function fromConfig(PDO $conn): ?PacInterface
    {
        try {
            $stmt = $conn->query("SELECT pac_proveedor, pac_modo, pac_api_key FROM configuracion WHERE id = 1");
            $cfg  = $stmt ? $stmt->fetch(PDO::FETCH_ASSOC) : null;
        } catch (Throwable $e) {
            error_log('PacFactory::fromConfig no pudo leer la configuracion del PAC; se responde "PAC no configurado": ' . $e->getMessage());
            return null;
        }
        if (!$cfg || empty($cfg['pac_api_key'])) {
            return null;
        }
        $proveedor = strtolower((string) ($cfg['pac_proveedor'] ?? 'facturapi'));
        $modo      = (string) ($cfg['pac_modo'] ?? 'sandbox');
        $key       = secret_box_decrypt((string) $cfg['pac_api_key']);
        if ($key === '') {
            return null;
        }

        switch ($proveedor) {
            case '':
            case 'facturapi':
                return new FacturapiPac($key, $modo);
            default:
                return null;
        }
    }
}
