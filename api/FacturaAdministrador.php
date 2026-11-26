<?php

declare(strict_types=1);

require_once __DIR__ . '/Conexion.php';
require_once __DIR__ . '/SesionEmpresa.php';

final class FacturaAdministrador
{
    private readonly int $empresa;

    public function __construct(private readonly PDO $conexion, ?int $empresa = null)
    {
        $this->empresa = max(1, $empresa ?? SesionEmpresa::empresaActual());
    }

    /** @param array<int, mixed> $facturaIds */
    public function desactivarPrefacturas(array $facturaIds): int
    {
        if ($facturaIds === [] || count($facturaIds) > 50) {
            throw new RuntimeException('Selecciona entre 1 y 50 prefacturas para desactivar.');
        }
        $ids = [];
        foreach ($facturaIds as $valor) {
            $id = filter_var($valor, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($id === false) {
                throw new RuntimeException('La selección contiene una prefactura no válida.');
            }
            $ids[] = $id;
        }
        $ids = array_values(array_unique($ids));
        sort($ids, SORT_NUMERIC);

        // Comparte el bloqueo por factura con el timbrado para no desactivarla mientras se envía al PAC.
        $bloqueos = [];
        try {
            $directorioFirmados = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'xml' . DIRECTORY_SEPARATOR . 'firmados';
            if (!is_dir($directorioFirmados) && !mkdir($directorioFirmados, 0775, true) && !is_dir($directorioFirmados)) {
                throw new RuntimeException('No fue posible preparar el bloqueo de las prefacturas.');
            }
            foreach ($ids as $id) {
                $ruta = $directorioFirmados . DIRECTORY_SEPARATOR . '.timbrar-' . $id . '.lock';
                $bloqueo = fopen($ruta, 'c');
                if ($bloqueo === false || !flock($bloqueo, LOCK_EX)) {
                    if (is_resource($bloqueo)) fclose($bloqueo);
                    throw new RuntimeException('No fue posible bloquear la prefactura para desactivarla.');
                }
                $bloqueos[] = $bloqueo;
            }

            $marcadores = implode(',', array_fill(0, count($ids), '?'));
            $this->conexion->beginTransaction();
            try {
                $consulta = $this->conexion->prepare(
                    "SELECT id, uuid, desactivado FROM facturas WHERE razon = ? AND id IN ({$marcadores}) FOR UPDATE"
                );
                $consulta->execute([$this->empresa, ...$ids]);
                $facturas = $consulta->fetchAll();
                if (count($facturas) !== count($ids)) {
                    throw new RuntimeException('Alguna prefactura no existe o no pertenece a la empresa activa. No se desactivó ninguna.');
                }
                foreach ($facturas as $factura) {
                    if (trim((string) ($factura['uuid'] ?? '')) !== '' || $factura['desactivado'] !== null) {
                        throw new RuntimeException('Alguna prefactura ya fue timbrada o desactivada. No se desactivó ninguna.');
                    }
                }
                $actualizar = $this->conexion->prepare(
                    "UPDATE facturas SET desactivado = 1 WHERE razon = ? AND desactivado IS NULL AND id IN ({$marcadores})"
                );
                $actualizar->execute([$this->empresa, ...$ids]);
                if ($actualizar->rowCount() !== count($ids)) {
                    throw new RuntimeException('No se pudo desactivar la selección completa. No se desactivó ninguna.');
                }
                $liberar = $this->conexion->prepare(
                    "UPDATE pagos p INNER JOIN facturas f ON f.id = p.id_factura AND f.id_pago = p.id
                     SET p.id_factura = NULL WHERE f.razon = ? AND f.id IN ({$marcadores})"
                );
                $liberar->execute([$this->empresa, ...$ids]);
                $this->conexion->commit();
                return count($ids);
            } catch (Throwable $error) {
                if ($this->conexion->inTransaction()) $this->conexion->rollBack();
                throw $error;
            }
        } finally {
            foreach ($bloqueos as $bloqueo) {
                flock($bloqueo, LOCK_UN);
                fclose($bloqueo);
            }
        }
    }

    /**
     * @return array{registros: array<int, array<string, mixed>>, total: int, pagina: int, por_pagina: int, paginas: int}
     */
    public function listar(
        string $tipo = 'pendientes',
        int $pagina = 1,
        int $porPagina = 10,
        string $buscar = '',
        string $fecha = '',
        string $desde = '',
        string $hasta = '',
        bool $exportar = false
    ): array {
        $tipo = $tipo === 'timbradas' ? 'timbradas' : 'pendientes';
        $pagina = max(1, $pagina);
        $porPagina = min(50, max(5, $porPagina));
        [$condiciones, $parametros] = $this->crearFiltros($tipo, $buscar, $fecha, $desde, $hasta);
        $where = implode(' AND ', $condiciones);

        $conteo = $this->conexion->prepare("SELECT COUNT(*) FROM facturas f LEFT JOIN clientes c ON c.id = f.nombre LEFT JOIN claves_cortas cc ON cc.id = CAST(f.id_clave_corta AS UNSIGNED) WHERE {$where}");
        $conteo->execute($parametros);
        $total = (int) $conteo->fetchColumn();
        $paginas = max(1, (int) ceil($total / $porPagina));
        $pagina = min($pagina, $paginas);
        $desplazamiento = ($pagina - 1) * $porPagina;

        $sql = "SELECT
                    f.id,
                    f.fecha,
                    f.folio,
                    f.serie,
                    f.status,
                    f.cancelado,
                    f.status_pago,
                    f.metodo_pago,
                    f.status_error,
                    f.uuid,
                    f.fecha_timbrado,
                    f.hora_timbrado,
                    COALESCE(f.xml_total, f.total_factura, f.total_iva, 0) AS total,
                    COALESCE(NULLIF(cc.razon_social, ''), NULLIF(c.razon_social, ''), NULLIF(c.nombre, ''), CONCAT('Cliente #', f.nombre)) AS cliente,
                    COALESCE(NULLIF(cc.rfc, ''), c.rfc, '') AS rfc,
                    COALESCE(cm.clave_moneda, IF(f.moneda = 2, 'USD', 'MXN')) AS moneda
                FROM facturas f
                LEFT JOIN clientes c ON c.id = f.nombre
                LEFT JOIN claves_cortas cc ON cc.id = CAST(f.id_clave_corta AS UNSIGNED)
                LEFT JOIN catalogo_monedas cm ON cm.id = f.moneda
                WHERE {$where}
                ORDER BY f.id DESC" . ($exportar ? '' : ' LIMIT :limite OFFSET :desplazamiento');

        $consulta = $this->conexion->prepare($sql);
        foreach ($parametros as $clave => $valor) {
            $consulta->bindValue($clave, $valor, $clave === ':empresa_actual' ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        if (!$exportar) {
            $consulta->bindValue(':limite', $porPagina, PDO::PARAM_INT);
            $consulta->bindValue(':desplazamiento', $desplazamiento, PDO::PARAM_INT);
        }
        $consulta->execute();

        return [
            'registros' => $consulta->fetchAll(),
            'total' => $total,
            'pagina' => $pagina,
            'por_pagina' => $porPagina,
            'paginas' => $paginas,
        ];
    }

    /** @return array<string, int|float> */
    public function obtenerResumen(string $tipo = 'pendientes'): array
    {
        $tipo = $tipo === 'timbradas' ? 'timbradas' : 'pendientes';
        $condicionTipo = $tipo === 'timbradas'
            ? "f.uuid IS NOT NULL AND TRIM(f.uuid) <> ''"
            : "(f.uuid IS NULL OR TRIM(f.uuid) = '')";

        $sql = "SELECT
                    COUNT(*) AS total,
                    COALESCE(SUM(COALESCE(f.xml_total, f.total_factura, f.total_iva, 0)), 0) AS importe,
                    SUM(LOWER(COALESCE(f.status, '')) = 'error' OR COALESCE(f.status_error, '') <> '') AS errores,
                    SUM(f.cancelado = 1 OR LOWER(COALESCE(f.status, '')) LIKE '%cancel%') AS canceladas,
                    SUM(DATE_FORMAT(f.fecha, '%Y-%m') = (
                        SELECT DATE_FORMAT(MAX(f2.fecha), '%Y-%m')
                        FROM facturas f2
                        WHERE f2.razon = :empresa_mes
                          AND f2.desactivado IS NULL
                    )) AS este_mes
                FROM facturas f
                WHERE {$condicionTipo}
                  AND f.desactivado IS NULL
                  AND f.razon = :empresa_actual";

        $consulta = $this->conexion->prepare($sql);
        $consulta->bindValue(':empresa_actual', $this->empresa, PDO::PARAM_INT);
        $consulta->bindValue(':empresa_mes', $this->empresa, PDO::PARAM_INT);
        $consulta->execute();
        $fila = $consulta->fetch() ?: [];
        return [
            'total' => (int) ($fila['total'] ?? 0),
            'importe' => (float) ($fila['importe'] ?? 0),
            'errores' => (int) ($fila['errores'] ?? 0),
            'canceladas' => (int) ($fila['canceladas'] ?? 0),
            'este_mes' => (int) ($fila['este_mes'] ?? 0),
        ];
    }

    /** @return array{0: array<int, string>, 1: array<string, string>} */
    private function crearFiltros(string $tipo, string $buscar, string $fecha, string $desde, string $hasta): array
    {
        $condiciones = [
            'f.razon = :empresa_actual',
            'f.desactivado IS NULL',
            $tipo === 'timbradas'
            ? "f.uuid IS NOT NULL AND TRIM(f.uuid) <> ''"
            : "(f.uuid IS NULL OR TRIM(f.uuid) = '')"
        ];
        $parametros = [':empresa_actual' => $this->empresa];

        $buscar = trim($buscar);
        if ($buscar !== '') {
            $importe = self::importeBusqueda($buscar);
            $filtroImporte = $importe === null ? '' : ' OR ABS(COALESCE(f.xml_total, f.total_factura, f.total_iva, 0) - :importe) < 0.005';
            $condiciones[] = "(CONCAT(COALESCE(f.serie, ''), COALESCE(f.folio, '')) LIKE :buscar_folio OR f.uuid LIKE :buscar_uuid OR c.nombre LIKE :buscar_nombre OR c.razon_social LIKE :buscar_razon OR c.rfc LIKE :buscar_rfc OR cc.razon_social LIKE :buscar_clave_razon OR cc.rfc LIKE :buscar_clave_rfc{$filtroImporte})";
            $valorBusqueda = '%' . $buscar . '%';
            $parametros[':buscar_folio'] = $valorBusqueda;
            $parametros[':buscar_uuid'] = $valorBusqueda;
            if ($importe !== null) $parametros[':importe'] = $importe;
            $parametros[':buscar_nombre'] = $valorBusqueda;
            $parametros[':buscar_razon'] = $valorBusqueda;
            $parametros[':buscar_rfc'] = $valorBusqueda;
            $parametros[':buscar_clave_razon'] = $valorBusqueda;
            $parametros[':buscar_clave_rfc'] = $valorBusqueda;
        }

        if ($fecha !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha) === 1) {
            $condiciones[] = 'f.fecha = :fecha';
            $parametros[':fecha'] = $fecha;
        }
        if (self::fechaValida($desde) !== '') {
            $condiciones[] = 'f.fecha >= :desde';
            $parametros[':desde'] = $desde;
        }
        if (self::fechaValida($hasta) !== '') {
            $condiciones[] = 'f.fecha < DATE_ADD(:hasta, INTERVAL 1 DAY)';
            $parametros[':hasta'] = $hasta;
        }

        return [$condiciones, $parametros];
    }

    public static function importeBusqueda(string $buscar): ?string
    {
        $importe = trim($buscar, " \t\n\r\0\x0B$");
        if (!preg_match('/^(?:[0-9]{1,12}|[0-9]{1,3}(?:,[0-9]{3}){1,3})(?:\.[0-9]{1,2})?$/D', $importe)) {
            return null;
        }
        return str_replace(',', '', $importe);
    }

    public static function fechaValida(mixed $valor): string
    {
        if (!is_string($valor) || $valor === '' || str_contains($valor, "\0")) return '';
        $fecha = DateTimeImmutable::createFromFormat('!Y-m-d', $valor);
        return $fecha && $fecha->format('Y-m-d') === $valor ? $valor : '';
    }
}
