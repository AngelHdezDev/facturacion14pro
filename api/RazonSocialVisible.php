<?php

declare(strict_types=1);

final class RazonSocialVisible
{
    public static function formatear(string $nombre): string
    {
        return match (trim($nombre)) {
            'MUNICIPIO DE TLAJOMULCO DE ZUÃ‘IGA JALISCO',
            'MUNICIPIO DE TLAJOMULCO DE ZUÑIGA JALISCO' => 'MUNICIPIO DE TLAJOMULCO DE ZÚÑIGA JALISCO',
            default => $nombre,
        };
    }
}
