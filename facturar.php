<?php

declare(strict_types=1);

require_once __DIR__ . '/api/FacturaPendienteAdministrador.php';
require_once __DIR__ . '/api/Autenticacion.php';
require_once __DIR__ . '/api/ComplementoPagoAdministrador.php';

Autenticacion::exigirPagina();
$_SESSION['facturacion_csrf'] ??= bin2hex(random_bytes(32));
$facturaId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT) ?: 0;
$modoEdicion = $facturaId > 0;
$facturaPendiente = null;
$pagoId = $modoEdicion ? 0 : (filter_input(INPUT_GET, 'pago_id', FILTER_VALIDATE_INT) ?: 0);
$movimientoFactura = null;
$facturacionError = '';
try {
    $facturacion = new FacturacionAdministrador(Conexion::obtener());
    $contextoFactura = $facturacion->obtenerContexto();
    if ($pagoId > 0) {
        (new ComplementoMovimientoServicio())->obtenerDisponible(
            Conexion::obtener(), $pagoId, SesionEmpresa::empresaActual(), Autenticacion::usuarioActualId(), false, true
        );
        $movimientoFactura = FacturaDeposito::buscar(Conexion::obtener(), $pagoId, SesionEmpresa::empresaActual());
        if ($movimientoFactura === null) {
            throw new ComplementoPagoValidacionException('No fue posible consultar el depósito.');
        }
    }
    if ($modoEdicion) {
        $facturaPendiente = (new FacturaPendienteAdministrador(Conexion::obtener()))->obtener($facturaId);
        $movimientoFactura = $facturaPendiente['deposito'];
        $conceptosExistentes = [];
        foreach ($contextoFactura['conceptos'] as $concepto) {
            $conceptosExistentes[(int) $concepto['id']] = true;
        }
        foreach ($facturaPendiente['conceptos_historicos'] as $conceptoHistorico) {
            if (!isset($conceptosExistentes[(int) $conceptoHistorico['id']])) {
                $contextoFactura['conceptos'][] = $conceptoHistorico;
            }
        }
    }
} catch (ComplementoPagoValidacionException $error) {
    $facturacionError = $error->getMessage();
} catch (Throwable $error) {
    $contextoFactura = ['emisor' => [], 'clientes' => [], 'conceptos' => [], 'catalogos' => []];
    $facturacionError = 'No fue posible cargar los datos necesarios para preparar la factura.';
}

$emisor = $contextoFactura['emisor'];
$clientes = $contextoFactura['clientes'];
$clienteInicialId = $modoEdicion
    ? (int) ($facturaPendiente['cliente_id'] ?? 0)
    : (count($clientes) === 1 ? (int) $clientes[0]['id'] : 0);
$clienteInicialNombre = '';
foreach ($clientes as $cliente) {
    if ((int) $cliente['id'] === $clienteInicialId) {
        $clienteInicialNombre = (string) $cliente['nombre'];
        break;
    }
}
$repararTextoCatalogo = static function (string $texto): string {
    // Repara secuencias ya guardadas con UTF-8 interpretado como Windows-1252.
    return preg_replace_callback(
        '/Ã[^\x00-\x7F]|Â[^\x00-\x7F]|â[^\x00-\x7F]{2}/u',
        static function (array $coincidencia): string {
            $reparado = @iconv('UTF-8', 'Windows-1252', $coincidencia[0]);
            return is_string($reparado) && preg_match('//u', $reparado) === 1
                ? $reparado
                : $coincidencia[0];
        },
        $texto
    ) ?? $texto;
};
$conceptos = $contextoFactura['conceptos'];
foreach ($conceptos as &$concepto) {
    $concepto['concepto'] = $repararTextoCatalogo((string) ($concepto['concepto'] ?? ''));
}
unset($concepto);
$catalogos = $contextoFactura['catalogos'];
if (!empty($catalogos['metodos_pago'])) {
    foreach ($catalogos['metodos_pago'] as &$metodo) {
        $metodo['descripcion'] = $repararTextoCatalogo((string) ($metodo['descripcion'] ?? ''));
    }
    unset($metodo);
}
if (!empty($catalogos['formas_pago'])) {
    foreach ($catalogos['formas_pago'] as &$forma) {
        $forma['descripcion'] = $repararTextoCatalogo((string) ($forma['descripcion'] ?? ''));
    }
    unset($forma);
}
$fechaHoy = new DateTimeImmutable('today');
$fechaFacturaIso = $fechaHoy->format('Y-m-d');
$fechaFacturaVisible = $fechaHoy->format('d-M-Y');
$metodoPagoPueId = 0;
foreach (($catalogos['metodos_pago'] ?? []) as $metodoPago) {
    if ((string) ($metodoPago['clave'] ?? '') === 'PUE') {
        $metodoPagoPueId = (int) ($metodoPago['id'] ?? 0);
        break;
    }
}
$facturaCompletaInicial = $modoEdicion && (
    (float) ($facturaPendiente['retencion_isr_tasa'] ?? 0) > 0
    || (float) ($facturaPendiente['retencion_iva_tasa'] ?? 0) > 0
    || (string) ($facturaPendiente['exportacion'] ?? '01') !== '01'
    || ($metodoPagoPueId > 0 && (int) ($facturaPendiente['metodo_pago_id'] ?? 0) !== $metodoPagoPueId)
    || (string) ($facturaPendiente['uso_cfdi'] ?? 'G03') !== 'G03'
);
$pageTitle = $modoEdicion ? 'Editar factura pendiente' : 'Preparar factura CFDI 4.0';
$pageEyebrow = $modoEdicion ? 'Facturas / Editar pendiente' : 'Facturas / Nueva factura';
$activeModule = 'facturas';
$activePage = 'facturar';
$volverFiltros = [];
if ($modoEdicion && ($_GET['volver_tipo'] ?? '') === 'prefacturas') {
    $volverFiltros['tipo'] = 'prefacturas';
    $volverFecha = $_GET['volver_fecha'] ?? '';
    if (is_string($volverFecha) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $volverFecha, $coincidenciaFecha)
        && checkdate((int) $coincidenciaFecha[2], (int) $coincidenciaFecha[3], (int) $coincidenciaFecha[1])) {
        $volverFiltros['fecha'] = $volverFecha;
    }
    $volverBuscar = $_GET['volver_buscar'] ?? '';
    if (is_string($volverBuscar) && trim($volverBuscar) !== '') {
        $volverFiltros['buscar'] = trim($volverBuscar);
    }
    $volverPagina = filter_var($_GET['volver_pagina'] ?? null, FILTER_VALIDATE_INT);
    if ($volverPagina !== false && $volverPagina > 1) {
        $volverFiltros['pagina'] = $volverPagina;
    }
}
$volverUrl = 'facturas.php' . ($volverFiltros ? '?' . http_build_query($volverFiltros) : '');
$pageAction = '<div class="d-flex flex-wrap align-items-center justify-content-end gap-2">'
    . '<div class="invoice-type-switcher d-flex align-items-center gap-3 border rounded-3 px-3 py-2 bg-body-tertiary">'
    . '<i data-lucide="sliders-horizontal" class="text-primary flex-shrink-0"></i>'
    . '<div><small class="d-block text-uppercase text-muted fw-semibold">Tipo de factura</small>'
    . '<div class="form-check form-switch mb-0"><input id="invoiceTypeSwitch" class="form-check-input" type="checkbox" role="switch" '
    . ($facturaCompletaInicial ? 'checked' : '') . '><label id="invoiceTypeLabel" class="form-check-label fw-semibold" for="invoiceTypeSwitch">'
    . ($facturaCompletaInicial ? 'Factura avanzada' : 'Factura sencilla') . '</label></div>'
    . '<small id="invoiceTypeHint" class="d-block text-muted"></small></div></div>'
    . '<a href="' . htmlspecialchars($volverUrl, ENT_QUOTES, 'UTF-8') . '" class="btn btn-soft-secondary"><i data-lucide="arrow-left" class="fs-17 me-1"></i>Volver a inicio</a></div>';
require 'templates/page-start.php';
?>

<style>
    .invoice-step { width: 30px; height: 30px; border-radius: 9px; display: grid; place-items: center; font-weight: 700; }
    .invoice-fiscal-summary { min-height: 92px; }
    .invoice-concepts-table select { min-width: 260px; }
    .invoice-concepts-table input[type=number] { min-width: 110px; }
    .invoice-total-panel { position: sticky; top: 88px; }
    .invoice-money { font-variant-numeric: tabular-nums; }
    .invoice-readonly { background: var(--bs-tertiary-bg) !important; }
    .invoice-type-switcher .form-check-input { width: 2.75rem; height: 1.35rem; margin-top: .1rem; cursor: pointer; }
    .invoice-type-switcher .form-check-label { cursor: pointer; padding-left: .25rem; }
    @media (max-width: 991.98px) { .invoice-total-panel { position: static; } }
</style>

<?php if ($facturacionError !== ''): ?>
    <div class="alert alert-danger"><i data-lucide="database-zap" class="fs-18 me-2"></i><?= htmlspecialchars($facturacionError) ?></div>
