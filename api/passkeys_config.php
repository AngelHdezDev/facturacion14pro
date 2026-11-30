<?php

declare(strict_types=1);

require_once __DIR__ . '/Conexion.php';

$hostSolicitud = strtolower(explode(':', (string) ($_SERVER['HTTP_HOST'] ?? 'localhost'), 2)[0]);
$origenesPermitidos = [
    'localhost' => 'http://localhost',
    'facturacion14.com' => 'https://facturacion14.com',
    'dev.facturacion14pro.com.10h.io' => 'https://dev.facturacion14pro.com.10h.io',
];
$origen = trim(Conexion::variableEntorno('PASSKEY_ORIGIN'));
if ($origen === '') {
    $origen = $origenesPermitidos[$hostSolicitud] ?? '';
}
$archivoSecreto = __DIR__ . DIRECTORY_SEPARATOR . 'passkeys_secret.local.php';
$secreto = Conexion::variableEntorno('PASSKEY_HANDLE_SECRET');
if ($secreto === '' && is_readable($archivoSecreto)) {
    $secreto = require $archivoSecreto;
}

return [
    'origin' => $origen,
    'rp_id' => (string) (parse_url($origen, PHP_URL_HOST) ?: ''),
    'rp_name' => 'Sistema 14',
    'handle_secret' => is_string($secreto) ? $secreto : '',
    'max_credentials' => 10,
    'challenge_ttl' => 120,
    'enrollment_ttl' => 300,
];
