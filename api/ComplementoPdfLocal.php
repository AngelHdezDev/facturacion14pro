<?php

declare(strict_types=1);

use chillerlan\QRCode\QRCode;

final class ComplementoPdfLocal
{
    public function generar(string $xml): ?string
    {
        $dom = new DOMDocument();
        if (!$dom->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING) || $dom->doctype) return null;
        $xpath = new DOMXPath($dom);
        $xpath->registerNamespace('cfdi', 'http://www.sat.gob.mx/cfd/4');
        $xpath->registerNamespace('p', 'http://www.sat.gob.mx/Pagos20');
        $xpath->registerNamespace('tfd', 'http://www.sat.gob.mx/TimbreFiscalDigital');
        $comprobante = $dom->documentElement;
        $emisor = $xpath->query('/cfdi:Comprobante/cfdi:Emisor')->item(0);
        $receptor = $xpath->query('/cfdi:Comprobante/cfdi:Receptor')->item(0);
        $timbre = $xpath->query('/cfdi:Comprobante/cfdi:Complemento/tfd:TimbreFiscalDigital')->item(0);
        $pagos = $xpath->query('/cfdi:Comprobante/cfdi:Complemento/p:Pagos/p:Pago');
        if (!$comprobante || !$emisor || !$receptor || !$timbre || !$pagos->length
            || $comprobante->getAttribute('TipoDeComprobante') !== 'P') return null;

        require_once dirname(__DIR__) . '/vendor/autoload.php';
        $pdf = new FPDF();
        $pdf->SetMargins(15, 15);
        $pdf->SetAutoPageBreak(true, 15);
        $pdf->AddPage();
        $pdf->SetTextColor(27, 52, 79);
        $pdf->SetFont('Arial', 'B', 18);
        $this->linea($pdf, 'Complemento de pago CFDI 4.0', 10);
        $uuid = $timbre->getAttribute('UUID');
        $pdf->SetFont('Arial', '', 10);
        $this->linea($pdf, 'Folio: ' . trim($comprobante->getAttribute('Serie') . '-' . $comprobante->getAttribute('Folio'), '-'));
        $this->linea($pdf, 'UUID: ' . $uuid);
        $this->linea($pdf, 'Emisión: ' . $comprobante->getAttribute('Fecha') . '   Timbrado: ' . $timbre->getAttribute('FechaTimbrado'));
        $pdf->Ln(3);
        $this->linea($pdf, 'Emisor: ' . $emisor->getAttribute('Nombre') . ' (' . $emisor->getAttribute('Rfc') . ')');
        $this->linea($pdf, 'Receptor: ' . $receptor->getAttribute('Nombre') . ' (' . $receptor->getAttribute('Rfc') . ')');

        foreach ($pagos as $pago) {
            $pdf->Ln(4);
            $pdf->SetFont('Arial', 'B', 11);
            $this->linea($pdf, 'Pago: ' . $pago->getAttribute('FechaPago') . '   ' . $pago->getAttribute('Monto')
                . ' ' . $pago->getAttribute('MonedaP') . '   Forma: ' . $pago->getAttribute('FormaDePagoP'));
            $pdf->SetFont('Arial', '', 9);
            foreach ($xpath->query('p:DoctoRelacionado', $pago) as $documento) {
                $folio = trim($documento->getAttribute('Serie') . '-' . $documento->getAttribute('Folio'), '-');
                $this->linea($pdf, trim($folio . '  ' . $documento->getAttribute('IdDocumento')));
                $this->linea($pdf, 'Parcialidad ' . $documento->getAttribute('NumParcialidad')
                    . ' | Anterior: ' . $documento->getAttribute('ImpSaldoAnt')
                    . ' | Pagado: ' . $documento->getAttribute('ImpPagado')
                    . ' | Restante: ' . $documento->getAttribute('ImpSaldoInsoluto')
                    . ' ' . $documento->getAttribute('MonedaDR'));
            }
        }

        if ($pdf->GetY() > 205) $pdf->AddPage();
        $pdf->Ln(5);
        $sello = $timbre->getAttribute('SelloCFD');
        $url = 'https://verificacfdi.facturaelectronica.sat.gob.mx/default.aspx?' . http_build_query([
            'id' => $uuid, 're' => $emisor->getAttribute('Rfc'), 'rr' => $receptor->getAttribute('Rfc'),
            'tt' => $comprobante->getAttribute('Total'), 'fe' => substr($sello, -8),
        ]);
        $matriz = (new QRCode())->addByteSegment($url)->getQRMatrix();
        $modulo = 29 / $matriz->getSize();
        $inicio = $pdf->GetY();
        $pdf->SetFillColor(0);
        for ($y = 0; $y < $matriz->getSize(); $y++) {
            for ($x = 0; $x < $matriz->getSize(); $x++) {
                if ($matriz->check($x, $y)) $pdf->Rect(15 + $x * $modulo, $inicio + $y * $modulo, $modulo, $modulo, 'F');
            }
        }
        $pdf->SetY($inicio + 30);
        $pdf->SetFont('Arial', '', 8);
        $this->linea($pdf, 'Certificado emisor: ' . $comprobante->getAttribute('NoCertificado')
            . '   Certificado SAT: ' . $timbre->getAttribute('NoCertificadoSAT'), 4);
        foreach (['Sello CFDI' => $sello, 'Sello SAT' => $timbre->getAttribute('SelloSAT')] as $etiqueta => $valor) {
            $this->linea($pdf, $etiqueta . ': ' . implode(' ', str_split($valor, 60)), 4);
        }
        $this->linea($pdf, 'Este documento es una representación impresa de un CFDI.', 4);
        return $pdf->Output('S');
    }

    private function linea(FPDF $pdf, string $texto, int $alto = 5): void
    {
        $pdf->MultiCell(0, $alto, iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $texto) ?: '');
    }
}
