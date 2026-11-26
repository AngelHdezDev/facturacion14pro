<?php

declare(strict_types=1);

require_once __DIR__ . '/api/Autenticacion.php';

Autenticacion::exigirPagina();
$empresa = SesionEmpresa::empresaActual();
$usuario = Autenticacion::usuarioActualId();
$filas = [];
$error = '';
$pagina = max(1, filter_input(INPUT_GET, 'pagina', FILTER_VALIDATE_INT) ?: 1);
$porPagina = 25;
$total = 0;
$paginas = 1;
try {
    $conexion = Conexion::obtener();
    $empresaMovimiento = 'COALESCE(ca.razon, CAST(p.empresa AS UNSIGNED))';
    $filtros = "FROM pagos p
         INNER JOIN usuarios u ON u.id = :usuario AND u.cliente = CAST(TRIM(p.nombre) AS UNSIGNED)
         LEFT JOIN captura ca ON ca.id = p.id_captura
         INNER JOIN empresas emisora ON emisora.id = {$empresaMovimiento}
         WHERE TRIM(p.nombre) REGEXP '^[0-9]+$'
           AND u.cliente <> 13
           AND LOWER(TRIM(p.status)) = 'asignado' AND p.monto > 0
           AND LOWER(COALESCE(p.tipo_movimiento, '')) NOT LIKE '%retiro%'
           AND LOWER(COALESCE(p.tipo_movimiento, '')) NOT LIKE '%comisi%'
           AND UPPER(TRIM(COALESCE(p.banco, ''))) NOT IN ('STP', '99')
           AND COALESCE(p.id_factura, 0) IN (0, 2)
           AND (TRIM(COALESCE(p.id_factura_res, '')) = '' OR TRIM(p.id_factura_res) REGEXP '^0+$')
           AND NOT EXISTS (SELECT 1 FROM facturas_complementos fc WHERE fc.id_pago = p.id)";
    $conteo = $conexion->prepare("SELECT COUNT(*) {$filtros}");
    $conteo->bindValue(':usuario', $usuario, PDO::PARAM_INT);
    $conteo->execute();
    $total = (int) $conteo->fetchColumn();
    $paginas = max(1, (int) ceil($total / $porPagina));
    $pagina = min($pagina, $paginas);

    $consulta = $conexion->prepare(
        "SELECT p.id, p.fecha_operacion, p.fecha_banco, p.monto, p.descripcion,
                p.descripcion_detallada, p.tipo_movimiento, p.id_factura,
                {$empresaMovimiento} AS empresa_movimiento, emisora.razon AS empresa_nombre
         {$filtros} ORDER BY p.id DESC LIMIT :limite OFFSET :desplazamiento"
    );
    $consulta->bindValue(':usuario', $usuario, PDO::PARAM_INT);
    $consulta->bindValue(':limite', $porPagina, PDO::PARAM_INT);
    $consulta->bindValue(':desplazamiento', ($pagina - 1) * $porPagina, PDO::PARAM_INT);
    $consulta->execute();
    $filas = $consulta->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $excepcion) {
    error_log('Consulta de movimientos facturables: ' . $excepcion->getMessage());
    $error = 'No fue posible consultar los movimientos.';
}
$esc = static fn(mixed $valor): string => htmlspecialchars((string) $valor, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$fechaMovimiento = static function (array $fila): ?string {
    foreach ([$fila['fecha_operacion'], $fila['fecha_banco']] as $valor) {
        $valor = trim((string) $valor);
        if ($valor === '' || str_contains($valor, "\0")) continue;
        foreach (['Y-m-d', 'd/m/Y', 'd-m-Y'] as $formato) {
            $fecha = DateTimeImmutable::createFromFormat('!' . $formato, $valor);
            if ($fecha && $fecha->format($formato) === $valor) return $fecha->format('d/m/Y');
        }
    }
    return null;
};
$pageTitle = 'Movimientos para facturación';
$pageEyebrow = 'Facturas / Movimientos';
$pageAction = '<a href="facturas.php" class="btn btn-soft-secondary">Volver a facturas</a>';
require __DIR__ . '/templates/page-start.php';
?>
<?php if ($error !== ''): ?><div class="alert alert-danger"><?= $esc($error) ?></div><?php endif; ?>
<div class="card">
    <?php if ($filas !== []): ?>
        <div class="card-body border-bottom py-3 text-muted">
            Al crear un complemento se usará la empresa emisora del movimiento.
        </div>
    <?php endif; ?>
    <div class="table-responsive">
        <table class="table table-hover align-middle text-nowrap mb-0 erp-table">
            <thead>
                <tr>
                    <th scope="col" class="ps-3">Movimiento</th>
                    <th scope="col">Fecha</th>
                    <th scope="col">Empresa emisora</th>
                    <th scope="col">Descripción</th>
                    <th scope="col" class="text-end">Importe</th>
                    <th scope="col" class="text-end pe-3">Acciones</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($filas as $fila): ?>
                <?php
                $id = (int) $fila['id'];
                $fecha = $fechaMovimiento($fila);
                $descripcion = trim((string) $fila['descripcion']) ?: trim((string) $fila['descripcion_detallada']);
                $tipo = trim((string) $fila['tipo_movimiento']);
                $puedeFacturar = (int) $fila['id_factura'] === 0 && (int) $fila['empresa_movimiento'] === $empresa;
                ?>
                <tr>
                    <td class="ps-3">
                        <div class="d-flex align-items-center gap-2">
                            <span class="erp-avatar bg-primary-subtle text-primary flex-shrink-0" aria-hidden="true">
                                <i data-lucide="arrow-down-left" class="fs-17"></i>
                            </span>
                            <div>
                                <span class="fw-semibold">#<?= $id ?></span>
                                <?php if ($tipo !== ''): ?><small class="d-block text-muted"><?= $esc($tipo) ?></small><?php endif; ?>
                            </div>
                        </div>
                    </td>
                    <td<?= $fecha === null ? ' class="text-muted"' : '' ?>><?= $esc($fecha ?? 'Sin fecha') ?></td>
                    <td class="text-wrap" style="min-width: 12rem"><?= $esc($fila['empresa_nombre'] ?: ('Empresa #' . $fila['empresa_movimiento'])) ?></td>
                    <td class="text-wrap" style="min-width: 12rem; overflow-wrap: anywhere">
                        <?php if ($descripcion !== ''): ?>
                            <span class="fw-medium"><?= $esc($descripcion) ?></span>
                        <?php else: ?>
                            <span class="text-muted">Sin descripción</span>
                        <?php endif; ?>
                    </td>
                    <td class="text-end fw-semibold">$<?= number_format((float) $fila['monto'], 2) ?></td>
                    <td class="text-end pe-3">
                            <div class="d-flex justify-content-end gap-1">
                                <?php if ($puedeFacturar): ?>
                                    <a class="btn btn-sm btn-soft-primary" href="facturar.php?pago_id=<?= $id ?>">
                                        <i data-lucide="file-plus" class="fs-15 me-1" aria-hidden="true"></i>Facturar
                                    </a>
                                <?php endif; ?>
                                <a class="btn btn-sm btn-soft-secondary" href="nuevo-complemento-pago.php?pago_id=<?= $id ?>">
                                    <i data-lucide="receipt-text" class="fs-15 me-1" aria-hidden="true"></i>Crear complemento
                                </a>
                            </div>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if ($filas === [] && $error === ''): ?>
                <tr><td colspan="6" class="text-center text-muted py-5">
                    <i data-lucide="search-x" class="mb-2" style="width:34px;height:34px" aria-hidden="true"></i>
                    <p class="mb-0">Sin movimientos disponibles.</p>
                </td></tr>
            <?php endif; ?>
            </tbody>
        </table>
    </div>
    <?php if ($error === ''): ?>
        <div class="card-body border-top py-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
            <span class="text-muted fs-13">Mostrando <?= count($filas) ?> de <?= number_format($total) ?> movimientos</span>
            <nav aria-label="Paginación de movimientos">
                <ul class="pagination pagination-sm erp-pagination mb-0">
                    <li class="page-item<?= $pagina <= 1 ? ' disabled' : '' ?>">
                        <?php if ($pagina > 1): ?>
                            <a class="page-link" href="?pagina=<?= $pagina - 1 ?>">Anterior</a>
                        <?php else: ?>
                            <span class="page-link" aria-disabled="true">Anterior</span>
                        <?php endif; ?>
                    </li>
                    <li class="page-item active" aria-current="page"><span class="page-link"><?= $pagina ?> / <?= $paginas ?></span></li>
                    <li class="page-item<?= $pagina >= $paginas ? ' disabled' : '' ?>">
                        <?php if ($pagina < $paginas): ?>
                            <a class="page-link" href="?pagina=<?= $pagina + 1 ?>">Siguiente</a>
                        <?php else: ?>
                            <span class="page-link" aria-disabled="true">Siguiente</span>
                        <?php endif; ?>
                    </li>
                </ul>
            </nav>
        </div>
    <?php endif; ?>
</div>
<?php require __DIR__ . '/templates/scripts.php'; ?>
