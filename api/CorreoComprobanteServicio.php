<?php

declare(strict_types=1);

require_once __DIR__ . '/Conexion.php';

final class CorreoComprobanteServicio
{
    public function __construct(private readonly PDO $conexion, private readonly string $raiz)
    {
    }

    public function enviar(string $tipo, int $id, int $empresa, int $usuario, bool $automatico = false, ?string $correoAlternativo = null): string
    {
        $clave = trim(Conexion::variableEntorno('MANDRILL_API_KEY'));
        $remitente = trim(Conexion::variableEntorno('CFDI_CORREO_REMITENTE'));
        if ($clave === '') {
            throw new RuntimeException('Falta configurar MANDRILL_API_KEY para el envío por correo.');
        }
        if (!filter_var($remitente, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('Configura un correo válido en CFDI_CORREO_REMITENTE para poder enviar.');
        }
        if (!in_array($tipo, ['factura', 'complemento'], true) || $id <= 0) {
            throw new RuntimeException('El comprobante solicitado no es válido.');
        }
        $complemento = $tipo === 'complemento';
        $tabla = $complemento ? 'facturas_complementos' : 'facturas';
        $columnaTotal = $complemento ? 'd.total_factura' : 'd.total_iva';
        $consulta = $this->conexion->prepare(
            "SELECT d.id, d.uuid, d.serie, d.folio, d.token, d.xml_firmado, d.enviado,
                    d.nombre AS cliente_id, {$columnaTotal} AS total, e.razon AS empresa_nombre, e.rfc AS empresa_rfc,
                    c.correo2, c.correo2_2_f, c.correo2_3_f
             FROM {$tabla} d
             INNER JOIN empresas e ON e.id = d.razon
             INNER JOIN clientes c ON c.id = d.nombre
             INNER JOIN usuarios u ON u.id = :usuario AND u.cliente = c.id
             WHERE d.id = :id AND d.razon = :empresa AND TRIM(COALESCE(d.uuid, '')) <> ''"
        );
        $consulta->execute(['id' => $id, 'empresa' => $empresa, 'usuario' => $usuario]);
        $documento = $consulta->fetch(PDO::FETCH_ASSOC);
        if (!$documento) throw new RuntimeException('No se encontró un comprobante timbrado para tu cliente y empresa activa.');
        if ($automatico && strtolower(trim((string) $documento['enviado'])) === 'si') return '';
        $destino = strtolower(trim($correoAlternativo ?? (string) $documento['correo2']));
        if (!filter_var($destino, FILTER_VALIDATE_EMAIL)) {
            if ($correoAlternativo !== null) throw new RuntimeException('Captura un correo electrónico válido.');
            return 'El cliente no tiene un correo de facturación válido en correo2.';
        }
        if (strlen($destino) > 100) throw new RuntimeException('El correo de destino excede el máximo de 100 caracteres.');

        $destinatarios = [$destino => ['email' => $destino, 'type' => 'to']];
        if ($correoAlternativo === null) {
            foreach (['correo2_2_f', 'correo2_3_f'] as $campo) {
                $correo = strtolower(trim((string) $documento[$campo]));
                if (filter_var($correo, FILTER_VALIDATE_EMAIL) && !isset($destinatarios[$correo])) {
                    $destinatarios[$correo] = ['email' => $correo, 'type' => 'bcc'];
                }
            }
        }
        $idAuditoria = $complemento ? -$id : $id;
        $bloqueo = 'correo-cfdi-' . $idAuditoria;
        $consulta = $this->conexion->prepare('SELECT GET_LOCK(:nombre, 0)');
        $consulta->execute(['nombre' => $bloqueo]);
        if ((int) $consulta->fetchColumn() !== 1) throw new RuntimeException('Ya hay un envío en proceso para este comprobante.');
        try {
            $consulta = $this->conexion->prepare(
                'SELECT 1 FROM facturas_correo WHERE id_factura = :id AND LOWER(correo_destino) = :correo
                  AND fecha_inserta >= DATE_SUB(NOW(), INTERVAL 30 SECOND) LIMIT 1'
            );
            $consulta->execute(['id' => $idAuditoria, 'correo' => $destino]);
            if ($consulta->fetchColumn()) throw new RuntimeException('Espera 30 segundos antes de repetir el envío.');

            [$xml, $pdf] = $this->documentos($complemento, $documento, $empresa);
            if (!$xml || !$pdf || !str_starts_with($pdf, '%PDF-')) {
                throw new RuntimeException('Se requieren el XML timbrado y el PDF para enviar el comprobante.');
            }
            $nombre = $complemento ? 'Complemento de pago' : 'Factura';
            $folio = trim($documento['serie'] . '-' . ($documento['folio'] ?: $id), '-');
            $asunto = $nombre . ' ' . $folio . ' - ' . $documento['empresa_nombre'];
            $archivo = $tipo . '-' . preg_replace('/[^a-zA-Z0-9-]/', '-', $folio);
            $mensaje = [
                'from_email' => $remitente, 'from_name' => $documento['empresa_nombre'],
                'to' => array_values($destinatarios), 'subject' => $asunto,
                'text' => 'Adjuntamos el PDF y el XML de tu comprobante. UUID ' . $documento['uuid'] . '.',
                'attachments' => [
                    ['type' => 'application/pdf', 'name' => $archivo . '.pdf', 'content' => base64_encode($pdf)],
                    ['type' => 'application/xml', 'name' => $archivo . '.xml', 'content' => base64_encode($xml)],
                ],
            ];
            $consulta = $this->conexion->prepare(
                "INSERT INTO facturas_correo (correo_origen, correo_destino, tamplate, empresa_origen,
                    empresa_destino, fecha_inserta, estado, monto, respuesta, id_factura)
                 VALUES (:origen, :destino, :asunto, :empresa, :cliente, NOW(), 0, :total, '', :documento)"
            );
            $consulta->execute(['origen' => $remitente, 'destino' => $destino, 'asunto' => mb_substr($asunto, 0, 1024),
                'empresa' => $empresa, 'cliente' => $documento['cliente_id'], 'total' => $documento['total'],
                'documento' => $idAuditoria]);
            $auditoria = (int) $this->conexion->lastInsertId();
            try {
                $estado = $this->enviarMandrill($clave, $mensaje);
            } catch (Throwable $error) {
                $this->registrarResultado($auditoria, -2, $error->getMessage());
                throw $error;
            }
            $aceptado = in_array($estado, ['sent', 'queued', 'scheduled'], true);
            $this->registrarResultado($auditoria, $estado === 'sent' ? 1 : ($aceptado ? 2 : -1), $estado);
            if (!$aceptado) throw new RuntimeException('Mailchimp rechazó el correo para el destinatario principal.');
            $this->conexion->prepare("UPDATE {$tabla} SET enviado = 'si' WHERE id = :id AND razon = :empresa")
                ->execute(['id' => $id, 'empresa' => $empresa]);
            return $estado === 'sent' ? 'Correo enviado.' : 'Mailchimp aceptó el correo para entrega.';
        } finally {
            $this->conexion->prepare('SELECT RELEASE_LOCK(:nombre)')->execute(['nombre' => $bloqueo]);
        }
    }

