<?php

declare(strict_types=1);

require_once __DIR__ . '/FacturaAdministrador.php';
require_once __DIR__ . '/FacturaCreacionAdministrador.php';
require_once __DIR__ . '/FacturaPendienteAdministrador.php';
require_once __DIR__ . '/CfdiTimbradoServicio.php';
require_once __DIR__ . '/CorreoComprobanteServicio.php';
require_once __DIR__ . '/FacturaDocumentoLocalizador.php';
require_once __DIR__ . '/Autenticacion.php';
Autenticacion::exigirApi();

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

/** Registra el detalle técnico sin exponerlo al navegador y devuelve una referencia rastreable. */
function registrarErrorFactura(Throwable $error, string $etapa): string
{
    $referencia = 'FAC-' . strtoupper(substr(hash(
        'sha256',
        microtime(true) . '|' . $etapa . '|' . $error->getMessage() . '|' . $error->getLine()
    ), 0, 10));
    error_log(sprintf(
        '[%s] Error en %s (%s): %s en %s:%d',
        $referencia,
        $etapa,
        $error::class,
        $error->getMessage(),
        $error->getFile(),
        $error->getLine()
    ));
    return $referencia;
}

/** Devuelve el diagnóstico de MySQL sin incluir consultas completas ni valores extensos sensibles. */
function detalleSeguroBaseDatos(PDOException $error): string
{
    $estadoSql = trim((string) ($error->errorInfo[0] ?? $error->getCode() ?: 'desconocido'));
    $codigo = trim((string) ($error->errorInfo[1] ?? 'desconocido'));
    $mensaje = trim((string) ($error->errorInfo[2] ?? $error->getMessage()));
    $mensaje = preg_replace('/[\r\n\t]+/', ' ', $mensaje) ?: 'MySQL no proporcionó detalles.';
    $mensaje = preg_replace('/[A-Za-z0-9+\/=]{80,}/', '[valor extenso oculto]', $mensaje) ?: $mensaje;
    $mensaje = function_exists('mb_substr')
        ? mb_substr($mensaje, 0, 350, 'UTF-8')
        : substr($mensaje, 0, 350);
    return 'MySQL ' . $codigo . ' · SQLSTATE ' . $estadoSql . ': ' . $mensaje;
}

