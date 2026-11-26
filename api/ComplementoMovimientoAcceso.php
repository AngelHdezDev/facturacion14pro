<?php

declare(strict_types=1);

require_once __DIR__ . '/ComplementoMovimientoServicio.php';

final class ComplementoMovimientoAccesoException extends RuntimeException {}

final class ComplementoMovimientoAcceso
{
    /** @return array{id:int,nombre:string,cliente:int} */
    public static function emisor(PDO $conexion, int $pagoId, int $usuario): array
    {
        $consulta = $conexion->prepare(
            "SELECT e.id, e.razon, u.cliente
             FROM pagos p
             INNER JOIN usuarios u ON u.id = :usuario AND u.cliente = CAST(TRIM(p.nombre) AS UNSIGNED)
             LEFT JOIN captura ca ON ca.id = p.id_captura
             INNER JOIN empresas e ON e.id = COALESCE(ca.razon, CAST(p.empresa AS UNSIGNED))
             WHERE p.id = :pago AND TRIM(p.nombre) REGEXP '^[0-9]+$'
                AND u.cliente > 0 AND u.cliente <> 13"
        );
        $consulta->execute(['usuario' => $usuario, 'pago' => $pagoId]);
        $fila = $consulta->fetch(PDO::FETCH_ASSOC);
        if (!$fila) {
            throw new ComplementoMovimientoAccesoException('El movimiento no pertenece a una cartera habilitada para tu usuario.');
        }
        return ['id' => (int) $fila['id'], 'nombre' => (string) $fila['razon'], 'cliente' => (int) $fila['cliente']];
    }

    public static function empresaDocumento(PDO $conexion, int $complementoId, int $pagoId, int $usuario, int $empresaActiva): int
    {
        if ($pagoId === 0) return $empresaActiva;
        $emisor = self::emisor($conexion, $pagoId, $usuario);
        $consulta = $conexion->prepare(
            'SELECT p.id_factura_res
             FROM facturas_complementos fc INNER JOIN pagos p ON p.id = fc.id_pago
             WHERE fc.id = :id AND fc.id_pago = :pago AND fc.razon = :empresa AND fc.nombre = :cliente'
        );
        $consulta->execute(['id' => $complementoId, 'pago' => $pagoId, 'empresa' => $emisor['id'], 'cliente' => $emisor['cliente']]);
        $referencia = $consulta->fetchColumn();
        if ($complementoId <= 0 || ComplementoMovimientoServicio::referenciaPositiva($referencia) !== $complementoId) {
            throw new ComplementoMovimientoAccesoException('El complemento no corresponde a este movimiento y cartera.');
        }
        return $emisor['id'];
    }
}