<?php else: ?>
    <?php if ($movimientoFactura): ?>
        <div class="alert alert-info">Depósito del movimiento #<?= (int) $movimientoFactura['id'] ?> · $<?= number_format($movimientoFactura['monto'], 2) ?> <?= htmlspecialchars($movimientoFactura['moneda']) ?></div>
    <?php endif; ?>
    <?php if ($modoEdicion): ?>
        <div class="alert alert-warning d-flex align-items-start gap-2">
            <i data-lucide="square-pen" class="fs-19 mt-1 flex-shrink-0"></i>
            <div><strong>Editando <?= htmlspecialchars((string) ($facturaPendiente['folio'] ?? ('factura #' . $facturaId))) ?>.</strong> Al guardar se actualizarán esta factura pendiente y sus partidas. Si fue timbrada entretanto, el servidor rechazará la operación.</div>
        </div>
    <?php else: ?>
        <div class="alert alert-info d-flex align-items-start gap-2">
            <i data-lucide="shield-check" class="fs-19 mt-1 flex-shrink-0"></i>
            <div><strong>Preparador CFDI.</strong> La vista previa valida los datos sin guardarlos. Al confirmar, la factura se guardará y se enviará a timbrar.</div>
        </div>
    <?php endif; ?>

    <?php if (empty($emisor['completo'])): ?>
        <div class="alert alert-danger"><strong>El emisor está incompleto.</strong> <?= htmlspecialchars(implode(' ', $emisor['errores'] ?? [])) ?></div>
    <?php endif; ?>

    <form id="invoiceForm" novalidate>
        <div id="invoiceMessages"></div>
        <div class="row g-3">
            <div class="col-xl-8">
                <div class="card mb-3">
                    <div class="card-header d-flex align-items-center gap-2">
                        <span class="invoice-step bg-primary-subtle text-primary">1</span>
                        <div><h5 class="mb-0">Emisor y receptor</h5><small class="text-muted">Los datos fiscales provienen directamente de la base.</small></div>
                    </div>
                    <div class="card-body">
                        <div class="row g-3 mb-4">
                            <div class="col-12"><h6 class="text-uppercase text-muted fs-12 mb-0">Emisor · <?= htmlspecialchars((string) ($emisor['nombre'] ?? '')) ?></h6></div>
                            <div class="col-md-6 col-lg-5"><label class="form-label" for="emisorRazonSocial">Razón social</label><input id="emisorRazonSocial" class="form-control invoice-readonly" readonly value="<?= htmlspecialchars((string) ($emisor['nombre'] ?? '')) ?>"></div>
                            <div class="col-md-6 col-lg-3"><label class="form-label" for="emisorRfc">RFC</label><input id="emisorRfc" class="form-control invoice-readonly font-monospace" readonly value="<?= htmlspecialchars((string) ($emisor['rfc'] ?? '')) ?>"></div>
                            <div class="col-md-6 col-lg-2"><label class="form-label" for="emisorRegimen">Régimen</label><input id="emisorRegimen" class="form-control invoice-readonly" readonly value="<?= htmlspecialchars((string) ($emisor['regimen_fiscal'] ?? '')) ?>"></div>
                            <div class="col-md-6 col-lg-2"><label class="form-label" for="emisorCp">CP</label><input id="emisorCp" class="form-control invoice-readonly" readonly value="<?= htmlspecialchars((string) ($emisor['cp'] ?? '')) ?>"></div>
                        </div>
                        <hr>
                        <div class="row g-3">
                            <div class="col-md-6">
                                <label for="clienteRazonSocial" class="form-label">Razón social</label>
                                <input id="clienteRazonSocial" class="form-control invoice-readonly" readonly
                                    value="<?= htmlspecialchars($clienteInicialNombre, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>"
                                    placeholder="No tienes un cliente asignado">
                                <input id="clientIdInput" type="hidden" value="<?= $clienteInicialId ?>">
                            </div>
                            <div class="col-md-6">
                                <label for="profileSelect" class="form-label">Perfil fiscal / clave corta <span class="text-danger">*</span></label>
                                <select id="profileSelect" class="form-select" required disabled><option value="">Selecciona primero un cliente...</option></select>
                            </div>
                            <div class="col-12">
                                <div id="receiverSummary" class="invoice-fiscal-summary border rounded-3 p-3 bg-body-tertiary text-muted d-flex align-items-center">
                                    <?= $clienteInicialId > 0 ? 'Selecciona uno de los perfiles fiscales del cliente.' : 'No tienes un cliente asignado para facturar.' ?>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="card mb-3">
                    <div class="card-header d-flex align-items-center gap-2">
                        <span class="invoice-step bg-info-subtle text-info">2</span>
                        <div><h5 class="mb-0">Datos del comprobante</h5><small class="text-muted">CFDI 4.0 de tipo ingreso.</small></div>
                    </div>
                    <div class="card-body">
                        <div class="row g-3">
                            <div class="col-md-3"><label class="form-label">Tipo</label><input class="form-control invoice-readonly" value="I · Ingreso" readonly></div>
                            <div class="col-md-3"><label for="invoiceDate" class="form-label">Fecha</label><input id="invoiceDate" type="text" class="form-control invoice-readonly" readonly value="<?= htmlspecialchars($fechaFacturaVisible) ?>" data-date-iso="<?= htmlspecialchars($fechaFacturaIso) ?>"></div>
                            <div class="col-md-3"><label for="currencySelect" class="form-label">Moneda</label><select id="currencySelect" class="form-select" required><?php foreach (($catalogos['monedas'] ?? []) as $moneda): ?><option value="<?= (int) $moneda['id'] ?>" data-clave="<?= htmlspecialchars((string) $moneda['clave']) ?>" <?= ($modoEdicion ? (int) $facturaPendiente['moneda_id'] === (int) $moneda['id'] : $moneda['clave'] === 'MXN') ? 'selected' : '' ?>><?= htmlspecialchars($moneda['clave'] . ' · ' . $moneda['descripcion']) ?></option><?php endforeach; ?></select></div>
                            <div class="col-md-3" id="exchangeGroup"><label for="exchangeInput" class="form-label">Tipo de cambio</label><input id="exchangeInput" type="number" min="0.000001" step="0.000001" value="1" class="form-control" readonly></div>
                            <div id="paymentMethodGroup" class="col-md-6<?= $facturaCompletaInicial ? '' : ' d-none' ?>"><label for="paymentMethodSelect" class="form-label">Método de pago</label><select id="paymentMethodSelect" class="form-select" required><?php foreach (($catalogos['metodos_pago'] ?? []) as $metodo): ?><option value="<?= (int) $metodo['id'] ?>" data-clave="<?= htmlspecialchars((string) $metodo['clave']) ?>" <?= ($modoEdicion ? (int) $facturaPendiente['metodo_pago_id'] === (int) $metodo['id'] : $metodo['clave'] === 'PUE') ? 'selected' : '' ?>><?= htmlspecialchars($metodo['clave'] . ' · ' . $metodo['descripcion']) ?></option><?php endforeach; ?></select></div>
                            <div id="paymentFormGroup" class="<?= $facturaCompletaInicial ? 'col-md-6' : 'col-12' ?>"><label for="paymentFormSelect" class="form-label">Forma de pago</label><select id="paymentFormSelect" class="form-select" required><?php foreach (($catalogos['formas_pago'] ?? []) as $forma): ?><option value="<?= (int) $forma['id'] ?>" data-clave="<?= htmlspecialchars((string) $forma['clave']) ?>" <?= ($modoEdicion ? (int) $facturaPendiente['forma_pago_id'] === (int) $forma['id'] : $forma['clave'] === '03') ? 'selected' : '' ?>><?= htmlspecialchars($forma['clave'] . ' · ' . $forma['descripcion']) ?></option><?php endforeach; ?></select><small id="paymentFormHelp" class="text-muted d-none">Para PPD se utiliza 99 · Por definir.</small></div>
                            <div id="cfdiUseGroup" class="col-md-7<?= $facturaCompletaInicial ? '' : ' d-none' ?>"><label for="cfdiUseSelect" class="form-label">Uso CFDI</label><select id="cfdiUseSelect" class="form-select" required><option value="">Seleccionar uso...</option><?php foreach (($catalogos['usos_cfdi'] ?? []) as $uso): ?><option value="<?= htmlspecialchars((string) $uso['clave']) ?>" data-fisica="<?= !empty($uso['fisica']) ? '1' : '0' ?>" data-moral="<?= !empty($uso['moral']) ? '1' : '0' ?>" <?= ($modoEdicion ? (string) $facturaPendiente['uso_cfdi'] === (string) $uso['clave'] : $uso['clave'] === 'G03') ? 'selected' : '' ?>><?= htmlspecialchars($uso['clave'] . ' · ' . $uso['descripcion']) ?></option><?php endforeach; ?></select></div>
                            <div class="col-md-5 invoice-advanced-field<?= $facturaCompletaInicial ? '' : ' d-none' ?>"><label for="exportSelect" class="form-label">Exportación</label><select id="exportSelect" class="form-select" required <?= $modoEdicion ? 'disabled' : '' ?>><?php foreach (($catalogos['exportaciones'] ?? []) as $exportacion): ?><option value="<?= htmlspecialchars((string) $exportacion['clave']) ?>"><?= htmlspecialchars($exportacion['clave'] . ' · ' . $exportacion['descripcion']) ?></option><?php endforeach; ?></select><?php if ($modoEdicion): ?><small class="text-muted">El esquema actual solo permite conservar 01.</small><?php endif; ?></div>
                            <div id="vatRateGroup" class="<?= $facturaCompletaInicial ? 'col-md-4' : 'col-12' ?>">
                                <label for="vatRateSelect" class="form-label">IVA trasladado</label>
                                <select id="vatRateSelect" class="form-select" disabled>
                                    <option value="">Selecciona un perfil fiscal</option>
                                    <option value="concepto">Según concepto (permite combinar)</option>
                                    <option value="0">IVA 0%</option>
                                    <option value="16">IVA 16%</option>
                                </select>
                                <small id="vatRateHelp" class="text-muted">Selecciona el IVA que debe aplicarse.</small>
                            </div>
                            <div class="col-md-4 invoice-advanced-field<?= $facturaCompletaInicial ? '' : ' d-none' ?>">
                                <div class="form-check mb-2">
                                    <input id="includeWithholdingIsr" class="form-check-input" type="checkbox" <?= $modoEdicion && (float) ($facturaPendiente['retencion_isr_tasa'] ?? 0) > 0 ? 'checked' : '' ?>>
                                    <label class="form-check-label fw-semibold" for="includeWithholdingIsr">Agregar retención ISR al XML</label>
                                </div>
                                <label for="withholdingIsrInput" class="form-label">Retención ISR (%)</label>
                                <input id="withholdingIsrInput" type="number" class="form-control" min="0" max="100" step="0.000001" value="<?= htmlspecialchars((string) ($modoEdicion ? ($facturaPendiente['retencion_isr_tasa'] ?? 0) : 0)) ?>" <?= !$modoEdicion || (float) ($facturaPendiente['retencion_isr_tasa'] ?? 0) <= 0 ? 'disabled' : '' ?>>
                                <small class="text-muted">Para persona moral: 10%.</small>
                            </div>
                            <div class="col-md-4 invoice-advanced-field<?= $facturaCompletaInicial ? '' : ' d-none' ?>">
                                <div class="form-check mb-2">
                                    <input id="includeWithholdingVat" class="form-check-input" type="checkbox" <?= $modoEdicion && (float) ($facturaPendiente['retencion_iva_tasa'] ?? 0) > 0 ? 'checked' : '' ?>>
                                    <label class="form-check-label fw-semibold" for="includeWithholdingVat">Agregar retención IVA al XML</label>
                                </div>
                                <label for="withholdingVatInput" class="form-label">Retención IVA (%)</label>
                                <input id="withholdingVatInput" type="number" class="form-control" min="0" max="100" step="0.000001" value="<?= htmlspecialchars((string) ($modoEdicion ? ($facturaPendiente['retencion_iva_tasa'] ?? 0) : 0)) ?>" <?= !$modoEdicion || (float) ($facturaPendiente['retencion_iva_tasa'] ?? 0) <= 0 ? 'disabled' : '' ?>>
                                <small class="text-muted">Para persona moral: 10.6667%.</small>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="card">
                    <div class="card-header d-flex flex-wrap align-items-center justify-content-between gap-2">
                        <div class="d-flex align-items-center gap-2"><span class="invoice-step bg-success-subtle text-success">3</span><div><h5 class="mb-0">Conceptos facturables</h5><small class="text-muted"><?= count($conceptos) ?> conceptos disponibles para la empresa activa.</small></div></div>
                        <div class="d-flex flex-wrap align-items-center gap-3">
                            <div class="invoice-type-switcher form-check form-switch mb-0">
                                <input id="grossTotalSwitch" class="form-check-input" type="checkbox" role="switch" title="Apagado: precio neto antes de IVA. Encendido: precio total con IVA incluido.">
                                <label id="grossTotalLabel" class="form-check-label" for="grossTotalSwitch">Neto</label>
                            </div>
                            <button id="addItemButton" type="button" class="btn btn-sm btn-soft-primary"><i data-lucide="plus" class="fs-16 me-1"></i>Agregar concepto</button>
                        </div>
                    </div>
                    <div class="table-responsive">
                        <table class="table align-middle mb-0 invoice-concepts-table">
                            <thead><tr><th class="ps-3">Concepto</th><th>Cantidad</th><th id="unitPriceHeading">Precio unitario</th>
                            <!-- Columnas de partida reservadas para uso futuro:
                            <th>Descuento</th><th>Importe</th><th>IVA</th><th>Total</th>
                            -->
                            <th></th></tr></thead>
                            <tbody id="invoiceItems"></tbody>
                        </table>
                    </div>
                    <div id="emptyItems" class="text-center py-5 text-muted"><i data-lucide="package-plus" style="width:34px;height:34px" class="mb-2"></i><p class="mb-0">Agrega el primer concepto de la factura.</p></div>
                </div>
            </div>

            <div class="col-xl-4">
                <div class="card invoice-total-panel">
                    <div class="card-header"><h5 class="mb-0">Resumen</h5></div>
                    <div class="card-body">
                        <div class="d-flex justify-content-between mb-2"><span class="text-muted">Subtotal</span><strong id="summarySubtotal" class="invoice-money">$0.00</strong></div>
                        <div class="d-flex justify-content-between mb-2"><span class="text-muted">Descuento</span><strong id="summaryDiscount" class="invoice-money text-danger">-$0.00</strong></div>
                        <div class="d-flex justify-content-between mb-3"><span class="text-muted">IVA trasladado</span><strong id="summaryTax" class="invoice-money">$0.00</strong></div>
                        <div class="d-flex justify-content-between mb-2"><span class="text-muted">ISR retenido</span><strong id="summaryWithholdingIsr" class="invoice-money text-danger">-$0.00</strong></div>
                        <div class="d-flex justify-content-between mb-3"><span class="text-muted">IVA retenido</span><strong id="summaryWithholdingVat" class="invoice-money text-danger">-$0.00</strong></div>
                        <div class="border-top pt-3 d-flex justify-content-between align-items-center"><span class="fw-semibold">Total</span><span id="summaryTotal" class="fs-3 fw-bold text-primary invoice-money">$0.00</span></div>
                        <?php if ($movimientoFactura): ?>
                            <div id="invoiceDepositAlert" class="alert mt-3 mb-0 d-none" role="status" aria-atomic="true">
                                <strong id="invoiceDepositTitle" class="d-block"></strong>
                                <span id="invoiceDepositDetail"></span>
                            </div>
                        <?php endif; ?>
                        <div class="alert alert-warning fs-13 mt-3 mb-3"><?= $modoEdicion ? 'Guardar actualizará únicamente esta factura pendiente.' : 'La validación no guardará la factura.' ?></div>
                        <div class="d-flex gap-2">
                            <button id="validateButton" type="submit" class="btn btn-primary flex-fill" data-emisor-completo="<?= !empty($emisor['completo']) ? '1' : '0' ?>" <?= $modoEdicion || $movimientoFactura || empty($emisor['completo']) ? 'disabled' : '' ?>><i data-lucide="<?= $modoEdicion ? 'save' : 'file-check-2' ?>" class="fs-17 me-1"></i><?= $modoEdicion ? 'Guardar cambios' : 'Validar y previsualizar' ?></button>
                            <?php if ($modoEdicion): ?>
                                <button id="stampPendingButton" type="button" class="btn btn-outline-primary flex-fill" disabled><i data-lucide="badge-check" class="fs-17 me-1"></i>Timbrar</button>
                            <?php endif; ?>
                        </div>
                        <?php if ($modoEdicion): ?><small id="stampPendingHint" class="text-muted d-none mt-2">Guarda los cambios antes de timbrar.</small><?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
    </form>

    <div class="modal fade" id="previewModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-xl modal-dialog-scrollable"><div class="modal-content">
            <div class="modal-header"><div><h5 class="modal-title">Vista previa CFDI 4.0</h5><p class="text-muted mb-0 fs-13"><?= $modoEdicion ? 'Cambios guardados en la factura pendiente; aún no tiene validez fiscal.' : 'Documento no persistido y sin validez fiscal.' ?></p></div><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
            <div class="modal-body" id="previewContent"></div>
            <div class="modal-footer">
                <button id="savePrefacturaButton" type="button" class="btn btn-outline-primary<?= $modoEdicion ? ' d-none' : '' ?>" disabled><i data-lucide="download" class="fs-17 me-1"></i>Guardar y descargar prefactura</button>
                <?php if ($modoEdicion): ?>
                    <button id="downloadEditedPrefacturaButton" type="button" class="btn btn-outline-primary" disabled><i data-lucide="download" class="fs-17 me-1"></i>Guardar y descargar prefactura</button>
                <?php endif; ?>
                <button id="saveInvoiceButton" type="button" class="btn btn-primary<?= $modoEdicion ? ' d-none' : '' ?>" disabled>Guardar y timbrar factura</button>
                <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cerrar</button>
            </div>
        </div></div>
    </div>
    <div class="modal fade" id="prefacturaPdfModal" tabindex="-1" aria-labelledby="prefacturaPdfModalTitle" aria-hidden="true">
        <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable"><div class="modal-content">
            <div class="modal-header"><div><h5 class="modal-title" id="prefacturaPdfModalTitle">Prefactura</h5><p class="text-muted mb-0 fs-13">Guardada como pendiente · Sin timbrar y sin validez fiscal</p></div><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Cerrar"></button></div>
            <div class="modal-body p-0 position-relative" style="min-height:75vh">
                <div id="prefacturaPdfLoader" class="position-absolute top-0 start-0 w-100 h-100 d-flex align-items-center justify-content-center bg-body" style="z-index:2" role="status" aria-live="polite"><div class="text-center"><div class="spinner-border text-primary mb-3" aria-hidden="true"></div><p class="fw-semibold mb-0">Cargando prefactura…</p></div></div>
                <iframe id="prefacturaPdfFrame" title="Vista previa de la prefactura en PDF" style="width:100%;height:75vh;border:0;background:#fff;visibility:hidden"></iframe>
            </div>
            <div class="modal-footer"><a class="btn btn-soft-secondary" href="facturas.php?tipo=prefacturas">Ver prefacturas</a><button type="button" class="btn btn-primary" data-bs-dismiss="modal">Cerrar</button></div>
        </div></div>
    </div>