try {
    SesionEmpresa::iniciar();
    $conexion = Conexion::obtener();

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && ($_GET['accion'] ?? '') === 'descargar_xml') {
        $facturaId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT) ?: 0;
        $tipoXml = strtolower(trim((string) ($_GET['tipo'] ?? 'sin_firma')));
        $timbrado = $tipoXml === 'timbrado';
        $consulta = $conexion->prepare(
            'SELECT f.uuid, f.xml_firmado, f.token, f.serie, f.folio, e.razon AS empresa_nombre
             FROM facturas f
             INNER JOIN empresas e ON e.id = f.razon
             WHERE f.id = :factura AND f.razon = :empresa LIMIT 1'
        );
        $consulta->execute([':factura' => $facturaId, ':empresa' => SesionEmpresa::empresaActual()]);
        $facturaXml = $consulta->fetch(PDO::FETCH_ASSOC);
        $ruta = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'xml' . DIRECTORY_SEPARATOR . 'sinfirma'
            . DIRECTORY_SEPARATOR . 'XML-factura-' . $facturaId . '.xml';
        $contenidoXml = $timbrado && is_array($facturaXml)
            ? (new FacturaDocumentoLocalizador(dirname(__DIR__)))->obtenerXml($facturaId, $facturaXml)
            : (is_file($ruta) ? file_get_contents($ruta) : false);
        if ($facturaId <= 0 || !is_array($facturaXml)
            || ($timbrado && trim((string) ($facturaXml['uuid'] ?? '')) === '')
            || !is_string($contenidoXml) || trim($contenidoXml) === '') {
            http_response_code(404);
            echo json_encode(['ok' => false, 'error' => 'El XML solicitado no existe.'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            exit;
        }
        header('Content-Type: application/xml; charset=utf-8');
        $empresaNombre = strtr(trim((string) ($facturaXml['empresa_nombre'] ?? 'Empresa')), [
            'Á' => 'A', 'À' => 'A', 'Ä' => 'A', 'Â' => 'A', 'Ã' => 'A',
            'É' => 'E', 'È' => 'E', 'Ë' => 'E', 'Ê' => 'E',
            'Í' => 'I', 'Ì' => 'I', 'Ï' => 'I', 'Î' => 'I',
            'Ó' => 'O', 'Ò' => 'O', 'Ö' => 'O', 'Ô' => 'O', 'Õ' => 'O',
            'Ú' => 'U', 'Ù' => 'U', 'Ü' => 'U', 'Û' => 'U', 'Ñ' => 'N',
            'á' => 'a', 'à' => 'a', 'ä' => 'a', 'â' => 'a', 'ã' => 'a',
            'é' => 'e', 'è' => 'e', 'ë' => 'e', 'ê' => 'e',
            'í' => 'i', 'ì' => 'i', 'ï' => 'i', 'î' => 'i',
            'ó' => 'o', 'ò' => 'o', 'ö' => 'o', 'ô' => 'o', 'õ' => 'o',
            'ú' => 'u', 'ù' => 'u', 'ü' => 'u', 'û' => 'u', 'ñ' => 'n',
        ]);
        $empresaAscii = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $empresaNombre);
        $empresaAscii = is_string($empresaAscii) ? $empresaAscii : $empresaNombre;
        $empresaSegura = trim((string) preg_replace('/[^A-Za-z0-9]+/', '-', $empresaAscii), '-');
        $identificador = $timbrado && trim((string) ($facturaXml['uuid'] ?? '')) !== ''
            ? trim((string) $facturaXml['uuid'])
            : (string) $facturaId;
        $identificador = preg_replace('/[^A-Za-z0-9-]/', '', $identificador) ?: (string) $facturaId;
        $archivoDescarga = ($empresaSegura !== '' ? substr($empresaSegura, 0, 80) : 'Empresa') . '-' . $identificador . '.xml';
        header('Content-Disposition: attachment; filename="' . $archivoDescarga . '"');
        header('Content-Length: ' . strlen($contenidoXml));
        echo $contenidoXml;
        exit;
    }

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        $accion = strtolower(trim((string) ($_GET['accion'] ?? '')));
        if (!in_array($accion, ['guardar', 'guardar_prefactura', 'timbrar', 'desactivar_prefacturas'], true)) {
            http_response_code(405);
            echo json_encode(['ok' => false, 'error' => 'La operación solicitada no existe.'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            exit;
        }

        $contenido = file_get_contents('php://input');
        $datos = json_decode($contenido ?: '{}', true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($datos)) {
            throw new RuntimeException('La solicitud no tiene un formato válido.');
        }

        $tokenCsrf = (string) ($datos['csrf'] ?? '');
        if (!isset($_SESSION['facturacion_csrf']) || !hash_equals((string) $_SESSION['facturacion_csrf'], $tokenCsrf)) {
            http_response_code(419);
            echo json_encode(['ok' => false, 'error' => 'La sesión del formulario expiró. Recarga la página.'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            exit;
        }
        $usuarioId = isset($_SESSION['usuario_id']) && (int) $_SESSION['usuario_id'] > 0
            ? (int) $_SESSION['usuario_id']
            : null;

        if ($accion === 'desactivar_prefacturas') {
            if (!isset($datos['factura_ids']) || !is_array($datos['factura_ids'])) {
                throw new RuntimeException('Selecciona las prefacturas que deseas desactivar.');
            }
            $cantidad = (new FacturaAdministrador($conexion))->desactivarPrefacturas($datos['factura_ids']);
            echo json_encode([
                'ok' => true,
                'mensaje' => $cantidad === 1 ? 'La prefactura fue desactivada.' : "Se desactivaron {$cantidad} prefacturas.",
                'desactivadas' => $cantidad,
            ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            exit;
        }

        if ($accion === 'timbrar') {
            $facturaId = max(0, (int) ($datos['factura_id'] ?? 0));
            try {
                // Se regenera antes de cada intento para usar la hora fiscal local actual
                // y evitar enviar al PAC un XML antiguo o creado con otra zona horaria.
                (new FacturaPendienteAdministrador($conexion))->generarXml($facturaId);
                $timbrado = (new CfdiTimbradoServicio(
                    $conexion,
                    dirname(__DIR__) . DIRECTORY_SEPARATOR . 'xml' . DIRECTORY_SEPARATOR . 'sinfirma',
                    dirname(__DIR__) . DIRECTORY_SEPARATOR . 'xml' . DIRECTORY_SEPARATOR . 'firmados'
                ))->timbrar($facturaId, SesionEmpresa::empresaActual(), $usuarioId);
                echo json_encode([
                    'ok' => true,
                    'mensaje' => trim('La factura fue timbrada correctamente. ' .
                        (new CorreoComprobanteServicio($conexion, dirname(__DIR__)))->enviarAlTimbrar(
                            'factura', $facturaId, SesionEmpresa::empresaActual(), $usuarioId, $timbrado['ambiente']
                        )),
                    'factura' => [
                        'id' => $facturaId,
                        'uuid' => $timbrado['uuid'],
                        'fecha_timbrado' => $timbrado['fecha_timbrado'],
                        'ambiente' => $timbrado['ambiente'],
                        'xml' => $timbrado['xml'],
                    ],
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            } catch (CfdiTimbradoException | FacturaPendienteValidacionException $error) {
                http_response_code(502);
                echo json_encode([
                    'ok' => false,
                    'error' => $error->getMessage(),
                    'errores' => $error instanceof FacturaPendienteValidacionException ? $error->errores : [],
                    'etapa' => 'timbrado',
                ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            }
            exit;
        }
        $factura = (new FacturaCreacionAdministrador($conexion))->guardarFactura($datos);
        if ($accion === 'guardar_prefactura') {
            $_SESSION['facturacion_csrf'] = bin2hex(random_bytes(32));
            echo json_encode([
                'ok' => true,
                'mensaje' => 'La prefactura se guardó como pendiente, sin enviarse a timbrar.',
                'factura' => $factura,
                'pdf_url' => 'api/factura-pdf.php?id=' . (int) $factura['id'],
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            exit;
        }
        $servicioTimbrado = new CfdiTimbradoServicio(
            $conexion,
            dirname(__DIR__) . DIRECTORY_SEPARATOR . 'xml' . DIRECTORY_SEPARATOR . 'sinfirma',
            dirname(__DIR__) . DIRECTORY_SEPARATOR . 'xml' . DIRECTORY_SEPARATOR . 'firmados'
        );
        try {
            $timbrado = $servicioTimbrado->timbrar(
                (int) $factura['id'],
                SesionEmpresa::empresaActual(),
                $usuarioId
            );
        } catch (CfdiTimbradoException $error) {
            $_SESSION['facturacion_csrf'] = bin2hex(random_bytes(32));
            http_response_code(502);
            echo json_encode([
                'ok' => false,
                'guardada' => true,
                'error' => 'La factura se guardó, pero no pudo timbrarse: ' . $error->getMessage(),
                'factura' => $factura,
                'etapa' => 'timbrado',
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            exit;
        } catch (Throwable $error) {
            $referencia = registrarErrorFactura($error, 'registro del timbrado de la factura ' . (int) $factura['id']);
            $_SESSION['facturacion_csrf'] = bin2hex(random_bytes(32));
            http_response_code(500);
            echo json_encode([
                'ok' => false,
                'guardada' => true,
                'error' => 'La factura se guardó, pero falló el registro local del timbrado. Proporciona la referencia ' . $referencia . ' al soporte técnico.',
                'factura' => $factura,
                'etapa' => 'registro del timbrado',
                'referencia' => $referencia,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            exit;
        }
        $factura['xml_sin_firma'] = $factura['xml'];
        $factura['xml'] = $timbrado['xml'];
        $factura['uuid'] = $timbrado['uuid'];
        $factura['fecha_timbrado'] = $timbrado['fecha_timbrado'];
        $factura['ambiente'] = $timbrado['ambiente'];
        $_SESSION['facturacion_csrf'] = bin2hex(random_bytes(32));
        echo json_encode([
            'ok' => true,
            'mensaje' => trim('La factura fue guardada y timbrada correctamente. ' .
                (new CorreoComprobanteServicio($conexion, dirname(__DIR__)))->enviarAlTimbrar(
                    'factura', (int) $factura['id'], SesionEmpresa::empresaActual(), $usuarioId, $timbrado['ambiente']
                )),
            'factura' => $factura,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        exit;
    }

    $administrador = new FacturaAdministrador($conexion);
    $tipo = ($_GET['tipo'] ?? 'pendientes') === 'timbradas' ? 'timbradas' : 'pendientes';
    $resultado = $administrador->listar(
        $tipo,
        filter_input(INPUT_GET, 'pagina', FILTER_VALIDATE_INT) ?: 1,
        filter_input(INPUT_GET, 'por_pagina', FILTER_VALIDATE_INT) ?: 10,
        (string) ($_GET['buscar'] ?? ''),
        (string) ($_GET['fecha'] ?? '')
    );

    echo json_encode([
        'ok' => true,
        'empresa' => SesionEmpresa::empresaActual(),
        'tipo' => $tipo,
        'resumen' => $administrador->obtenerResumen($tipo),
        'datos' => $resultado,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
} catch (JsonException $error) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'El contenido JSON no es válido.'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
} catch (FacturaCreacionValidacionException $error) {
    http_response_code(422);
    echo json_encode(['ok' => false, 'error' => $error->getMessage(), 'errores' => $error->errores], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
} catch (CfdiXmlGeneracionException $error) {
    $referencia = registrarErrorFactura($error, 'generación del XML');
    http_response_code(500);
    echo json_encode([
        'ok' => false,
        'error' => 'No fue posible generar el XML: ' . $error->getMessage(),
        'etapa' => 'generación del XML',
        'referencia' => $referencia,
    ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
} catch (PDOException $error) {
    $referencia = registrarErrorFactura($error, 'base de datos');
    $detalle = detalleSeguroBaseDatos($error);
    http_response_code(500);
    echo json_encode([
        'ok' => false,
        'error' => 'La base de datos rechazó la operación. No vuelvas a crear la factura hasta verificar si quedó registrada. Referencia: ' . $referencia . '.',
        'errores' => [$detalle],
        'etapa' => 'base de datos',
        'referencia' => $referencia,
    ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
} catch (RuntimeException $error) {
    http_response_code(422);
    echo json_encode(['ok' => false, 'error' => $error->getMessage(), 'etapa' => 'validación'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    $referencia = registrarErrorFactura($error, 'proceso de facturación');
    http_response_code(500);
    echo json_encode([
        'ok' => false,
        'error' => 'Ocurrió un error interno durante la facturación. Referencia: ' . $referencia . '.',
        'etapa' => 'proceso de facturación',
        'referencia' => $referencia,
    ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
}
