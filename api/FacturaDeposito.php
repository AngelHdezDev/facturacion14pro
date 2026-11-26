<?php

declare(strict_types=1);

final class FacturaDeposito
{
    /** @return array{id:int,monto:float,moneda:string}|null */
    public static function buscar(PDO $conexion, int $pagoId, int $empresa, ?int $facturaId = null): ?array
    {
        if ($pagoId <= 0) return null;

        $condicion = $facturaId === null ? '' : ' AND p.id_factura = :factura';
        $consulta = $conexion->prepare(
            "SELECT p.id, p.monto, b.moneda
             FROM pagos p
             LEFT JOIN captura c ON c.id = p.id_captura
             LEFT JOIN bancos b ON b.id = CAST(c.nombre_corto AS UNSIGNED) AND b.razon = :empresa
             WHERE p.id = :pago{$condicion}"
        );
        $parametros = ['pago' => $pagoId, 'empresa' => $empresa];
        if ($facturaId !== null) $parametros['factura'] = $facturaId;
        $consulta->execute($parametros);
        $pago = $consulta->fetch(PDO::FETCH_ASSOC);
        if (!$pago) return null;

        $monedaBanco = mb_strtoupper(trim((string) $pago['moneda']), 'UTF-8');
        $moneda = in_array($monedaBanco, ['USD', 'DOLARES', 'DÓLARES'], true) ? 'USD' : 'MXN';
        return ['id' => (int) $pago['id'], 'monto' => (float) $pago['monto'], 'moneda' => $moneda];
    }

    public static function error(array $deposito, float $total, string $moneda): ?string
    {
        if ($deposito['moneda'] !== $moneda) {
            return 'La factura debe usar la moneda del depósito (' . $deposito['moneda'] . ').';
        }
        if (!is_finite($total) || $total <= 0 || !is_finite($deposito['monto']) || $deposito['monto'] <= 0) {
            return 'El total de la factura y el depósito deben ser mayores a cero.';
        }
        $diferencia = (int) round($deposito['monto'] * 100) - (int) round($total * 100);
        if ($diferencia === 0) return null;
        $importe = '$' . number_format(abs($diferencia) / 100, 2) . ' ' . $moneda;
        return $diferencia > 0
            ? 'Faltan ' . $importe . ' en el total de la factura para igualar el depósito.'
            : 'El total de la factura excede el depósito por ' . $importe . '.';
    }
}
