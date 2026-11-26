<?php

declare(strict_types=1);

require_once __DIR__ . '/api/Autenticacion.php';
require_once __DIR__ . '/api/XmlInvoiceImportService.php';
use Facturacion14\XmlInvoiceImportService;

Autenticacion::exigirPagina();
if (!Autenticacion::puedeAdministrarClientes()) {
    http_response_code(403);
    exit('Tu cuenta no tiene acceso a la carga de XML.');
}
$_SESSION['importar_factura_csrf'] ??= bin2hex(random_bytes(32));
$empresa = SesionEmpresa::empresaActual();
$vistaPrevia = null;
$urlFacturaExistente = null;
$error = '';
$guardada = filter_input(INPUT_GET, 'guardada', FILTER_VALIDATE_INT) ?: 0;
try {
    $conexion = Conexion::obtener();
    $servicio = new XmlInvoiceImportService($conexion);
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        $csrf = $_POST['csrf'] ?? null;
        if (!is_string($csrf) || !hash_equals($_SESSION['importar_factura_csrf'], $csrf)) {
            throw new RuntimeException('La sesión expiró. Recarga la página.');
        }
        if (isset($_POST['confirmar'])) {
            $carga = $_SESSION['importar_factura_xml'] ?? [];
            if (($carga['empresa'] ?? 0) !== $empresa || ($carga['vence'] ?? 0) < time()
                || !is_string($_POST['token'] ?? null) || !hash_equals($carga['token'], $_POST['token'])) {
                throw new RuntimeException('La vista previa venció o cambió la empresa activa. Vuelve a cargar el XML.');
            }
            $perfil = filter_input(INPUT_POST, 'perfil_id', FILTER_VALIDATE_INT) ?: 0;
            $bloqueo = 'importacion-cfdi-' . $carga['uuid'];
            $consulta = $conexion->prepare('SELECT GET_LOCK(:nombre, 5)');
            $consulta->execute(['nombre' => $bloqueo]);
            if ((int) $consulta->fetchColumn() !== 1) throw new RuntimeException('Este UUID ya se está importando.');
            try {
                $id = $servicio->save($carga['xml'], $empresa, $perfil, Autenticacion::usuarioActualId());
            } finally {
                $conexion->prepare('SELECT RELEASE_LOCK(:nombre)')->execute(['nombre' => $bloqueo]);
            }
            unset($_SESSION['importar_factura_xml']);
            header('Location: importar-factura.php?guardada=' . $id, true, 303);
            exit;
        }

        unset($_SESSION['importar_factura_xml']);
        $archivo = $_FILES['xml'] ?? [];
        if (($archivo['error'] ?? null) !== UPLOAD_ERR_OK || (int) $archivo['size'] > 5 * 1024 * 1024
            || !is_uploaded_file($archivo['tmp_name'])) {
            throw new RuntimeException('Selecciona un XML de hasta 5 MB.');
        }
        $xml = file_get_contents($archivo['tmp_name']);
        if ($xml === false) throw new RuntimeException('No se pudo leer el XML.');
        $vistaPrevia = $servicio->inspect($xml, $empresa);
        if ($vistaPrevia['already_imported']) {
            $consulta = $conexion->prepare('SELECT 1 FROM facturas WHERE razon = :empresa AND uuid = :uuid AND desactivado IS NULL LIMIT 1');
            $consulta->execute(['empresa' => $empresa, 'uuid' => $vistaPrevia['stamp']['uuid']]);
            if ($consulta->fetchColumn()) {
                $urlFacturaExistente = 'facturas.php?' . http_build_query(['buscar' => $vistaPrevia['stamp']['uuid']]);
            }
        } else {
            if (!$vistaPrevia['companies']) throw new RuntimeException('El RFC del emisor no corresponde a la empresa activa.');
            if (!$vistaPrevia['receivers']) throw new RuntimeException('El RFC del receptor no tiene una clave corta registrada.');
            if (in_array(0, $vistaPrevia['catalogs'], true)) throw new RuntimeException('Faltan catálogos para registrar este XML.');
            $token = bin2hex(random_bytes(24));
            $_SESSION['importar_factura_xml'] = [
                'xml' => $xml, 'empresa' => $empresa, 'uuid' => $vistaPrevia['stamp']['uuid'],
                'token' => $token, 'vence' => time() + 900,
            ];
        }
    }
} catch (Throwable $excepcion) {
    if (get_class($excepcion) === RuntimeException::class) {
        $error = $excepcion->getMessage();
    } else {
        error_log('Importación de factura: ' . $excepcion->getMessage());
        $esDefinidorInvalido = $excepcion instanceof PDOException && (int) ($excepcion->errorInfo[1] ?? 0) === 1446;
        $error = $esDefinidorInvalido
            ? 'La base de datos no pudo guardar la factura porque un disparador usa una cuenta que no existe (error 1446). Contacta al administrador de la base de datos.'
            : 'No fue posible procesar la importación.';
    }
}
$esc = static fn(mixed $valor): string => htmlspecialchars((string) $valor, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$pageTitle = 'Importar factura desde XML';
$pageEyebrow = 'Facturas / Importación';
$pageAction = '<a class="btn btn-soft-secondary" href="facturas.php">Volver a facturas</a>';
require __DIR__ . '/templates/page-start.php';
?>
<?php if ($guardada): ?><div class="alert alert-success">Factura #<?= $guardada ?> importada.</div><?php endif; ?>
<?php if ($error !== ''): ?><div class="alert alert-danger"><?= $esc($error) ?></div><?php endif; ?>
<div class="row g-3 align-items-start">
    <div class="col-12 col-xl-4">
        <section class="card" aria-labelledby="titulo-carga-xml">
            <div class="card-body p-4">
                <div class="d-flex align-items-center gap-3 mb-4">
                    <span class="erp-avatar bg-primary-subtle text-primary flex-shrink-0" aria-hidden="true"><i data-lucide="file-code" class="fs-18"></i></span>
                    <div>
                        <h5 class="mb-1" id="titulo-carga-xml">Seleccionar XML</h5>
                        <small class="text-muted" id="ayuda-carga-xml">CFDI timbrado de hasta 5 MB.</small>
                    </div>
                </div>
                <form method="post" enctype="multipart/form-data">
                    <input type="hidden" name="csrf" value="<?= $esc($_SESSION['importar_factura_csrf']) ?>">
                    <label class="visually-hidden" for="factura-xml">Archivo XML del CFDI</label>
                    <input class="form-control mb-3" id="factura-xml" name="xml" type="file" accept=".xml,application/xml,text/xml" aria-describedby="ayuda-carga-xml" required>
                    <button class="btn btn-primary w-100" type="submit"><i data-lucide="search" class="fs-16 me-1" aria-hidden="true"></i>Revisar XML</button>
                </form>
            </div>
        </section>
    </div>
    <?php if ($vistaPrevia && $error === ''):
        $duplicada = $vistaPrevia['already_imported'];
        $folio = trim($vistaPrevia['series'] . '-' . $vistaPrevia['folio'], '-');
    ?>
        <div class="col-12 col-xl-8">
            <section class="card" aria-labelledby="titulo-vista-xml">
                <div class="card-body p-4">
                    <div class="d-flex flex-wrap align-items-center justify-content-between gap-3 mb-4">
                        <div>
                            <h5 class="mb-1" id="titulo-vista-xml">Resumen del CFDI</h5>
                            <?php if ($folio !== ''): ?><span class="text-muted">Folio <?= $esc($folio) ?></span><?php endif; ?>
                        </div>
                        <div class="text-xl-end">
                            <small class="text-muted d-block">Total</small>
                            <strong class="fs-22 text-primary"><?= $esc($vistaPrevia['currency']) ?> <?= number_format($vistaPrevia['total'], 2) ?></strong>
                        </div>
                    </div>
                    <?php if ($duplicada): ?>
                        <div class="alert alert-warning d-flex flex-wrap align-items-center justify-content-between gap-2 mb-4" role="status">
                            <span><i data-lucide="circle-alert" class="fs-16 me-1" aria-hidden="true"></i><strong>Factura ya registrada.</strong> El UUID ya existe en el sistema.</span>
                            <?php if ($urlFacturaExistente): ?><a class="btn btn-sm btn-soft-secondary" href="<?= $esc($urlFacturaExistente) ?>">Ver en Facturas</a><?php endif; ?>
                        </div>
                    <?php endif; ?>
                    <div class="row g-2 mb-3">
                        <?php foreach (['issuer' => 'Emisor', 'receiver' => 'Receptor'] as $campo => $etiqueta): ?>
                            <div class="col-md-6">
                                <div class="rounded-3 border bg-body-tertiary p-3 h-100">
                                    <small class="text-muted d-block mb-1"><?= $etiqueta ?></small>
                                    <strong class="d-block text-break"><?= $esc($vistaPrevia[$campo]['name']) ?></strong>
                                    <span class="font-monospace"><?= $esc($vistaPrevia[$campo]['rfc']) ?></span>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <dl class="d-flex flex-wrap gap-3 gap-md-4 mb-0">
                        <div class="mw-100"><dt class="text-muted fw-normal">UUID</dt><dd class="font-monospace text-break mb-0"><?= $esc($vistaPrevia['stamp']['uuid']) ?></dd></div>
                        <div><dt class="text-muted fw-normal">Conceptos</dt><dd class="fw-semibold mb-0"><?= count($vistaPrevia['concepts']) ?></dd></div>
                    </dl>
                </div>
                <?php if (!$duplicada): ?>
                    <form method="post" class="card-body border-top px-4 py-3">
                        <input type="hidden" name="csrf" value="<?= $esc($_SESSION['importar_factura_csrf']) ?>">
                        <input type="hidden" name="token" value="<?= $esc($token) ?>">
                        <div class="row g-3 align-items-end">
                            <div class="col-md">
                                <label class="form-label" for="perfil-xml">Clave corta receptora</label>
                                <select class="form-select" id="perfil-xml" name="perfil_id" required>
                                    <?php foreach ($vistaPrevia['receivers'] as $perfil): ?>
                                        <option value="<?= (int) $perfil['id'] ?>"><?= $esc($perfil['clave_corta'] . ' · ' . $perfil['razon_social'] . ' · ' . $perfil['cliente']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-12 col-md-auto d-grid">
                                <button class="btn btn-primary" name="confirmar" value="1" type="submit"><i data-lucide="file-check-2" class="fs-16 me-1" aria-hidden="true"></i>Importar factura</button>
                            </div>
                        </div>
                    </form>
                <?php endif; ?>
            </section>
        </div>
    <?php endif; ?>
</div>
<?php require __DIR__ . '/templates/scripts.php'; ?>
