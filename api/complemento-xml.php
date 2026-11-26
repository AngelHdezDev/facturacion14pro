<?php

declare(strict_types=1);

require_once __DIR__ . '/Autenticacion.php';
require_once __DIR__ . '/ComplementoDocumentoServicio.php';
require_once __DIR__ . '/ComplementoMovimientoAcceso.php';

Autenticacion::exigirApi();

try {
    $relacionId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT) ?: 0;
    $conexion = Conexion::obtener();
    $pagoId = filter_input(INPUT_GET, 'pago_id', FILTER_VALIDATE_INT) ?: 0;
    $empresa = ComplementoMovimientoAcceso::empresaDocumento($conexion, $relacionId, $pagoId,
        Autenticacion::usuarioActualId(), SesionEmpresa::empresaActual());
    if (($_GET['pendiente'] ?? '') === '1') {
        require_once __DIR__ . '/ComplementoPagoTimbradoServicio.php';
        $xmlPendiente = (new ComplementoPagoTimbradoServicio($conexion, dirname(__DIR__)))
            ->vistaXmlPendiente($relacionId, $empresa, Autenticacion::usuarioActualId());
        $resultado = ['contenido' => $xmlPendiente, 'firmado' => false];
        $nombreBase = 'complemento-' . $relacionId;
    } else {
        $servicio = new ComplementoDocumentoServicio($conexion, dirname(__DIR__));
        $complemento = $servicio->obtener($relacionId, $empresa);
        $resultado = $servicio->obtenerXmlParaVista($complemento);
        $nombreBase = $servicio->nombreBase($complemento);
    }
    if ($resultado === null) {
        throw new RuntimeException('No se encontró el XML del complemento en las rutas configuradas.');
    }

    $xml = $resultado['contenido'];
    $mensaje = $resultado['firmado'] ? '' : "XML SIN FIRMA (solo vista de prueba; no es un comprobante timbrado)\n\n";
    $contenido = $mensaje . $xml;
    header('Content-Type: text/plain; charset=utf-8');
    header('Content-Disposition: inline; filename="' . $nombreBase . ($resultado['firmado'] ? '.xml' : '-sin-firma.txt') . '"');
    header('Content-Length: ' . strlen($contenido));
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
    echo $contenido;
} catch (Throwable $error) {
    error_log('Error al consultar XML de complemento: ' . $error->getMessage());
    http_response_code($error instanceof RuntimeException ? 404 : 500);
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
    echo $error instanceof RuntimeException
        ? 'No se encontró un XML accesible para este complemento en las rutas configuradas.'
        : 'No fue posible consultar el XML del complemento.';
}