<?php endif; ?>

<?php
$configuracionJs = json_encode([
    'pagoId' => $modoEdicion ? 0 : (int) ($movimientoFactura['id'] ?? 0),
    'deposito' => $movimientoFactura,
    'csrf' => (string) $_SESSION['facturacion_csrf'],
    'conceptos' => $conceptos,
    'edicion' => $modoEdicion ? $facturaPendiente : null,
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR);
$pageScripts = $facturacionError === '' ? '<script>window.facturacionConfig=' . $configuracionJs . ';</script>' . <<<'HTML'
<script>
(async function () {
    'use strict';
    const config = window.facturacionConfig;
    const form = document.getElementById('invoiceForm');
    const stampPendingButton = document.getElementById('stampPendingButton');
    const stampPendingHint = document.getElementById('stampPendingHint');
    const clientIdInput = document.getElementById('clientIdInput');
    const profileSelect = document.getElementById('profileSelect');
    const receiverSummary = document.getElementById('receiverSummary');
    const currencySelect = document.getElementById('currencySelect');
    const exchangeInput = document.getElementById('exchangeInput');
    const paymentMethodGroup = document.getElementById('paymentMethodGroup');
    const paymentMethodSelect = document.getElementById('paymentMethodSelect');
    const paymentFormGroup = document.getElementById('paymentFormGroup');
    const paymentFormSelect = document.getElementById('paymentFormSelect');
    const paymentFormHelp = document.getElementById('paymentFormHelp');
    const useSelect = document.getElementById('cfdiUseSelect');
    const useGroup = document.getElementById('cfdiUseGroup');
    const invoiceTypeSwitch = document.getElementById('invoiceTypeSwitch');
    const invoiceTypeLabel = document.getElementById('invoiceTypeLabel');
    const invoiceTypeHint = document.getElementById('invoiceTypeHint');
    const grossTotalSwitch = document.getElementById('grossTotalSwitch');
    const grossTotalLabel = document.getElementById('grossTotalLabel');
    const unitPriceHeading = document.getElementById('unitPriceHeading');
    const advancedFields = [...document.querySelectorAll('.invoice-advanced-field')];
    const exportSelect = document.getElementById('exportSelect');
    const vatRateGroup = document.getElementById('vatRateGroup');
    const vatRateSelect = document.getElementById('vatRateSelect');
    const vatRateHelp = document.getElementById('vatRateHelp');
    const withholdingIsrInput = document.getElementById('withholdingIsrInput');
    const withholdingVatInput = document.getElementById('withholdingVatInput');
    const includeWithholdingIsr = document.getElementById('includeWithholdingIsr');
    const includeWithholdingVat = document.getElementById('includeWithholdingVat');
    const itemsBody = document.getElementById('invoiceItems');
    const emptyItems = document.getElementById('emptyItems');
    const messages = document.getElementById('invoiceMessages');
    const validateButton = document.getElementById('validateButton');
    const invoiceDepositAlert = document.getElementById('invoiceDepositAlert');
    const invoiceDepositTitle = document.getElementById('invoiceDepositTitle');
    const invoiceDepositDetail = document.getElementById('invoiceDepositDetail');
    const saveInvoiceButton = document.getElementById('saveInvoiceButton');
    const savePrefacturaButton = document.getElementById('savePrefacturaButton');
    const downloadEditedPrefacturaButton = document.getElementById('downloadEditedPrefacturaButton');
    const previewContent = document.getElementById('previewContent');
    const previewModalElement = document.getElementById('previewModal');
    const prefacturaPdfModalElement = document.getElementById('prefacturaPdfModal');
    const prefacturaPdfTitle = document.getElementById('prefacturaPdfModalTitle');
    const prefacturaPdfFrame = document.getElementById('prefacturaPdfFrame');
    const prefacturaPdfLoader = document.getElementById('prefacturaPdfLoader');
    const concepts = new Map(config.conceptos.map(item => [String(item.id), item]));
    const editing = config.edicion;
    let profiles = new Map();
    let rowSequence = 0;
    let validatedPayload = null;
    let prefacturaPdfUrl = null;
    let receiverPersonType = '';
    let restoringEditingRetentions = Boolean(editing);
    let originalEditSnapshot = null;
    let savingEdit = false;
    let stampingEdit = false;
    let stampResultUncertain = false;
    let validatingInvoice = false;
    let depositoCoincide = !config.deposito;
    let excesoDepositoNotificado = false;
    let lastImmediatePaymentForm = [...paymentFormSelect.options].find(option => option.selected && !['30', '99'].includes(option.dataset.clave))?.value
        || [...paymentFormSelect.options].find(option => !['30', '99'].includes(option.dataset.clave))?.value || '';

    prefacturaPdfFrame.addEventListener('load', () => {
        prefacturaPdfLoader.classList.remove('d-flex');
        prefacturaPdfLoader.classList.add('d-none');
        prefacturaPdfFrame.style.visibility = 'visible';
    });
    prefacturaPdfModalElement.addEventListener('hidden.bs.modal', () => {
        prefacturaPdfFrame.src = 'about:blank';
        if (prefacturaPdfUrl) URL.revokeObjectURL(prefacturaPdfUrl);
        window.location.reload();
    });

    async function downloadAndShowPrefactura(pdfUrl, folio) {
        const pdfResponse = await fetch(pdfUrl, {credentials: 'same-origin'});
        if (!pdfResponse.ok || !(pdfResponse.headers.get('Content-Type') || '').toLowerCase().includes('application/pdf')) {
            throw new Error('La prefactura se guardó, pero no fue posible abrir su PDF. Puedes descargarlo de nuevo desde Prefacturas.');
        }
        const pdfBlob = await pdfResponse.blob();
        if (pdfBlob.size === 0) {
            throw new Error('La prefactura se guardó, pero el PDF descargado está vacío. Puedes volver a descargarlo desde Prefacturas.');
        }
        prefacturaPdfUrl = URL.createObjectURL(pdfBlob);
        const nombreArchivo = /filename="?([^";]+)"?/i.exec(pdfResponse.headers.get('Content-Disposition') || '')?.[1]
            || 'Prefactura-' + folio + '.pdf';
        const download = document.createElement('a');
        download.href = prefacturaPdfUrl;
        download.download = nombreArchivo;
        document.body.appendChild(download);
        download.click();
        download.remove();
        prefacturaPdfTitle.textContent = 'Prefactura ' + folio;
        prefacturaPdfLoader.classList.remove('d-none');
        prefacturaPdfLoader.classList.add('d-flex');
        prefacturaPdfFrame.style.visibility = 'hidden';
        previewModalElement.addEventListener('hidden.bs.modal', () => {
            prefacturaPdfFrame.src = prefacturaPdfUrl;
            bootstrap.Modal.getOrCreateInstance(prefacturaPdfModalElement).show();
        }, {once: true});
        bootstrap.Modal.getOrCreateInstance(previewModalElement).hide();
    }

    function money(value, currency = selectedCode(currencySelect) || 'MXN') {
        return new Intl.NumberFormat('es-MX', {style: 'currency', currency: currency}).format(Number(value) || 0);
    }

    function unidadesRedondeadas(value, factor) {
        const absoluto = Math.abs(value);
        return Math.sign(value) * Math.round((absoluto + absoluto * Number.EPSILON) * factor);
    }

    function actualizarAvisoDeposito(totalCentavos) {
        if (!config.deposito) return;
        const {monto, moneda} = config.deposito;
        const monedaFactura = selectedCode(currencySelect) || 'MXN';
        const mismaMoneda = monedaFactura === moneda;
        const diferencia = unidadesRedondeadas(monto, 100) - totalCentavos;
        depositoCoincide = mismaMoneda && diferencia === 0 && totalCentavos > 0;
        const importe = money(Math.abs(diferencia) / 100, moneda);
        const titulo = !mismaMoneda ? 'Selecciona la moneda del depósito (' + moneda + ')'
            : depositoCoincide ? 'El total coincide con el depósito'
                : diferencia < 0 ? 'El total excede el depósito por ' + importe
                    : 'Faltan ' + importe + ' en el total de la factura';
        const detalle = 'Depósito: ' + money(monto, moneda) + ' ' + moneda
            + ' · Total de la factura: ' + money(totalCentavos / 100, monedaFactura) + ' ' + monedaFactura;
        invoiceDepositAlert.classList.remove('d-none');
        invoiceDepositAlert.classList.toggle('alert-success', depositoCoincide);
        invoiceDepositAlert.classList.toggle('alert-danger', !mismaMoneda || diferencia < 0);
        invoiceDepositAlert.classList.toggle('alert-warning', mismaMoneda && diferencia > 0);
        if (invoiceDepositTitle.textContent !== titulo) invoiceDepositTitle.textContent = titulo;
        if (invoiceDepositDetail.textContent !== detalle) invoiceDepositDetail.textContent = detalle;
        updateSaveAvailability();

        if (!mismaMoneda || diferencia >= 0) excesoDepositoNotificado = false;
        if (mismaMoneda && diferencia < 0 && !excesoDepositoNotificado
            && (!editing || originalEditSnapshot !== null)) {
            excesoDepositoNotificado = true;
            if (window.Swal) Swal.fire({icon: 'error', title: titulo, text: detalle, confirmButtonText: 'Revisar importes'});
            else window.alert(titulo + '\n\n' + detalle);
        }
    }

    function formatUnitPrice(value) {
        const raw = String(value ?? '').replaceAll(',', '');
        if (!/^\d*(?:\.\d{0,6})?$/.test(raw)) return null;
        const [integer, decimals] = raw.split('.');
        const grouped = integer.replace(/\B(?=(\d{3})+(?!\d))/g, ',');
        return decimals === undefined ? grouped : grouped + '.' + decimals;
    }

    function updateUnitPriceInput(input) {
        const digitsBeforeCursor = input.value.slice(0, input.selectionStart ?? input.value.length).replaceAll(',', '').length;
        const formatted = formatUnitPrice(input.value);
        if (formatted === null) {
            input.value = input.dataset.lastValid || '0';
            input.setSelectionRange(input.value.length, input.value.length);
            return;
        }
        input.value = formatted;
        input.dataset.lastValid = formatted;
        let position = 0, characters = 0;
        while (position < formatted.length && characters < digitsBeforeCursor) {
            if (formatted[position] !== ',') characters++;
            position++;
        }
        input.setSelectionRange(position, position);
    }

    function unitPriceValue(input) {
        return Number(input.value.replaceAll(',', '')) || 0;
    }

    function vatRateForConcept(concept) {
        if (concept?.objeto_impuesto !== '02') return 0;
        const mode = vatRateSelect.value;
        return mode === '0' || mode === '16' ? Number(mode) : Number(concept.tasa_iva) || 0;
    }

    function netUnitPrice(row) {
        const price = unitPriceValue(row.querySelector('.item-price'));
        if (!grossTotalSwitch.checked) return price;
        const concept = concepts.get(row.querySelector('.item-concept').value);
        const rate = vatRateForConcept(concept);
        // El backend guarda el valor unitario CFDI con hasta seis decimales.
        return Math.round(price / (1 + rate / 100) * 1e6) / 1e6;
    }

    function escapeHtml(value) {
        const node = document.createElement('div');
        node.textContent = String(value ?? '');
        return node.innerHTML;
    }

    async function readApiJson(response, operation) {
        const body = await response.text();
        if (!body.trim()) {
            const error = new Error('El servidor no devolvió información al intentar ' + operation + '.');
            error.httpStatus = response.status;
            error.stage = 'respuesta del servidor';
            throw error;
        }
        try {
            return JSON.parse(body);
        } catch (parseError) {
            const error = new Error(
                'El servidor devolvió una respuesta no válida al intentar ' + operation
                + '. Esto suele indicar un error de PHP o de configuración en producción.'
            );
            error.httpStatus = response.status;
            error.stage = 'respuesta del servidor';
            throw error;
        }
    }

    function selectedCode(select) {
        return select.options[select.selectedIndex]?.dataset.clave || '';
    }

    function isCompleteInvoice() {
        return invoiceTypeSwitch.checked;
    }

    function syncPaymentMethod() {
        const deferred = isCompleteInvoice() && selectedCode(paymentMethodSelect) === 'PPD';
        if (deferred) {
            if (!['30', '99'].includes(selectedCode(paymentFormSelect))) {
                lastImmediatePaymentForm = paymentFormSelect.value;
            }
            const undefinedForm = [...paymentFormSelect.options].find(option => option.dataset.clave === '99');
            if (undefinedForm) paymentFormSelect.value = undefinedForm.value;
        } else if (['30', '99'].includes(selectedCode(paymentFormSelect))) {
            paymentFormSelect.value = lastImmediatePaymentForm;
        }
        [...paymentFormSelect.options].forEach(option => {
            option.disabled = deferred ? option.dataset.clave !== '99' : ['30', '99'].includes(option.dataset.clave);
        });
        paymentFormSelect.disabled = deferred;
        paymentFormHelp.classList.toggle('d-none', !deferred);
    }

    function applyInvoiceType() {
        const complete = isCompleteInvoice();
        invoiceTypeLabel.textContent = complete ? 'Factura avanzada' : 'Factura sencilla';
        advancedFields.forEach(field => field.classList.toggle('d-none', !complete));
        paymentMethodGroup.classList.toggle('d-none', !complete);
        useGroup.classList.toggle('d-none', !complete);
        paymentFormGroup.classList.toggle('col-md-6', complete);
        paymentFormGroup.classList.toggle('col-12', !complete);
        vatRateGroup.classList.toggle('col-md-4', complete);
        vatRateGroup.classList.toggle('col-12', !complete);
        exportSelect.required = complete;
        paymentMethodSelect.required = complete;
        useSelect.required = complete;
        if (!complete) {
            const pueOption = [...paymentMethodSelect.options].find(option => option.dataset.clave === 'PUE');
            if (pueOption) paymentMethodSelect.value = pueOption.value;
            useSelect.value = 'G03';
        }
        syncPaymentMethod();
        updateVatDisplay();
        calculate();
    }

    function personTypeFromRfc(rfc) {
        const length = String(rfc || '').toUpperCase().replace(/[^A-Z0-9Ñ&]/g, '').length;
        if (length === 13) return 'fisica';
        if (length === 12) return 'moral';
        return '';
    }

    function updateVatDisplay() {
        const complete = isCompleteInvoice();
        vatRateSelect.disabled = complete && !receiverPersonType;
        if (!receiverPersonType) {
            vatRateSelect.value = complete ? '' : (vatRateSelect.value || '16');
            vatRateHelp.textContent = complete
                ? 'Selecciona un perfil fiscal para elegir el IVA.'
                : 'IVA 16% predeterminado; puedes cambiarlo según corresponda.';
            return;
        }
        if (vatRateSelect.value === 'concepto') {
            vatRateHelp.textContent = 'Cada concepto conserva su tasa y pueden combinarse 0% y 16%.';
        } else {
            vatRateHelp.textContent = 'Se aplicará ' + vatRateSelect.value + '% a todos los conceptos gravados.';
        }
    }

    function resetReceiverTaxRule() {
        receiverPersonType = '';
        invoiceTypeSwitch.disabled = false;
        invoiceTypeHint.textContent = 'Selección manual; el RFC ajusta los impuestos.';
        vatRateSelect.value = '';
        withholdingIsrInput.value = '0';
        withholdingVatInput.value = '0';
        includeWithholdingIsr.checked = false;
        includeWithholdingVat.checked = false;
        syncWithholdingControls();
        applyInvoiceType();
    }

    function syncWithholdingControls() {
        withholdingIsrInput.disabled = !includeWithholdingIsr.checked;
        withholdingVatInput.disabled = !includeWithholdingVat.checked;
    }

    function applyReceiverTaxRule(profile) {
        receiverPersonType = personTypeFromRfc(profile?.rfc);
        if (!receiverPersonType) {
            invoiceTypeSwitch.disabled = false;
            invoiceTypeHint.textContent = 'RFC no clasificable; la selección del tipo sigue siendo manual.';
            updateVatDisplay();
            calculate();
            return;
        }
        const moral = receiverPersonType === 'moral';
        invoiceTypeSwitch.disabled = false;
        invoiceTypeHint.textContent = moral
            ? 'Persona moral detectada; elige sencilla o avanzada.'
            : 'Persona física detectada; elige sencilla o avanzada.';
        if (restoringEditingRetentions) {
            vatRateSelect.value = ['concepto', '0', '16'].includes(editing.iva_modo)
                ? editing.iva_modo
                : 'concepto';
        } else if (isCompleteInvoice()) {
            vatRateSelect.value = moral ? 'concepto' : '16';
        } else if (!['concepto', '0', '16'].includes(vatRateSelect.value)) {
            vatRateSelect.value = '16';
        }
        if (restoringEditingRetentions) {
            const savedIsrRate = Number(editing.retencion_isr_tasa) || 0;
            const savedVatRate = Number(editing.retencion_iva_tasa) || 0;
            withholdingIsrInput.value = String(savedIsrRate);
            withholdingVatInput.value = String(savedVatRate);
            includeWithholdingIsr.checked = savedIsrRate > 0;
            includeWithholdingVat.checked = savedVatRate > 0;
        } else {
            withholdingIsrInput.value = moral ? '10' : '0';
            withholdingVatInput.value = moral ? '10.6667' : '0';
            includeWithholdingIsr.checked = moral;
            includeWithholdingVat.checked = moral;
        }
        syncWithholdingControls();
        applyInvoiceType();
        [...itemsBody.rows].forEach(row => conceptChanged(row, false));
    }

    function showMessages(errors, warnings) {
        const blocks = [];
        if (errors?.length) blocks.push('<div class="alert alert-danger"><strong>Corrige lo siguiente:</strong><ul class="mb-0 mt-2">' + errors.map(error => '<li>' + escapeHtml(error) + '</li>').join('') + '</ul></div>');
        if (warnings?.length) blocks.push('<div class="alert alert-warning"><ul class="mb-0">' + warnings.map(warning => '<li>' + escapeHtml(warning) + '</li>').join('') + '</ul></div>');
        messages.innerHTML = blocks.join('');
        if (errors?.length) messages.scrollIntoView({behavior: 'smooth', block: 'start'});
    }

    async function loadProfiles() {
        profiles = new Map();
        resetReceiverTaxRule();
        profileSelect.disabled = true;
        profileSelect.replaceChildren(new Option('Cargando perfiles...', ''));
        receiverSummary.className = 'invoice-fiscal-summary border rounded-3 p-3 bg-body-tertiary text-muted d-flex align-items-center';
        receiverSummary.textContent = 'Consultando perfiles fiscales del cliente...';
        if (!clientIdInput.value) {
            profileSelect.replaceChildren(new Option('Selecciona primero un cliente...', ''));
            receiverSummary.textContent = 'No tienes un cliente asignado para facturar.';
            return;
        }
        try {
            const response = await fetch('api/facturacion.php?accion=perfiles&cliente_id=' + encodeURIComponent(clientIdInput.value), {headers: {'Accept': 'application/json'}});
            const payload = await response.json();
            if (!response.ok || !payload.ok) throw new Error(payload.error || 'No fue posible consultar los perfiles.');
            const options = [new Option('Seleccionar perfil fiscal...', '')];
            payload.datos.perfiles.forEach(profile => {
                profiles.set(String(profile.id), profile);
                const suffix = profile.completo ? '' : ' · INCOMPLETO';
                const option = new Option(profile.clave_corta + ' · ' + profile.razon_social + ' · ' + profile.rfc + suffix, profile.id);
                option.dataset.complete = profile.completo ? '1' : '0';
                options.push(option);
            });
            profileSelect.replaceChildren(...options);
            profileSelect.disabled = false;
            receiverSummary.textContent = payload.datos.perfiles.length ? 'Selecciona el perfil fiscal que se usará como receptor.' : 'Este cliente no tiene perfiles en claves_cortas.';
        } catch (error) {
            profileSelect.replaceChildren(new Option('No fue posible cargar perfiles', ''));
            receiverSummary.className = 'invoice-fiscal-summary border border-danger rounded-3 p-3 bg-danger-subtle text-danger d-flex align-items-center';
            receiverSummary.textContent = error.message;
        }
    }

    function showProfile() {
        const profile = profiles.get(profileSelect.value);
        if (!profile) {
            resetReceiverTaxRule();
            receiverSummary.className = 'invoice-fiscal-summary border rounded-3 p-3 bg-body-tertiary text-muted d-flex align-items-center';
            receiverSummary.textContent = 'Selecciona el perfil fiscal que se usará como receptor.';
            return;
        }
        const detectedPersonType = personTypeFromRfc(profile.rfc);
        const personBadge = detectedPersonType
            ? '<span class="badge badge-soft-info">Persona ' + (detectedPersonType === 'fisica' ? 'física' : 'moral') + '</span>'
            : '';
        receiverSummary.className = 'invoice-fiscal-summary border rounded-3 p-3 ' + (profile.completo ? 'border-success bg-success-subtle' : 'border-danger bg-danger-subtle');
        const title = document.createElement('div');
        title.innerHTML = '<div class="d-flex flex-wrap justify-content-between gap-2"><strong>' + escapeHtml(profile.razon_social) + '</strong><span class="d-flex gap-1">' + personBadge + '<span class="badge ' + (profile.completo ? 'badge-soft-success' : 'badge-soft-danger') + '">' + (profile.completo ? 'Perfil completo' : 'Perfil incompleto') + '</span></span></div>' +
            '<div class="mt-2"><span class="font-monospace me-3">RFC ' + escapeHtml(profile.rfc) + '</span><span class="me-3">CP ' + escapeHtml(profile.cp || '—') + '</span><span>Régimen ' + escapeHtml(profile.regimen_fiscal || '—') + '</span></div>' +
            (profile.errores.length ? '<small class="d-block text-danger mt-2">' + escapeHtml(profile.errores.join(' ')) + '</small>' : '');
        receiverSummary.replaceChildren(title);
        filterUses(profile.tipo_persona, profile.regimen_fiscal);
        applyReceiverTaxRule(profile);
    }

    function filterUses(personType, regime) {
        [...useSelect.options].forEach(option => {
            if (!option.value) return;
            let enabled = option.dataset[personType] === '1';
            if (option.value === 'CN01' && regime !== '605') enabled = false;
            option.disabled = !enabled;
        });
        if (useSelect.selectedOptions[0]?.disabled) useSelect.value = '';
    }

    function createConceptSelect() {
        const select = document.createElement('select');
        select.className = 'form-select form-select-sm item-concept';
        select.required = true;
        select.append(new Option('Seleccionar concepto...', ''));
        config.conceptos.forEach(concept => {
            const option = new Option(concept.clave_sat + ' · ' + concept.concepto + (concept.historico ? ' · Histórico' : ''), concept.id);
            option.disabled = !concept.disponible;
            select.append(option);
        });
        return select;
    }

    function addItem(initial = null, focusNewItem = false) {
        rowSequence += 1;
        const row = document.createElement('tr');
        row.dataset.row = String(rowSequence);
        row.dataset.detailId = String(initial?.detalle_id || 0);
        row.innerHTML = '<td class="ps-3"><div class="concept-select-slot"></div><textarea class="form-control form-control-sm item-description mt-1" rows="2" maxlength="1000" placeholder="Descripción del concepto"></textarea><small class="item-help text-muted"></small></td>' +
            '<td><input type="number" class="form-control form-control-sm item-quantity" min="1" step="1" inputmode="numeric" value="1"></td>' +
            '<td><input type="text" class="form-control form-control-sm item-price" inputmode="decimal" autocomplete="off" value="0"><input type="hidden" class="item-discount" value="0"></td>' +
            /* Celdas de partida reservadas para uso futuro. Al restaurarlas, quitar item-discount oculto del precio.
            '<td><input type="number" class="form-control form-control-sm item-discount" min="0" step="0.01" value="0" ' + (editing ? 'disabled title="El esquema actual no almacena descuentos por partida"' : '') + '></td>' +
            '<td class="item-subtotal invoice-money text-nowrap">$0.00</td><td class="item-tax invoice-money text-nowrap">$0.00</td><td class="item-total invoice-money fw-semibold text-nowrap">$0.00</td>' +
            */
            '<td class="pe-3"><button type="button" class="btn btn-sm btn-soft-danger item-remove" aria-label="Eliminar concepto"><i data-lucide="trash-2" class="fs-15"></i></button></td>';
        const select = createConceptSelect();
        row.querySelector('.concept-select-slot').append(select);
        itemsBody.append(row);
        emptyItems.classList.add('d-none');
        if (initial) {
            select.value = String(initial.concepto_id || '');
            row.querySelector('.item-quantity').value = initial.cantidad;
            row.querySelector('.item-price').value = formatUnitPrice(initial.precio_unitario) ?? '0';
            row.querySelector('.item-discount').value = initial.descuento || 0;
            row.querySelector('.item-description').value = initial.descripcion || '';
            conceptChanged(row, false);
        } else if (focusNewItem) {
            select.focus();
        }
        row.querySelector('.item-price').dataset.lastValid = row.querySelector('.item-price').value;
        if (window.lucide) window.lucide.createIcons();
        calculate();
    }

    function rowValues(row) {
        const concept = concepts.get(row.querySelector('.item-concept').value);
        const quantity = Number(row.querySelector('.item-quantity').value) || 0;
        const price = netUnitPrice(row);
        const discount = Number(row.querySelector('.item-discount').value) || 0;
        const subtotal = unidadesRedondeadas(quantity * price, 1e6) / 1e6;
        const base = unidadesRedondeadas(Math.max(0, subtotal - discount), 1e6) / 1e6;
        const taxRate = vatRateForConcept(concept);
        const tax = concept?.objeto_impuesto === '02' ? unidadesRedondeadas(base * (taxRate / 100), 1e6) / 1e6 : 0;
        return {concept, discount, subtotal, base, tax, total: base + tax};
    }

    function calculate() {
        let subtotal = 0, discount = 0, tax = 0, withholdingIsr = 0, withholdingVat = 0;
        const withholdingIsrRate = isCompleteInvoice() && includeWithholdingIsr.checked ? Number(withholdingIsrInput.value) || 0 : 0;
        const withholdingVatRate = isCompleteInvoice() && includeWithholdingVat.checked ? Number(withholdingVatInput.value) || 0 : 0;
        [...itemsBody.rows].forEach(row => {
            const values = rowValues(row);
            const taxableBase = values.concept?.objeto_impuesto === '02' ? values.base : 0;
            const rowWithholdingIsr = unidadesRedondeadas(taxableBase * withholdingIsrRate / 100, 1e6) / 1e6;
            const rowWithholdingVat = unidadesRedondeadas(taxableBase * withholdingVatRate / 100, 1e6) / 1e6;
            subtotal += values.subtotal;
            discount += values.discount;
            tax += values.tax;
            withholdingIsr += rowWithholdingIsr;
            withholdingVat += rowWithholdingVat;
            /* Mostrar valores por partida si se reactivan las columnas de la tabla:
            row.querySelector('.item-subtotal').textContent = money(values.subtotal);
            row.querySelector('.item-tax').textContent = money(values.tax);
            row.querySelector('.item-total').textContent = money(values.total);
            */
        });
        document.getElementById('summarySubtotal').textContent = money(subtotal);
        document.getElementById('summaryDiscount').textContent = '-' + money(discount);
        document.getElementById('summaryTax').textContent = money(tax);
        document.getElementById('summaryWithholdingIsr').textContent = '-' + money(withholdingIsr);
        document.getElementById('summaryWithholdingVat').textContent = '-' + money(withholdingVat);
        const totalCentavos = unidadesRedondeadas(subtotal, 100) - unidadesRedondeadas(discount, 100)
            + unidadesRedondeadas(tax, 100) - unidadesRedondeadas(withholdingIsr, 100) - unidadesRedondeadas(withholdingVat, 100);
        document.getElementById('summaryTotal').textContent = money(totalCentavos / 100);
        actualizarAvisoDeposito(totalCentavos);
    }

    function conceptChanged(row, resetValues = true) {
        const concept = concepts.get(row.querySelector('.item-concept').value);
        const help = row.querySelector('.item-help');
        if (!concept) {
            help.textContent = '';
            return calculate();
        }
        if (resetValues) {
            const suggestedPrice = Number(concept.precio_min) * (grossTotalSwitch.checked ? 1 + vatRateForConcept(concept) / 100 : 1);
            row.querySelector('.item-price').value = formatUnitPrice(Number(suggestedPrice.toFixed(6))) ?? '0';
            row.querySelector('.item-price').dataset.lastValid = row.querySelector('.item-price').value;
            row.querySelector('.item-description').value = concept.concepto;
        }
        if (concept.unidades_max) row.querySelector('.item-quantity').max = concept.unidades_max;
        else row.querySelector('.item-quantity').removeAttribute('max');
        const taxRate = vatRateForConcept(concept);
        help.textContent = concept.clave_unidad_medida + ' · ObjetoImp ' + concept.objeto_impuesto + ' · IVA ' + taxRate + '% · Precio sugerido ' + money(concept.precio_min) + ' antes de IVA';
        calculate();
    }

    function payload() {
        return {
            csrf: config.csrf,
            tipo_factura: isCompleteInvoice() ? 'completa' : 'sencilla',
            factura_id: editing?.id || 0,
            pago_id: config.pagoId,
            huella: editing?.huella || '',
            fecha: document.getElementById('invoiceDate').dataset.dateIso,
            cliente_id: Number(clientIdInput.value),
            perfil_id: Number(profileSelect.value),
            moneda_id: Number(currencySelect.value),
            tipo_cambio: Number(exchangeInput.value),
            metodo_pago_id: Number(paymentMethodSelect.value),
            forma_pago_id: Number(paymentFormSelect.value),
            uso_cfdi: useSelect.value,
            exportacion: isCompleteInvoice() ? exportSelect.value : '01',
            iva_modo: vatRateSelect.value || 'concepto',
            incluir_retencion_isr: isCompleteInvoice() && includeWithholdingIsr.checked,
            incluir_retencion_iva: isCompleteInvoice() && includeWithholdingVat.checked,
            retencion_isr_tasa: isCompleteInvoice() && includeWithholdingIsr.checked ? Number(withholdingIsrInput.value) || 0 : 0,
            retencion_iva_tasa: isCompleteInvoice() && includeWithholdingVat.checked ? Number(withholdingVatInput.value) || 0 : 0,
            partidas: [...itemsBody.rows].map(row => ({
                detalle_id: Number(row.dataset.detailId || 0),
                concepto_id: Number(row.querySelector('.item-concept').value),
                descripcion: row.querySelector('.item-description').value.trim(),
                cantidad: Number(row.querySelector('.item-quantity').value),
                precio_unitario: netUnitPrice(row),
                descuento: Number(row.querySelector('.item-discount').value),
            })),
        };
    }

    function editSnapshot(data = payload()) {
        const {csrf, huella, ...fields} = data;
        return JSON.stringify(fields);
    }

    function updateSaveAvailability() {
        const unavailable = validateButton.dataset.emisorCompleto !== '1' || savingEdit || stampingEdit
            || validatingInvoice || !depositoCoincide;
        if (!editing) {
            validateButton.disabled = unavailable;
            if (validatedPayload && (!depositoCoincide || editSnapshot(validatedPayload) !== editSnapshot())) {
                validatedPayload = null;
                saveInvoiceButton.disabled = true;
                savePrefacturaButton.disabled = true;
            }
            return;
        }
        if (originalEditSnapshot === null) return;
        const dirty = editSnapshot() !== originalEditSnapshot;
        validateButton.disabled = unavailable || !dirty;
        stampPendingButton.disabled = unavailable || dirty || stampResultUncertain;
        stampPendingHint.classList.toggle('d-none', !dirty);
    }

    function renderPreview(result) {
        const status = result.valido
            ? '<div class="alert alert-success"><strong>' + (result.persistido ? 'Los cambios fueron guardados en la factura pendiente.' : 'La estructura pasó las validaciones locales. No fue guardada ni timbrada.') + '</strong></div>'
            : '<div class="alert alert-danger"><strong>La estructura todavía contiene errores.</strong></div>';
        const errors = result.errores.length ? '<div class="alert alert-danger"><ul class="mb-0">' + result.errores.map(error => '<li>' + escapeHtml(error) + '</li>').join('') + '</ul></div>' : '';
        const warnings = '<div class="alert alert-warning"><ul class="mb-0">' + result.advertencias.map(warning => '<li>' + escapeHtml(warning) + '</li>').join('') + '</ul></div>';
        const receiver = {...result.receptor};
        receiver.nombre = profiles.get(String(receiver.perfil_id))?.razon_social || receiver.nombre;
        const rows = result.partidas.map(item => '<tr><td>' + item.numero + '</td><td><span class="font-monospace">' + escapeHtml(item.clave_prod_serv) + '</span><small class="d-block text-muted">' + escapeHtml(item.descripcion) + '</small></td><td>' + escapeHtml(item.clave_unidad) + '</td><td class="text-end">' + item.cantidad + '</td><td class="text-end">' + money(item.valor_unitario) + '</td><td class="text-end">' + money(item.iva) + '</td><td class="text-end fw-semibold">' + money(item.total) + '</td></tr>').join('');
        previewContent.innerHTML = status + errors + warnings +
            '<div class="row g-3 mb-4"><div class="col-md-6"><div class="border rounded-3 p-3 h-100"><small class="text-uppercase text-muted">Emisor</small><h6 class="mt-2">' + escapeHtml(result.emisor.nombre) + '</h6><div class="font-monospace">' + escapeHtml(result.emisor.rfc) + '</div><div>Régimen ' + escapeHtml(result.emisor.regimen_fiscal) + '</div></div></div>' +
            '<div class="col-md-6"><div class="border rounded-3 p-3 h-100"><small class="text-uppercase text-muted">Receptor</small><h6 class="mt-2">' + escapeHtml(receiver.nombre || 'Sin receptor válido') + '</h6><div class="font-monospace">' + escapeHtml(receiver.rfc || '—') + '</div><div>Régimen ' + escapeHtml(receiver.regimen_fiscal || '—') + ' · CP ' + escapeHtml(receiver.domicilio_fiscal || '—') + '</div></div></div></div>' +
            '<div class="table-responsive"><table class="table"><thead><tr><th>#</th><th>Concepto</th><th>Unidad</th><th class="text-end">Cantidad</th><th class="text-end">Precio</th><th class="text-end">IVA</th><th class="text-end">Total</th></tr></thead><tbody>' + rows + '</tbody></table></div>' +
            '<div class="row justify-content-end"><div class="col-md-5"><div class="border rounded-3 p-3"><div class="d-flex justify-content-between"><span>Subtotal</span><strong>' + money(result.comprobante.subtotal) + '</strong></div><div class="d-flex justify-content-between"><span>Descuento</span><strong>-' + money(result.comprobante.descuento) + '</strong></div><div class="d-flex justify-content-between"><span>IVA trasladado</span><strong>' + money(result.comprobante.iva) + '</strong></div><div class="d-flex justify-content-between"><span>ISR retenido</span><strong>-' + money(result.comprobante.retencion_isr) + '</strong></div><div class="d-flex justify-content-between"><span>IVA retenido</span><strong>-' + money(result.comprobante.retencion_iva) + '</strong></div><hr><div class="d-flex justify-content-between fs-5"><span>Total ' + escapeHtml(result.comprobante.moneda) + '</span><strong>' + money(result.comprobante.total) + '</strong></div></div></div></div>';
        if (saveInvoiceButton && !editing) saveInvoiceButton.disabled = !validatedPayload || !depositoCoincide;
        if (savePrefacturaButton && !editing) savePrefacturaButton.disabled = !validatedPayload || !depositoCoincide;
        bootstrap.Modal.getOrCreateInstance(document.getElementById('previewModal')).show();
    }

    form.addEventListener('input', updateSaveAvailability);
    form.addEventListener('change', updateSaveAvailability);
    profileSelect.addEventListener('change', showProfile);
    currencySelect.addEventListener('change', function () {
        const isMxn = selectedCode(currencySelect) === 'MXN';
        exchangeInput.readOnly = isMxn;
        if (isMxn) exchangeInput.value = '1';
        calculate();
    });
    document.getElementById('addItemButton').addEventListener('click', () => {
        addItem(null, true);
        updateSaveAvailability();
    });
    itemsBody.addEventListener('change', event => {
        const row = event.target.closest('tr');
        if (event.target.classList.contains('item-concept')) conceptChanged(row); else calculate();
    });
    itemsBody.addEventListener('input', event => {
        if (event.target.classList.contains('item-price')) updateUnitPriceInput(event.target);
        calculate();
    });
    withholdingIsrInput.addEventListener('input', calculate);
    withholdingVatInput.addEventListener('input', calculate);
    vatRateSelect.addEventListener('change', () => {
        updateVatDisplay();
        [...itemsBody.rows].forEach(row => conceptChanged(row, false));
    });
    includeWithholdingIsr.addEventListener('change', () => {
        syncWithholdingControls();
        calculate();
    });
    includeWithholdingVat.addEventListener('change', () => {
        syncWithholdingControls();
        calculate();
    });
    invoiceTypeSwitch.addEventListener('change', () => {
        const profile = profiles.get(profileSelect.value);
        if (profile) {
            applyReceiverTaxRule(profile);
            return;
        }
        applyInvoiceType();
    });
    invoiceTypeSwitch.addEventListener('change', updateSaveAvailability);
    paymentMethodSelect.addEventListener('change', () => {
        syncPaymentMethod();
        updateSaveAvailability();
    });
    paymentFormSelect.addEventListener('change', () => {
        if (!['30', '99'].includes(selectedCode(paymentFormSelect))) {
            lastImmediatePaymentForm = paymentFormSelect.value;
        }
    });
    grossTotalSwitch.addEventListener('change', () => {
        grossTotalLabel.textContent = grossTotalSwitch.checked ? 'Total' : 'Neto';
        unitPriceHeading.textContent = grossTotalSwitch.checked ? 'Precio unitario' : 'Precio unitario';
        validatedPayload = null;
        if (saveInvoiceButton) saveInvoiceButton.disabled = true;
        if (savePrefacturaButton) savePrefacturaButton.disabled = true;
        calculate();
        updateSaveAvailability();
    });
    saveInvoiceButton?.addEventListener('click', async () => {
        if (!validatedPayload || saveInvoiceButton.disabled || !depositoCoincide) return;
        previewContent.querySelectorAll('.save-invoice-feedback').forEach(element => element.remove());
        saveInvoiceButton.disabled = true;
        savePrefacturaButton.disabled = true;
        saveInvoiceButton.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Guardando y timbrando...';
        try {
            const response = await fetch('api/facturas.php?accion=guardar', {
                method: 'POST',
                headers: {'Content-Type': 'application/json', 'Accept': 'application/json'},
                body: JSON.stringify(validatedPayload),
            });
            const data = await readApiJson(response, 'guardar y timbrar la factura');
            if (!response.ok || !data.ok) {
                const error = new Error(data.error || 'No fue posible guardar la factura.');
                error.details = Array.isArray(data.errores) ? data.errores : [];
                error.saved = data.guardada === true;
                error.invoice = data.factura || null;
                error.httpStatus = response.status;
                error.stage = data.etapa || (error.saved ? 'timbrado' : 'guardado');
                error.reference = data.referencia || '';
                throw error;
            }
            const invoiceWasStamped = Boolean(data.factura.uuid);
            const xmlLabel = invoiceWasStamped ? 'Descargar XML timbrado' : 'Descargar XML sin firma';
            const pdfLabel = invoiceWasStamped ? 'Descargar PDF' : 'Descargar PDF de prueba';
            const confirmacionCreacion = await Swal.fire({
                icon: 'success',
                title: 'Factura guardada y timbrada',
                html: '<p class="mb-2">' + escapeHtml(data.mensaje) + '</p>'
                    + '<div><strong>Folio:</strong> ' + escapeHtml(data.factura.serie + '-' + data.factura.folio) + '</div>'
                    + (data.factura.uuid ? '<div class="mt-1"><strong>Folio fiscal:</strong><br><span class="font-monospace">' + escapeHtml(data.factura.uuid) + '</span></div>' : '')
                    + '<div class="mt-3"><a href="' + escapeHtml(data.factura.xml.url) + '" download>' + xmlLabel + '</a>'
                    + ' · <a href="api/factura-pdf.php?id=' + encodeURIComponent(data.factura.id) + '" download>' + pdfLabel + '</a></div>',
                confirmButtonText: 'Aceptar',
                confirmButtonColor: '#16a34a',
            });
            if (confirmacionCreacion.isConfirmed) {
                window.location.reload();
                return;
            }
            saveInvoiceButton.innerHTML = '<i data-lucide="circle-check" class="fs-17 me-1"></i>Factura guardada';
            validatedPayload = null;
            if (window.lucide) window.lucide.createIcons();
        } catch (error) {
            const receivedDetails = Array.isArray(error.details)
                ? error.details.filter(detail => typeof detail === 'string' && detail.trim() !== '')
                : [];
            let fallbackMessage = typeof error.message === 'string' && error.message.trim() !== ''
                ? error.message
                : 'Ocurrió un error desconocido durante la facturación.';
            if (error instanceof TypeError && /fetch|network|conexi[oó]n|failed/i.test(fallbackMessage)) {
                fallbackMessage = 'No fue posible conectar con el servidor. Revisa la conexión y confirma en Facturas pendientes si la factura alcanzó a guardarse antes de volver a intentarlo.';
            }
            const details = receivedDetails.length ? receivedDetails : [fallbackMessage];
            const title = error.saved ? 'La factura quedó guardada.' : 'No se pudo guardar la factura.';
            const savedInfo = error.saved && error.invoice ? '<div class="mt-2">Folio ' + escapeHtml(error.invoice.serie + '-' + error.invoice.folio) + ' · <a href="' + escapeHtml(error.invoice.xml.url) + '" download>Descargar XML sin firma</a></div>' : '';
            const diagnostics = '<hr class="my-3"><div class="small text-muted text-start">'
                + (error.stage ? '<div><strong>Etapa:</strong> ' + escapeHtml(error.stage) + '</div>' : '')
                + (error.httpStatus ? '<div><strong>Respuesta HTTP:</strong> ' + escapeHtml(error.httpStatus) + '</div>' : '')
                + (error.reference ? '<div><strong>Referencia técnica:</strong> <span class="font-monospace">' + escapeHtml(error.reference) + '</span></div>' : '')
                + '</div>';
            await Swal.fire({
                icon: error.saved ? 'warning' : 'error',
                title: title,
                html: '<ul class="text-start mb-0">' + details.map(detail => '<li>' + escapeHtml(detail) + '</li>').join('') + '</ul>' + savedInfo + diagnostics,
                confirmButtonText: 'Aceptar',
                confirmButtonColor: error.saved ? '#d97706' : '#dc2626',
            });
            saveInvoiceButton.disabled = error.saved;
            savePrefacturaButton.disabled = error.saved;
            saveInvoiceButton.innerHTML = error.saved
                ? '<i data-lucide="alert-triangle" class="fs-17 me-1"></i>Guardada sin timbrar'
                : '<i data-lucide="save" class="fs-17 me-1"></i>Guardar y timbrar factura';
            if (error.saved) validatedPayload = null;
            if (window.lucide) window.lucide.createIcons();
        }
    });
    savePrefacturaButton?.addEventListener('click', async () => {
        if (!validatedPayload || savePrefacturaButton.disabled || !depositoCoincide) return;
        let savedFactura = null;
        savePrefacturaButton.disabled = true;
        saveInvoiceButton.disabled = true;
        savePrefacturaButton.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Guardando prefactura...';
        try {
            const response = await fetch('api/facturas.php?accion=guardar_prefactura', {
                method: 'POST',
                headers: {'Content-Type': 'application/json', 'Accept': 'application/json'},
                body: JSON.stringify(validatedPayload),
            });
            const data = await readApiJson(response, 'guardar la prefactura');
            if (!response.ok || !data.ok) {
                const error = new Error(data.error || 'No fue posible guardar la prefactura.');
                error.details = Array.isArray(data.errores) ? data.errores : [];
                error.saved = data.guardada === true;
                error.invoice = data.factura || null;
                throw error;
            }
            validatedPayload = null;
            savedFactura = data.factura;
            await downloadAndShowPrefactura(data.pdf_url, data.factura.serie + '-' + data.factura.folio);
        } catch (error) {
            if (savedFactura) {
                error.saved = true;
                error.invoice = savedFactura;
            }
            const uncertainNetwork = error instanceof TypeError && /fetch|network|conexi[oó]n|failed/i.test(error.message || '');
            const fallback = uncertainNetwork
                ? 'No se pudo confirmar la respuesta del servidor. Revisa Facturas pendientes antes de volver a guardar para evitar un duplicado.'
                : (error.message || 'No fue posible guardar la prefactura.');
            const details = Array.isArray(error.details) && error.details.length ? error.details : [fallback];
            await Swal.fire({
                icon: error.saved || uncertainNetwork ? 'warning' : 'error',
                title: error.saved ? 'La prefactura quedó guardada' : (uncertainNetwork ? 'Confirma si se guardó' : 'No se pudo guardar la prefactura'),
                html: '<ul class="text-start mb-0">' + details.map(detail => '<li>' + escapeHtml(detail) + '</li>').join('') + '</ul>'
                    + (error.saved && error.invoice ? '<div class="mt-2"><a href="api/factura-pdf.php?id=' + encodeURIComponent(error.invoice.id) + '" download>Descargar PDF de la prefactura</a></div>' : ''),
                confirmButtonText: 'Aceptar',
                confirmButtonColor: '#dc2626',
            });
            if (error.saved || uncertainNetwork) {
                validatedPayload = null;
                window.location.reload();
                return;
            }
            savePrefacturaButton.disabled = false;
            saveInvoiceButton.disabled = false;
            savePrefacturaButton.innerHTML = '<i data-lucide="download" class="fs-17 me-1"></i>Guardar y descargar prefactura';
            if (window.lucide) window.lucide.createIcons();
        }
    });
    downloadEditedPrefacturaButton?.addEventListener('click', async () => {
        if (!editing || downloadEditedPrefacturaButton.disabled) return;
        downloadEditedPrefacturaButton.disabled = true;
        downloadEditedPrefacturaButton.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Descargando prefactura...';
        try {
            await downloadAndShowPrefactura('api/factura-pdf.php?id=' + encodeURIComponent(editing.id), editing.folio);
        } catch (error) {
            await Swal.fire({
                icon: 'error',
                title: 'No se pudo descargar la prefactura',
                text: error.message || 'Los cambios se guardaron, pero no fue posible obtener el PDF. Puedes descargarlo desde Prefacturas.',
                confirmButtonText: 'Aceptar',
                confirmButtonColor: '#dc2626',
            });
        } finally {
            downloadEditedPrefacturaButton.disabled = false;
            downloadEditedPrefacturaButton.innerHTML = '<i data-lucide="download" class="fs-17 me-1"></i>Guardar y descargar prefactura';
            if (window.lucide) window.lucide.createIcons();
        }
    });
    itemsBody.addEventListener('click', event => {
        const button = event.target.closest('.item-remove');
        if (!button) return;
        button.closest('tr').remove();
        emptyItems.classList.toggle('d-none', itemsBody.rows.length > 0);
        calculate();
        updateSaveAvailability();
    });
    stampPendingButton?.addEventListener('click', async () => {
        if (!editing || stampPendingButton.disabled || !depositoCoincide || editSnapshot() !== originalEditSnapshot) return;
        const folio = editing.folio || ('#' + editing.id);
        const confirmation = await Swal.fire({
            icon: 'question',
            title: 'Timbrar prefactura',
            text: '¿Deseas timbrar fiscalmente la prefactura ' + folio + '? Se enviará al PAC.',
            showCancelButton: true,
            confirmButtonText: 'Sí, timbrar',
            cancelButtonText: 'Cancelar',
            confirmButtonColor: '#16a34a',
        });
        if (!confirmation.isConfirmed || savingEdit || stampingEdit || stampResultUncertain
            || editSnapshot() !== originalEditSnapshot) {
            updateSaveAvailability();
            return;
        }
        stampingEdit = true;
        updateSaveAvailability();
        stampPendingButton.innerHTML = '<span class="spinner-border spinner-border-sm me-1" role="status" aria-label="Timbrando"></span>Timbrando...';
        try {
            const response = await fetch('api/facturas.php?accion=timbrar', {
                method: 'POST',
                credentials: 'same-origin',
                headers: {'Content-Type': 'application/json', 'Accept': 'application/json'},
                body: JSON.stringify({csrf: config.csrf, factura_id: Number(editing.id)}),
            });
            const data = await readApiJson(response, 'timbrar la prefactura');
            if (!response.ok || !data.ok) {
                const error = new Error(data.error || 'No fue posible timbrar la prefactura.');
                error.details = data.errores || [];
                throw error;
            }
            await Swal.fire({
                icon: 'success',
                title: 'Prefactura timbrada',
                text: data.mensaje + ' Folio fiscal: ' + (data.factura?.uuid || 'disponible en Facturas'),
                confirmButtonText: 'Ver facturas',
                confirmButtonColor: '#16a34a',
            });
            window.location.href = 'facturas.php';
        } catch (error) {
            const uncertain = error instanceof TypeError || error.stage === 'respuesta del servidor';
            if (uncertain) stampResultUncertain = true;
            await Swal.fire({
                icon: uncertain ? 'warning' : 'error',
                title: uncertain ? 'Resultado sin confirmar' : 'No se pudo timbrar',
                text: uncertain
                    ? 'No se pudo confirmar el resultado del timbrado. Revisa Facturas antes de volver a intentarlo para evitar un envío duplicado.'
                    : [error.message, ...(Array.isArray(error.details) ? error.details : [])].filter(Boolean).join('\n'),
                confirmButtonText: 'Aceptar',
                confirmButtonColor: uncertain ? '#d97706' : '#dc2626',
            });
        } finally {
            stampingEdit = false;
            stampPendingButton.innerHTML = '<i data-lucide="badge-check" class="fs-17 me-1"></i>Timbrar';
            updateSaveAvailability();
            if (window.lucide) window.lucide.createIcons();
        }
    });
    form.addEventListener('submit', async event => {
        event.preventDefault();
        if (validateButton.disabled || !depositoCoincide || validatingInvoice) return;
        if (editing && (savingEdit || stampingEdit || originalEditSnapshot === null || editSnapshot() === originalEditSnapshot)) return;
        messages.innerHTML = '';
        const invalidPrice = [...itemsBody.rows].map(row => row.querySelector('.item-price')).find(input =>
            !/^\d+(?:\.\d{1,6})?$/.test(input.value.replaceAll(',', ''))
        );
        if (invalidPrice) {
            showMessages(['Ingresa un precio unitario válido, sin signo y con máximo seis decimales.'], []);
            invalidPrice.focus();
            return;
        }
        savingEdit = Boolean(editing);
        validatingInvoice = !editing;
        if (editing) downloadEditedPrefacturaButton.disabled = true;
        validateButton.disabled = true;
        validateButton.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>' + (editing ? 'Guardando...' : 'Validando...');
        try {
            const invoicePayload = payload();
            const response = await fetch('api/facturacion.php?accion=' + (editing ? 'guardar' : 'validar'), {
                method: 'POST',
                headers: {'Content-Type': 'application/json', 'Accept': 'application/json'},
                body: JSON.stringify(invoicePayload),
            });
            const data = await response.json();
            if (!response.ok || !data.ok) {
                const error = new Error(data.error || 'No fue posible procesar la factura.');
                error.details = data.errores || [];
                throw error;
            }
            if (editing && data.factura?.huella) editing.huella = data.factura.huella;
            if (editing) originalEditSnapshot = editSnapshot(invoicePayload);
            if (editing) downloadEditedPrefacturaButton.disabled = false;
            validatedPayload = !editing && data.resultado.valido && depositoCoincide
                && editSnapshot(invoicePayload) === editSnapshot() ? invoicePayload : null;
            showMessages(data.resultado.errores, []);
            renderPreview(data.resultado);
        } catch (error) {
            showMessages(error.details?.length ? error.details : [error.message], []);
        } finally {
            savingEdit = false;
            validatingInvoice = false;
            updateSaveAvailability();
            validateButton.innerHTML = editing
                ? '<i data-lucide="save" class="fs-17 me-1"></i>Guardar cambios'
                : '<i data-lucide="file-check-2" class="fs-17 me-1"></i>Validar y previsualizar';
            if (window.lucide) window.lucide.createIcons();
        }
    });

    applyInvoiceType();
    if (editing) {
        await loadProfiles();
        profileSelect.value = String(editing.perfil_id || '');
        showProfile();
        restoringEditingRetentions = false;
        editing.partidas.forEach(partida => addItem(partida));
        if (!editing.partidas.length) addItem();
        originalEditSnapshot = editSnapshot();
        calculate();
        updateSaveAvailability();
    } else {
        if (clientIdInput.value) await loadProfiles();
        if (config.pagoId && profiles.size === 1) {
            const [perfilId, perfil] = profiles.entries().next().value;
            if (perfil.completo) {
                profileSelect.value = perfilId;
                showProfile();
            }
        }
        addItem();
    }
})();
</script>
HTML : '';
require 'templates/scripts.php';
?>
