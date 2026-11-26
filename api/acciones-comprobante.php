<?php

declare(strict_types=1);

require_once __DIR__ . '/Autenticacion.php';
Autenticacion::exigirApi();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');

try {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        http_response_code(405);
        throw new RuntimeException('Método no permitido.');
    }
    $csrf = $_POST['csrf'] ?? null;
    if (!is_string($csrf) || !isset($_SESSION['acciones_comprobante_csrf'])
        || !hash_equals($_SESSION['acciones_comprobante_csrf'], $csrf)) {
        http_response_code(403);
        throw new RuntimeException('La sesión expiró. Recarga la página.');
    }
    $id = filter_input(INPUT_POST, 'id', FILTER_VALIDATE_INT) ?: 0;
    $tipo = $_POST['tipo'] ?? '';
    $accion = $_POST['accion'] ?? '';
    $empresa = SesionEmpresa::empresaActual();
    $usuario = Autenticacion::usuarioActualId();
    if ($id <= 0 || !in_array($tipo, ['factura', 'complemento'], true)) {
        throw new RuntimeException('El comprobante no es válido.');
    }
    if ($accion === 'enviar') {
        require_once __DIR__ . '/CorreoComprobanteServicio.php';
        $correo = $_POST['correo'] ?? '';
        if (!is_string($correo)) throw new RuntimeException('El correo electrónico no es válido.');
        $mensaje = (new CorreoComprobanteServicio(Conexion::obtener(), dirname(__DIR__)))->enviar(
            $tipo, $id, $empresa, $usuario, false, trim($correo) === '' ? null : $correo
        );
    } elseif ($tipo === 'complemento' && $accion === 'eliminar') {
        require_once __DIR__ . '/ComplementoPendienteServicio.php';
        (new ComplementoPendienteServicio(Conexion::obtener()))->eliminar($id, $empresa, $usuario);
        $mensaje = 'Complemento pendiente eliminado.';
    } else {
        throw new RuntimeException('Acción no disponible.');
    }
    echo json_encode(['ok' => true, 'mensaje' => $mensaje], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    $controlado = get_class($error) === RuntimeException::class;
    if (!$controlado) error_log('Acción de comprobante: ' . $error->getMessage());
    if (http_response_code() < 400) http_response_code($controlado ? 422 : 500);
    echo json_encode(['ok' => false, 'mensaje' => $controlado ? $error->getMessage() : 'No se pudo completar la acción.'], JSON_UNESCAPED_UNICODE);
}
