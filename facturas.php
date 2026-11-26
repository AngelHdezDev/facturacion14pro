<?php
$tipoVista = ($_GET['tipo'] ?? '') === 'prefacturas' ? 'prefacturas' : 'facturas';
$mostrandoPrefacturas = $tipoVista === 'prefacturas';
$pageTitle = $mostrandoPrefacturas ? 'Prefacturas' : 'Facturas';
$pageEyebrow = $mostrandoPrefacturas ? 'Facturas / Sin timbrar' : 'Facturas / CFDI emitidos';
$activeModule = 'facturas';
$activePage = 'facturas';
require_once __DIR__ . '/api/FacturaVistaAdministrador.php';
require_once __DIR__ . '/api/Autenticacion.php';
Autenticacion::exigirPagina();
$pageAction = '<div class="d-flex flex-wrap gap-2">'
    . '<a class="btn btn-soft-secondary" href="complementos-pago.php">Complementos de pago</a>'
    . '<a class="btn btn-soft-secondary" href="movimientos-facturables.php">Facturar desde movimiento</a>'
    . (Autenticacion::puedeAdministrarClientes() ? '<a class="btn btn-soft-secondary" href="importar-factura.php">Importar XML</a>' : '')
    . '<a class="btn btn-primary" href="facturar.php"><i data-lucide="plus" class="fs-18 me-1"></i>Nueva factura</a></div>';