    public function enviarAlTimbrar(string $tipo, int $id, int $empresa, int $usuario, string $ambiente): string
    {
        if ($ambiente !== 'produccion' || !filter_var(Conexion::variableEntorno('CFDI_CORREO_AUTOMATICO'), FILTER_VALIDATE_BOOL)) return '';
        try {
            return $this->enviar($tipo, $id, $empresa, $usuario, true);
        } catch (Throwable $error) {
            error_log('Correo automático CFDI ' . $tipo . ' #' . $id . ': ' . $error->getMessage());
            return 'El comprobante se timbró. No se pudo confirmar el envío del correo.';
        }
    }

    private function documentos(bool $complemento, array $documento, int $empresa): array
    {
        $id = (int) $documento['id'];
        if ($complemento) {
            require_once __DIR__ . '/ComplementoDocumentoServicio.php';
            $servicio = new ComplementoDocumentoServicio($this->conexion, $this->raiz);
            $datos = $servicio->obtener($id, $empresa);
            return [$servicio->obtenerXml($datos), $servicio->obtenerPdf($datos)];
        }
        require_once __DIR__ . '/FacturaDocumentoLocalizador.php';
        require_once __DIR__ . '/FacturaPdfAdministrador.php';
        $localizador = new FacturaDocumentoLocalizador($this->raiz);
        $xml = $localizador->obtenerXml($id, $documento);
        try {
            $pdf = (new FacturaPdfAdministrador($this->conexion, $this->raiz . '/xml/pdf', $this->raiz . '/tmp/pdfs'))
                ->generar($id, $empresa)['contenido'];
        } catch (Throwable $error) {
            $pdf = $localizador->obtenerPdf($id, $documento);
            if (!$pdf) throw $error;
        }
        return [$xml, $pdf];
    }

    private function registrarResultado(int $id, int $estado, string $resultado): void
    {
        $this->conexion->prepare('UPDATE facturas_correo SET estado = :estado, fecha_envia = NOW(), respuesta = :respuesta WHERE id = :id')
            ->execute(['estado' => $estado, 'respuesta' => mb_substr($resultado, 0, 1024), 'id' => $id]);
    }

    private function enviarMandrill(string $clave, array $mensaje): string
    {
        $curl = curl_init('https://mandrillapp.com/api/1.0/messages/send.json');
        curl_setopt_array($curl, [
            CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 45,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_POSTFIELDS => json_encode(['key' => $clave, 'message' => $mensaje], JSON_THROW_ON_ERROR),
        ]);
        $raw = curl_exec($curl);
        $http = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        curl_close($curl);
        $respuesta = is_string($raw) ? json_decode($raw, true) : null;
        if ($http < 200 || $http >= 300 || !isset($respuesta[0]['status'])) {
            throw new RuntimeException('No se pudo confirmar el envío con Mailchimp.');
        }
        return strtolower((string) $respuesta[0]['status']);
    }
}
