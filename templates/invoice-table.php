<?php
$invoiceRows = $invoiceRows ?? [];
$invoiceType = $invoiceType ?? 'pending';
$invoiceShowTypeSelector = $invoiceShowTypeSelector ?? false;
$invoicePagination = $invoicePagination ?? ['total' => count($invoiceRows), 'pagina' => 1, 'paginas' => 1, 'por_pagina' => 10];
$invoiceSearch = (string) ($_GET['buscar'] ?? '');
$invoiceDate = (string) ($_GET['fecha'] ?? '');
$invoiceFrom = FacturaAdministrador::fechaValida($_GET['desde'] ?? '');
$invoiceTo = FacturaAdministrador::fechaValida($_GET['hasta'] ?? '');
$buildPageUrl = static function (int $page): string {
    $parameters = $_GET;
    $parameters['pagina'] = $page;
    return '?' . http_build_query($parameters);
};
$buildPrefacturaEditUrl = static function (int $invoiceId) use ($invoiceSearch, $invoiceDate, $invoicePagination): string {
    $parameters = ['id' => $invoiceId, 'volver_tipo' => 'prefacturas'];
    if ($invoiceSearch !== '') $parameters['volver_buscar'] = $invoiceSearch;
    if ($invoiceDate !== '') $parameters['volver_fecha'] = $invoiceDate;
    if ((int) $invoicePagination['pagina'] > 1) $parameters['volver_pagina'] = (int) $invoicePagination['pagina'];
    return 'facturar.php?' . http_build_query($parameters);
};
?>
<script src="assets/js/acciones-comprobante.js" defer></script>
<div class="card">
    <div class="card-body border-bottom">
        <form method="get" class="row g-2 align-items-center">
            <div class="<?= $invoiceShowTypeSelector ? 'col-lg-4' : 'col-lg-6' ?>">
                <div class="search-bar">
                    <span><i data-lucide="search"></i></span>
                    <input name="buscar" value="<?= htmlspecialchars($invoiceSearch) ?>" type="search" class="form-control" placeholder="Buscar folio, UUID, cliente, RFC o monto">
                </div>
            </div>
            <!-- Input de fecha adaptado con formato visual amigable -->
            <div class="col-sm-5 col-lg-3">
                <input name="fecha" id="filtro-fecha" value="<?= htmlspecialchars($invoiceDate) ?>" type="text" class="form-control" placeholder="Seleccionar fecha" aria-label="Filtrar por fecha">
            </div>
            <?php if ($invoiceShowTypeSelector): ?>
            <div class="col-sm-7 col-lg-2">
                <select name="tipo" class="form-select" aria-label="Tipo de documento" onchange="this.form.submit()">
                    <option value="facturas"<?= $invoiceType === 'stamped' ? ' selected' : '' ?>>Facturas</option>
                    <option value="prefacturas"<?= $invoiceType === 'prefactura' ? ' selected' : '' ?>>Prefacturas</option>
                </select>
            </div>
            <?php endif; ?>
            <div class="col-sm-7 col-lg-3 text-sm-end">
                <button class="btn btn-primary" type="submit"><i data-lucide="search" class="fs-16 me-1"></i>Buscar</button>
                <button class="btn btn-soft-success" type="submit" formaction="api/exportar-comprobantes.php" name="documento" value="<?= $invoiceType === 'stamped' ? 'facturas' : 'prefacturas' ?>">Excel</button>
                <?php if ($invoiceSearch !== '' || $invoiceDate !== '' || $invoiceFrom !== '' || $invoiceTo !== ''): ?>
                    <a href="<?= $invoiceShowTypeSelector && $invoiceType === 'prefactura' ? '?tipo=prefacturas' : '?' ?>" class="btn btn-soft-secondary ms-1">Limpiar</a>
                <?php endif; ?>
            </div>
            <div class="col-sm-6 col-lg-3">
                <label class="form-label" for="facturas-desde">Desde</label>
                <input class="form-control" id="facturas-desde" name="desde" type="date" value="<?= htmlspecialchars($invoiceFrom) ?>">
            </div>
            <div class="col-sm-6 col-lg-3">
                <label class="form-label" for="facturas-hasta">Hasta</label>
                <input class="form-control" id="facturas-hasta" name="hasta" type="date" value="<?= htmlspecialchars($invoiceTo) ?>">
            </div>
        </form>
    </div>
    <?php if ($invoiceType === 'prefactura' && $invoiceRows !== []): ?>
        <div class="card-body border-bottom py-2 d-flex align-items-center gap-2">
            <button id="deactivateSelectedPrefacturas" class="btn btn-sm btn-outline-danger" type="button" disabled><i data-lucide="trash-2" class="fs-16 me-1"></i>Eliminar seleccionadas</button>
            <small id="selectedPrefacturasCount" class="text-muted">0 seleccionadas en esta página</small>
        </div>
    <?php endif; ?>
    <div class="table-responsive">
        <table class="table table-hover text-nowrap mb-0 erp-table">
            <thead>
                <tr>
                    <?php if ($invoiceType === 'prefactura'): ?><th class="ps-3"><input id="selectAllPrefacturas" class="form-check-input" type="checkbox" aria-label="Seleccionar todas las prefacturas de esta página" <?= $invoiceRows === [] ? 'disabled' : '' ?>></th><?php endif; ?>
                    <th class="ps-3">Folio</th>
                    <th>Cliente</th>
                    <th>Fecha</th>
                    <th><?= $invoiceType === 'stamped' ? 'UUID / Timbrado' : ($invoiceType === 'prefactura' ? 'Detalle' : 'Vencimiento') ?></th>
                    <th>Total</th>
                    <th>Estado</th>
                    <th class="text-end pe-3">Acciones</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($invoiceRows as $row): ?>
                <tr>
                    <?php if ($invoiceType === 'prefactura'): ?><td class="ps-3"><input class="form-check-input js-prefactura-check" type="checkbox" value="<?= (int) $row['id'] ?>" aria-label="Seleccionar prefactura <?= htmlspecialchars($row['folio']) ?>"></td><?php endif; ?>
                    <td class="ps-3"><a href="#" class="fw-semibold"><?= htmlspecialchars($row['folio']) ?></a><small class="d-block text-muted"><?= htmlspecialchars($row['serie']) ?></small></td>
                    <td><div class="d-flex align-items-center gap-2"><span class="erp-avatar bg-primary-subtle text-primary"><?= htmlspecialchars($row['initials']) ?></span><div><span class="fw-medium"><?= htmlspecialchars($row['client']) ?></span><small class="d-block text-muted"><?= htmlspecialchars($row['rfc']) ?></small></div></div></td>
                    <td><?= htmlspecialchars($row['date']) ?></td>
                    <td><?php if ($invoiceType === 'stamped'): ?><span class="font-monospace fs-12"><?= htmlspecialchars($row['uuid']) ?></span><small class="d-block text-muted"><?= htmlspecialchars($row['due']) ?></small><?php else: ?><?= htmlspecialchars($row['due']) ?><?php endif; ?></td>
                    <td class="fw-semibold"><?= htmlspecialchars($row['total']) ?></td>
                    <td><span class="badge badge-soft-<?= htmlspecialchars($row['color']) ?><?= $invoiceType === 'stamped' ? ' js-invoice-status' : '' ?>"<?= $invoiceType === 'stamped' ? ' data-invoice-id="' . (int) $row['id'] . '"' : '' ?>><?= htmlspecialchars($row['status']) ?></span></td>
                    <td class="text-end pe-3">
                        <?php if ($invoiceType === 'stamped'): ?>
                            <?php $tipoComprobante = 'factura'; $idComprobante = $row['id']; $accionComprobante = 'enviar';
                            require __DIR__ . '/accion-comprobante.php'; ?>
                            <?php if (!empty($row['es_ppd'])): ?>
                                <a class="btn btn-sm btn-soft-primary" href="factura-complementos.php?id=<?= (int) $row['id'] ?>" title="Complementos asociados" aria-label="Ver complementos asociados"><i data-lucide="receipt-text" class="fs-16"></i></a>
                            <?php endif; ?>
                            <button class="btn btn-sm btn-soft-secondary js-view-invoice" type="button" data-pdf-url="api/factura-pdf.php?id=<?= (int) $row['id'] ?>&amp;vista=1" data-invoice-folio="<?= htmlspecialchars($row['folio']) ?>" title="Ver PDF" aria-label="Ver PDF de <?= htmlspecialchars($row['folio']) ?>"><i data-lucide="eye" class="fs-16"></i></button>
                            <a class="btn btn-sm btn-soft-primary" href="api/factura-documentos.php?id=<?= (int) $row['id'] ?>" title="Descargar documentos (XML y PDF)" aria-label="Descargar XML y PDF de <?= htmlspecialchars($row['folio']) ?>"><i data-lucide="folder-down" class="fs-16"></i></a>
                        <?php elseif ($invoiceType === 'prefactura'): ?>
                            <button class="btn btn-sm btn-soft-secondary js-view-invoice" type="button" data-invoice-type="prefactura" data-pdf-url="api/factura-pdf.php?id=<?= (int) $row['id'] ?>&amp;vista=1" data-invoice-folio="<?= htmlspecialchars($row['folio']) ?>" title="Ver prefactura" aria-label="Ver prefactura <?= htmlspecialchars($row['folio']) ?>"><i data-lucide="eye" class="fs-16"></i></button>
                            <a class="btn btn-sm btn-soft-primary" href="<?= htmlspecialchars($buildPrefacturaEditUrl((int) $row['id']), ENT_QUOTES, 'UTF-8') ?>" title="Editar prefactura" aria-label="Editar prefactura <?= htmlspecialchars($row['folio']) ?>"><i data-lucide="square-pen" class="fs-16"></i></a>
                            <a class="btn btn-sm btn-soft-primary" href="api/factura-pdf.php?id=<?= (int) $row['id'] ?>" title="Descargar prefactura" aria-label="Descargar prefactura <?= htmlspecialchars($row['folio']) ?>"><i data-lucide="file-down" class="fs-16"></i></a>
                            <button class="btn btn-sm btn-soft-success js-stamp-invoice" type="button" data-invoice-id="<?= (int) $row['id'] ?>" data-invoice-folio="<?= htmlspecialchars($row['folio']) ?>" title="Timbrar prefactura" aria-label="Timbrar prefactura <?= htmlspecialchars($row['folio']) ?>"><i data-lucide="badge-check" class="fs-16"></i></button>
                            <button class="btn btn-sm btn-soft-danger js-deactivate-prefactura" type="button" data-invoice-id="<?= (int) $row['id'] ?>" data-invoice-folio="<?= htmlspecialchars($row['folio']) ?>" title="Eliminar prefactura" aria-label="Eliminar prefactura <?= htmlspecialchars($row['folio']) ?>"><i data-lucide="trash-2" class="fs-16"></i></button>
                        <?php else: ?>
                            <a class="btn btn-sm btn-soft-primary" href="facturar.php?id=<?= (int) $row['id'] ?>" title="Editar"><i data-lucide="square-pen" class="fs-16"></i></a>
                            <a class="btn btn-sm btn-soft-danger" href="api/factura-pdf.php?id=<?= (int) $row['id'] ?>" title="Descargar PDF de prueba"><i data-lucide="file-down" class="fs-16"></i></a>
                            <button class="btn btn-sm btn-soft-success js-stamp-invoice" type="button" data-invoice-id="<?= (int) $row['id'] ?>" title="Timbrar"><i data-lucide="badge-check" class="fs-16"></i></button>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if ($invoiceRows === []): ?><tr><td colspan="<?= $invoiceType === 'prefactura' ? '8' : '7' ?>" class="text-center py-5"><i data-lucide="file-search" class="text-muted mb-2" style="width:34px;height:34px"></i><p class="text-muted mb-0">No se encontraron <?= $invoiceType === 'prefactura' ? 'prefacturas' : 'facturas' ?> con estos filtros.</p></td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>
    <div class="card-body border-top py-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
        <span class="text-muted fs-13">Mostrando <?= count($invoiceRows) ?> de <?= number_format((int) $invoicePagination['total']) ?> <?= $invoiceType === 'prefactura' ? 'prefacturas' : 'facturas' ?></span>
        <nav aria-label="Paginación de facturas"><ul class="pagination pagination-sm erp-pagination mb-0"><li class="page-item<?= $invoicePagination['pagina'] <= 1 ? ' disabled' : '' ?>"><a class="page-link" href="<?= htmlspecialchars($buildPageUrl(max(1, $invoicePagination['pagina'] - 1))) ?>">Anterior</a></li><li class="page-item active"><span class="page-link"><?= (int) $invoicePagination['pagina'] ?> / <?= (int) $invoicePagination['paginas'] ?></span></li><li class="page-item<?= $invoicePagination['pagina'] >= $invoicePagination['paginas'] ? ' disabled' : '' ?>"><a class="page-link" href="<?= htmlspecialchars($buildPageUrl(min($invoicePagination['paginas'], $invoicePagination['pagina'] + 1))) ?>">Siguiente</a></li></ul></nav>
    </div>
</div>

<!-- Script para inicializar Flatpickr con el formato deseado -->
<script>
    document.addEventListener("DOMContentLoaded", function () {
        if (typeof flatpickr !== "undefined") {
            flatpickr("#filtro-fecha", {
                dateFormat: "Y-m-d",      // Formato que se envía por GET al servidor (ej. 2026-09-18)
                altInput: true,           // Habilita un input visual alternativo
                altFormat: "d-M-Y",       // Formato visual que verá el usuario.
                locale: "es",             // Idioma español para los meses
                allowInput: true,
                onReady: function (_selectedDates, _dateStr, instance) {
                    if (instance.altInput) instance.altInput.placeholder = 'Seleccionar fecha';
                }
            });
        }
    });
</script>
