<?php

interface PacInterface
{
    public function timbrar(array $cfdi): array;

    public function timbrar_pago(array $rep): array;

    public function timbrar_egreso(array $nota): array;

    public function cancelar(string $pacId, string $motivo, ?string $uuidSustituto = null): array;

    public function consultarEstatus(string $pacId): array;

    public function validarCredenciales(): array;

    public function descargarXml(string $pacId): array;

    public function descargarPdf(string $pacId): array;

    // true solo si la cuenta que este PAC consulta es la de PRODUCCION. Las
    // llaves de pruebas y las reales ven espacios de comprobantes separados:
    // un "no existe" contestado con la de pruebas no dice nada de un sello real.
    public function esProduccion(): bool;

    // Identidad de la cuenta del PAC con que este adaptador timbra, estable
    // entre llamadas y sin red: se guarda en la fila al timbrar (pac_cuenta) y
    // un "no existe" solo se cree si lo contesta esa misma cuenta. Nunca la
    // credencial en claro. null si el adaptador no la puede decir.
    public function cuenta(): ?string;
}