$_SESSION['sat_status_csrf'] ??= bin2hex(random_bytes(32));
$_SESSION['facturacion_csrf'] ??= bin2hex(random_bytes(32));
$invoiceError = '';
try {
    $invoiceData = (new FacturaVistaAdministrador(new FacturaAdministrador(Conexion::obtener())))->cargar($mostrandoPrefacturas ? 'prefacturas' : 'timbradas', $_GET);
    $invoiceRows = $invoiceData['filas'];
    $invoicePagination = $invoiceData['paginacion'];
    $invoiceSummary = $invoiceData['resumen'];
} catch (Throwable $error) {
    $invoiceRows = [];
    $invoicePagination = ['total' => 0, 'pagina' => 1, 'paginas' => 1, 'por_pagina' => 10];
    $invoiceSummary = ['total' => 0, 'importe' => 0, 'errores' => 0, 'canceladas' => 0, 'este_mes' => 0];
    $invoiceError = 'No fue posible cargar las facturas. Verifica la conexion con la base de datos.';
}
require 'templates/page-start.php';
?>
<?php if ($invoiceError !== ''): ?><div class="alert alert-danger"><i data-lucide="database-zap" class="fs-18 me-2"></i><?= htmlspecialchars($invoiceError) ?></div><?php endif; ?>
<div class="row g-3 mb-4">
<!-- <?php
$cards = [
 ['CFDI timbrados',number_format($invoiceSummary['total']),'$'.number_format($invoiceSummary['importe'], 2),'badge-check','success','Historico registrado','success'],
 ['Del mes mas reciente',number_format($invoiceSummary['este_mes']),'Comprobantes emitidos','calendar-days','primary','Actividad mensual','primary'],
 ['CFDI vigentes',number_format(max(0, $invoiceSummary['total'] - $invoiceSummary['canceladas'])),'Disponibles en el sistema','file-check-2','info','Sin cancelacion','info'],
 ['Canceladas',number_format($invoiceSummary['canceladas']),'Comprobantes cancelados','file-x-2','danger','Historico de bajas','danger'],
];
foreach ($cards as $c) { [$kpiLabel,$kpiValue,$kpiTrend,$kpiIcon,$kpiColor,$extra,$kpiTrendColor]=$c; $kpiTrend="$kpiTrend · $extra"; require 'templates/kpi-card.php'; }
?> -->
</div>
<?php $invoiceType = $mostrandoPrefacturas ? 'prefactura' : 'stamped'; $invoiceShowTypeSelector = true; require 'templates/invoice-table.php'; ?>
<script>
window.satStatusConfig = <?= json_encode([
    'endpoint' => 'api/factura-estados-sat.php',
    'csrf' => (string) $_SESSION['sat_status_csrf'],
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
window.prefacturasConfig = <?= json_encode([
    'csrf' => (string) $_SESSION['facturacion_csrf'],
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
</script>
<div class="modal fade" id="invoicePdfModal" tabindex="-1" aria-labelledby="invoicePdfModalTitle" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="invoicePdfModalTitle">Ver factura</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Cerrar"></button>
            </div>
            <div class="modal-body p-0 position-relative" style="min-height:75vh">
                <div id="invoicePdfLoader" class="position-absolute top-0 start-0 w-100 h-100 d-none align-items-center justify-content-center bg-body" style="z-index:2" role="status" aria-live="polite">
                    <div class="text-center">
                        <div class="spinner-border text-primary mb-3" aria-hidden="true"></div>
                        <p class="fw-semibold mb-1">Cargando PDF…</p>
                        <small class="text-muted">Esto puede tardar unos segundos.</small>
                    </div>
                </div>
                <iframe id="invoicePdfFrame" title="Vista previa de la factura en PDF" style="width:100%;height:75vh;border:0;background:#fff"></iframe>
            </div>
        </div>
    </div>
</div>
<?php
$pageScripts = <<<'HTML'
<script>
(() => {
    const modalElement = document.getElementById('invoicePdfModal');
    const modalTitle = document.getElementById('invoicePdfModalTitle');
    const pdfFrame = document.getElementById('invoicePdfFrame');
    const pdfLoader = document.getElementById('invoicePdfLoader');
    if (!modalElement || !modalTitle || !pdfFrame || !pdfLoader) return;

    const showLoader = () => {
        pdfLoader.classList.remove('d-none');
        pdfLoader.classList.add('d-flex');
        pdfFrame.style.visibility = 'hidden';
    };
    const hideLoader = () => {
        pdfLoader.classList.add('d-none');
        pdfLoader.classList.remove('d-flex');
        pdfFrame.style.visibility = 'visible';
    };

    const modal = bootstrap.Modal.getOrCreateInstance(modalElement);
    document.querySelectorAll('.js-view-invoice').forEach(button => {
        button.addEventListener('click', () => {
            modalTitle.textContent = (button.dataset.invoiceType === 'prefactura' ? 'Prefactura ' : 'Factura ') + (button.dataset.invoiceFolio || '');
            showLoader();
            pdfFrame.src = button.dataset.pdfUrl || 'about:blank';
            modal.show();
        });
    });
    pdfFrame.addEventListener('load', () => {
        if (pdfFrame.getAttribute('src') !== 'about:blank') hideLoader();
    });
    modalElement.addEventListener('hidden.bs.modal', () => {
        pdfFrame.src = 'about:blank';
        hideLoader();
    });
})();

(() => {
    const config = window.prefacturasConfig;
    if (!config) return;
    document.querySelectorAll('.js-stamp-invoice').forEach(button => {
        button.addEventListener('click', async () => {
            if (button.disabled) return;
            const folio = button.dataset.invoiceFolio || '';
            const confirmacion = await Swal.fire({
                icon: 'question',
                title: 'Timbrar prefactura',
                text: '¿Deseas timbrar fiscalmente la prefactura ' + folio + '? Se enviará al PAC.',
                showCancelButton: true,
                confirmButtonText: 'Sí, timbrar',
                cancelButtonText: 'Cancelar',
                confirmButtonColor: '#16a34a',
            });
            if (!confirmacion.isConfirmed) return;
            const original = button.innerHTML;
            button.disabled = true;
            button.innerHTML = '<span class="spinner-border spinner-border-sm" role="status" aria-label="Timbrando"></span>';
            try {
                const response = await fetch('api/facturas.php?accion=timbrar', {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {'Content-Type': 'application/json', 'Accept': 'application/json'},
                    body: JSON.stringify({csrf: config.csrf, factura_id: Number(button.dataset.invoiceId)}),
                });
                const data = await response.json();
                if (!response.ok || !data.ok) {
                    const details = Array.isArray(data.errores) && data.errores.length ? '\n' + data.errores.join('\n') : '';
                    throw new Error((data.error || 'No fue posible timbrar la prefactura.') + details);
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
                if (error instanceof TypeError || error instanceof SyntaxError) {
                    await Swal.fire({
                        icon: 'warning',
                        title: 'Resultado sin confirmar',
                        text: 'No se pudo confirmar el resultado del timbrado. Revisa Facturas antes de volver a intentarlo para evitar un envío duplicado.',
                        confirmButtonText: 'Entendido',
                        confirmButtonColor: '#d97706',
                    });
                    return;
                }
                await Swal.fire({
                    icon: 'error',
                    title: 'No se pudo timbrar',
                    text: error.message || 'No fue posible timbrar la prefactura.',
                    confirmButtonText: 'Aceptar',
                    confirmButtonColor: '#dc2626',
                });
                button.disabled = false;
                button.innerHTML = original;
                if (window.lucide) window.lucide.createIcons();
            }
        });
    });
})();

(() => {
    const config = window.prefacturasConfig;
    const checks = [...document.querySelectorAll('.js-prefactura-check')];
    const selectAll = document.getElementById('selectAllPrefacturas');
    const bulkButton = document.getElementById('deactivateSelectedPrefacturas');
    const countLabel = document.getElementById('selectedPrefacturasCount');
    const rowButtons = [...document.querySelectorAll('.js-deactivate-prefactura')];
    if (!config || checks.length === 0 || !bulkButton || !selectAll) return;
    let working = false;

    const updateSelection = () => {
        const selected = checks.filter(check => check.checked).length;
        bulkButton.disabled = working || selected === 0;
        countLabel.textContent = selected + (selected === 1 ? ' seleccionada' : ' seleccionadas') + ' en esta página';
        selectAll.checked = selected === checks.length;
        selectAll.indeterminate = selected > 0 && selected < checks.length;
    };
    selectAll.addEventListener('change', () => {
        checks.forEach(check => { check.checked = selectAll.checked; });
        updateSelection();
    });
    checks.forEach(check => check.addEventListener('change', updateSelection));

    async function deactivate(ids, folio = '') {
        if (working || ids.length === 0) return;
        const confirmation = await Swal.fire({
            icon: 'warning',
            title: ids.length === 1 ? 'Eliminar prefactura' : 'Eliminar prefacturas seleccionadas',
            text: ids.length === 1
                ? '¿Eliminar la prefactura ' + folio + '? Se desactivará y dejará de aparecer.'
                : '¿Eliminar las ' + ids.length + ' prefacturas seleccionadas? Se desactivarán y dejarán de aparecer.',
            showCancelButton: true,
            confirmButtonText: 'Sí, eliminar',
            cancelButtonText: 'Cancelar',
            confirmButtonColor: '#dc2626',
        });
        if (!confirmation.isConfirmed || working) return;
        working = true;
        checks.forEach(check => { check.disabled = true; });
        selectAll.disabled = true;
        rowButtons.forEach(button => { button.disabled = true; });
        updateSelection();
        try {
            const response = await fetch('api/facturas.php?accion=desactivar_prefacturas', {
                method: 'POST',
                credentials: 'same-origin',
                headers: {'Content-Type': 'application/json', 'Accept': 'application/json'},
                body: JSON.stringify({csrf: config.csrf, factura_ids: ids}),
            });
            const data = await response.json();
            if (!response.ok || !data.ok) throw new Error(data.error || 'No fue posible eliminar las prefacturas.');
            await Swal.fire({icon: 'success', title: 'Prefacturas eliminadas', text: data.mensaje, confirmButtonText: 'Aceptar'});
            window.location.reload();
        } catch (error) {
            const uncertain = error instanceof TypeError || error instanceof SyntaxError;
            await Swal.fire({
                icon: uncertain ? 'warning' : 'error',
                title: uncertain ? 'Resultado sin confirmar' : 'No se pudieron eliminar',
                text: uncertain
                    ? 'No se pudo confirmar la respuesta. Actualiza la lista para comprobar cuáles prefacturas siguen activas antes de repetir la operación.'
                    : (error.message || 'No fue posible eliminar las prefacturas.'),
                confirmButtonText: 'Aceptar',
            });
            if (uncertain) {
                window.location.reload();
                return;
            }
            working = false;
            checks.forEach(check => { check.disabled = false; });
            selectAll.disabled = false;
            rowButtons.forEach(button => { button.disabled = false; });
            updateSelection();
        }
    }

    bulkButton.addEventListener('click', () => deactivate(checks.filter(check => check.checked).map(check => Number(check.value))));
    rowButtons.forEach(button => button.addEventListener('click', () => deactivate([Number(button.dataset.invoiceId)], button.dataset.invoiceFolio || '')));
})();

(() => {
    const config = window.satStatusConfig;
    const badges = [...document.querySelectorAll('.js-invoice-status[data-invoice-id]')];
    if (!config || badges.length === 0) return;

    const invoiceIds = [...new Set(badges.map(badge => Number(badge.dataset.invoiceId)).filter(Number.isInteger))];
    badges.forEach(badge => {
        badge.dataset.localStatus = badge.textContent.trim();
        badge.innerHTML = '<span class="spinner-border spinner-border-sm" aria-hidden="true"></span><span>Consultando SAT</span>';
        badge.className = 'badge badge-soft-secondary js-invoice-status d-inline-flex align-items-center gap-1';
        badge.setAttribute('aria-label', 'Consultando estado en el SAT');
    });

    fetch(config.endpoint, {
        method: 'POST',
        credentials: 'same-origin',
        headers: {'Content-Type': 'application/json', 'Accept': 'application/json'},
        body: JSON.stringify({csrf: config.csrf, facturas: invoiceIds}),
    })
        .then(async response => {
            const data = await response.json();
            if (!response.ok || !data.ok) throw new Error(data.error || 'No fue posible consultar el SAT.');
            return data;
        })
        .then(data => {
            badges.forEach(badge => {
                const result = data.estados?.[badge.dataset.invoiceId];
                if (!result || !result.comprobado) {
                    badge.textContent = badge.dataset.localStatus || 'Sin comprobar';
                    badge.className = 'badge badge-soft-warning js-invoice-status';
                    badge.removeAttribute('aria-label');
                    badge.title = result?.error || 'No fue posible comprobar esta factura en el SAT.';
                    return;
                }
                const state = String(result.estado || 'Comprobada');
                const normalized = state.toLocaleLowerCase('es-MX');
                const color = result.cancelada ? 'danger' : (normalized.includes('vigente') ? 'success' : 'warning');
                badge.textContent = state;
                badge.className = 'badge badge-soft-' + color + ' js-invoice-status';
                badge.removeAttribute('aria-label');
                badge.title = [
                    result.codigo_estatus,
                    result.es_cancelable ? 'Cancelación: ' + result.es_cancelable : '',
                    result.estatus_cancelacion ? 'Estatus de cancelación: ' + result.estatus_cancelacion : '',
                    result.validacion_efos ? 'EFOS: ' + result.validacion_efos : '',
                    result.desde_sesion ? 'Resultado guardado en la sesión.' : 'Consultado en el SAT.',
                ].filter(Boolean).join('\n');
            });
        })
        .catch(error => {
            badges.forEach(badge => {
                badge.textContent = badge.dataset.localStatus || 'Sin comprobar';
                badge.className = 'badge badge-soft-warning js-invoice-status';
                badge.removeAttribute('aria-label');
                badge.title = error.message;
            });
        });
})();
</script>
HTML;
?>
<?php require 'templates/scripts.php'; ?>
