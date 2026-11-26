<?php

declare(strict_types=1);

final class ComplementoPendienteServicio
{
    public function __construct(private readonly PDO $conexion)
    {
    }

    public function eliminar(int $id, int $empresa, int $usuario): void
    {
        $nombreBloqueo = 'timbrar-complemento-' . $id;
        $bloqueo = $this->conexion->prepare('SELECT GET_LOCK(:nombre, 0)');
        $bloqueo->execute(['nombre' => $nombreBloqueo]);
        if ((int) $bloqueo->fetchColumn() !== 1) {
            throw new RuntimeException('Hay otra operación en proceso para este complemento.');
        }
        try {
            $this->conexion->beginTransaction();
            $consulta = $this->conexion->prepare(
                "SELECT fc.id_pago, fc.uuid, fc.status
                 FROM facturas_complementos fc
                 INNER JOIN usuarios u ON u.id = :usuario AND u.cliente = fc.nombre
                 WHERE fc.id = :id AND fc.razon = :empresa FOR UPDATE"
            );
            $consulta->execute(['usuario' => $usuario, 'id' => $id, 'empresa' => $empresa]);
            $complemento = $consulta->fetch(PDO::FETCH_ASSOC);
            if (!$complemento || $complemento['status'] !== 'Pendiente' || trim((string) $complemento['uuid']) !== '') {
                throw new RuntimeException('Solo puedes eliminar un complemento pendiente de tu cliente y empresa activa.');
            }
            if (is_file(dirname(__DIR__) . '/xml/firmados-comp/XML-factura-' . $id . '.xml')) {
                throw new RuntimeException('Hay una respuesta fiscal guardada para el complemento. Revisa el timbrado antes de continuar.');
            }

            $pagoId = (int) $complemento['id_pago'];
            if ($pagoId > 0) {
                $consulta = $this->conexion->prepare('SELECT id FROM pagos WHERE id = :id FOR UPDATE');
                $consulta->execute(['id' => $pagoId]);
                $consulta->fetchColumn();
            }
            $consulta = $this->conexion->prepare(
                'SELECT f.id, r.num_pago FROM facturas f INNER JOIN facturar_rel_complementos r ON r.id_factura = f.id
                 WHERE r.id_complemento = :id ORDER BY f.id FOR UPDATE'
            );
            $consulta->execute(['id' => $id]);
            $relaciones = $consulta->fetchAll(PDO::FETCH_ASSOC);
            $posteriores = $this->conexion->prepare(
                'SELECT id FROM facturar_rel_complementos WHERE id_factura = :factura
                   AND id_complemento <> :id AND num_pago >= :numero LIMIT 1 FOR UPDATE'
            );
            foreach ($relaciones as $relacion) {
                $posteriores->execute(['factura' => $relacion['id'], 'id' => $id, 'numero' => $relacion['num_pago']]);
                if ($posteriores->fetchColumn()) {
                    throw new RuntimeException('Existe otra parcialidad que depende de este complemento.');
                }
            }

            $this->conexion->prepare('DELETE FROM facturar_rel_complementos WHERE id_complemento = :id')->execute(['id' => $id]);
            $this->conexion->prepare('DELETE FROM complementos_folio WHERE id_factura = :id')->execute(['id' => $id]);
            $this->conexion->prepare('DELETE FROM facturas_complementos WHERE id = :id AND razon = :empresa')
                ->execute(['id' => $id, 'empresa' => $empresa]);
            if ($pagoId > 0) {
                $consulta = $this->conexion->prepare(
                    "SELECT id FROM facturas_complementos WHERE id_pago = :pago
                      AND razon = :empresa AND COALESCE(status, '') <> 'Cancelado' ORDER BY id DESC LIMIT 1"
                );
                $consulta->execute(['pago' => $pagoId, 'empresa' => $empresa]);
                $anterior = $consulta->fetchColumn();
                $this->conexion->prepare('UPDATE pagos SET id_factura_res = :anterior WHERE id = :pago AND TRIM(id_factura_res) = :actual')
                    ->execute(['anterior' => $anterior === false ? null : (string) $anterior, 'pago' => $pagoId, 'actual' => (string) $id]);
            }
            $this->conexion->commit();
        } catch (Throwable $error) {
            if ($this->conexion->inTransaction()) $this->conexion->rollBack();
            throw $error;
        } finally {
            $this->conexion->prepare('SELECT RELEASE_LOCK(:nombre)')->execute(['nombre' => $nombreBloqueo]);
        }
    }
}
