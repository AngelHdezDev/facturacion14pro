<?php

declare(strict_types=1);

require_once __DIR__ . '/api/Autenticacion.php';
require_once __DIR__ . '/api/ComplementoPagoConsulta.php';
require_once __DIR__ . '/api/RazonSocialVisible.php';

Autenticacion::exigirPagina();
$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT) ?: 0;
$factura = null;
$error = '';
try {
    $factura = (new ComplementoPagoConsulta(Conexion::obtener(), SesionEmpresa::empresaActual()))
        ->facturaConComplementos($id);
    if (!$factura) {
        http_response_code(404);
        $error = 'No se encontró una factura PPD timbrada en la empresa activa.';
    }
} catch (Throwable $excepcion) {
    error_log('Consulta de complementos por factura: ' . $excepcion->getMessage());
    http_response_code(500);
    $error = 'No fue posible consultar los complementos de la factura.';
}

$esc = static fn(mixed $valor): string => htmlspecialchars((string) $valor, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$dinero = static fn(mixed $valor): string => '$' . number_format((float) $valor, 2);
$pageTitle = 'Complementos asociados';
$pageEyebrow = 'Facturas / Complementos de pago';
$pageAction = '<a href="facturas.php" class="btn btn-soft-secondary">Volver a facturas</a>';
require __DIR__ . '/templates/page-start.php';
?>
<?php if (!$factura): ?>
    <div class="alert alert-warning"><?= $esc($error) ?></div>
<?php else: ?>
    <div class="card">
        <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
            <div>
                <h5>Factura <?= $esc(trim($factura['serie'] . '-' . $factura['folio'], '-')) ?></h5>
                <div><?= $esc(RazonSocialVisible::formatear((string) $factura['receptor'])) ?></div>
                <small class="font-monospace text-break"><?= $esc($factura['uuid']) ?></small>
            </div>
            <?php if ($factura['saldo'] > 0 && !(int) $factura['cancelado']
                && !str_contains(strtolower((string) $factura['status']), 'cancel')): ?>
                <a class="btn btn-primary" href="nuevo-complemento-pago.php?factura_id=<?= $id ?>">Crear complemento</a>
            <?php endif; ?>
        </div>
        <div class="card-body d-flex flex-wrap gap-4">
            <div>Total <strong><?= $dinero($factura['total_iva']) ?></strong></div>
            <div>Aplicado <strong><?= $dinero($factura['pagado']) ?></strong></div>
            <div>Saldo <strong><?= $dinero($factura['saldo']) ?></strong></div>
        </div>
        <div class="table-responsive">
            <table class="table align-middle mb-0">
                <thead><tr><th>Complemento</th><th>Parcialidad</th><th>Fecha de pago</th><th>Aplicado</th><th>Saldo restante</th><th>Estado</th></tr></thead>
                <tbody>
                <?php foreach ($factura['complementos'] as $fila): ?>
                    <tr>
                        <td><a href="complementos-pago.php?id=<?= (int) $fila['id'] ?>"><?= $esc(trim($fila['serie'] . '-' . ($fila['folio'] ?: $fila['id']), '-')) ?></a></td>
                        <td><?= (int) $fila['num_pago'] ?></td>
                        <td><?= $esc($fila['fecha_pago']) ?></td>
                        <td><?= $dinero($fila['monto']) ?></td>
                        <td><?= $dinero($fila['restante']) ?></td>
                        <td><?= $esc($fila['status']) ?></td>
                    </tr>
                <?php endforeach; ?>
                <?php if (!$factura['complementos']): ?><tr><td colspan="6" class="text-center text-muted py-4">Sin complementos asociados.</td></tr><?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
<?php endif; ?>
<?php require __DIR__ . '/templates/scripts.php'; ?>
