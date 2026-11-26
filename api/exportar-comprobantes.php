<?php

declare(strict_types=1);

require_once __DIR__ . '/Autenticacion.php';
require_once __DIR__ . '/ComplementoPagoConsulta.php';
require_once __DIR__ . '/ComplementoTratamientoFiscal.php';
require_once __DIR__ . '/XlsxExportService.php';

Autenticacion::exigirApi();
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');

try {
    $tipo = $_GET['documento'] ?? '';
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET' || !in_array($tipo, ['facturas', 'prefacturas', 'complementos'], true)) {
        http_response_code(400);
        exit('Solicitud de exportación inválida.');
    }
    $buscar = is_string($_GET['buscar'] ?? null) ? trim($_GET['buscar']) : '';
    $desde = FacturaAdministrador::fechaValida($_GET['desde'] ?? '');
    $hasta = FacturaAdministrador::fechaValida($_GET['hasta'] ?? '');
    $empresa = SesionEmpresa::empresaActual();
    $conexion = Conexion::obtener();
    if ($tipo === 'complementos') {
        $filas = (new ComplementoPagoConsulta($conexion, $empresa))->listar($buscar, $desde, $hasta, 1, 25, true)['filas'];
        $titulo = 'Complementos de pago';
        $columnas = ['ID', 'Folio', 'UUID', 'Cliente', 'Fecha de pago', 'Importe', 'Facturas relacionadas', 'Tratamiento fiscal', 'Estado'];
        $datos = array_map(static fn(array $fila): array => [
            (int) $fila['id'], trim($fila['serie_complemento'] . '-' . $fila['folio_complemento'], '-'),
            (string) $fila['uuid'], $fila['cliente'], (string) $fila['fecha_pago'], (float) $fila['total_factura'],
            (int) $fila['facturas_count'], ComplementoTratamientoFiscal::nombre((string) $fila['cadena']), (string) $fila['status'],
        ], $filas);
    } else {
        $timbradas = $tipo === 'facturas';
        $filas = (new FacturaAdministrador($conexion, $empresa))->listar(
            $timbradas ? 'timbradas' : 'pendientes', 1, 10, $buscar,
            FacturaAdministrador::fechaValida($_GET['fecha'] ?? ''), $desde, $hasta, true
        )['registros'];
        $titulo = $timbradas ? 'Facturas' : 'Prefacturas';
        $columnas = ['ID', 'Folio', 'UUID', 'Cliente', 'RFC', 'Fecha', 'Importe', 'Moneda', 'Estado'];
        $datos = array_map(static fn(array $fila): array => [
            (int) $fila['id'], trim($fila['serie'] . '-' . $fila['folio'], '-'), (string) $fila['uuid'],
            $fila['cliente'], $fila['rfc'], (string) $fila['fecha'], (float) $fila['total'],
            $fila['moneda'], (int) $fila['cancelado'] ? 'Cancelada' : (string) $fila['status'],
        ], $filas);
    }
    $contenido = (new XlsxExportService())->create($titulo, $columnas, $datos);
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $tipo . '-' . date('Y-m-d') . '.xlsx"');
    header('Content-Length: ' . strlen($contenido));
    echo $contenido;
} catch (Throwable $error) {
    error_log('Error al exportar comprobantes: ' . $error->getMessage());
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'No fue posible exportar los comprobantes.';
}
