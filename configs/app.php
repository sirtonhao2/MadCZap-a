<?php
declare(strict_types=1);

$port = getenv('APP_PORT');
$port = $port === false ? 9501 : filter_var($port, FILTER_VALIDATE_INT, [
    'options' => ['min_range' => 1, 'max_range' => 65535],
]);
if ($port === false) {
    throw new InvalidArgumentException('APP_PORT deve estar entre 1 e 65535.');
}

$host = getenv('APP_HOST');
$host = $host === false ? '127.0.0.1' : $host;
if (filter_var($host, FILTER_VALIDATE_IP) === false) {
    throw new InvalidArgumentException('APP_HOST deve ser um endereço IP válido.');
}
$loopback = $host === '127.0.0.1' || $host === '::1';
$origemHost = match ($host) { '0.0.0.0' => '127.0.0.1', '::' => '::1', default => $host };
if (str_contains($origemHost, ':')) { $origemHost = '[' . $origemHost . ']'; }
$origin = getenv('APP_ORIGIN') ?: ('http://' . $origemHost . ($port === 80 ? '' : ':' . $port));
$origin = strtolower(rtrim($origin, '/'));
if (!preg_match('#\Ahttps?://(?:[a-z0-9.-]+|\[[0-9a-f:]+\])(?::[0-9]{1,5})?\z#D', $origin) || ($origem = parse_url($origin)) === false
    || (isset($origem['port']) && $origem['port'] < 1)) {
    throw new InvalidArgumentException('APP_ORIGIN deve ser uma origem HTTP ou HTTPS, sem caminho, usuário, consulta ou fragmento.');
}
$portaOrigem = $origem['port'] ?? null;
$padrao = $origem['scheme'] === 'https' ? 443 : 80;
$origin = $origem['scheme'] . '://' . $origem['host'] . ($portaOrigem !== null && $portaOrigem !== $padrao ? ':' . $portaOrigem : '');

$storage = getenv('APP_STORAGE') ?: dirname(__DIR__) . '/storage';
return [
    'host' => $host,
    'origin' => $origin,
    'loopback' => $loopback,
    'port' => $port,
    'database' => $storage . '/api.sqlite',
    'sessoes' => $storage . '/sessoes',
    'auth_api' => getenv('APP_API_AUTH') === false ? 'bearer' : getenv('APP_API_AUTH'),
    'auth_ws' => getenv('APP_WEBSOCKET_AUTH') === false ? 'none' : getenv('APP_WEBSOCKET_AUTH'),
    'bearer' => getenv('APP_API_BEARER_TOKEN') ?: '',
    'jwt' => getenv('APP_JWT_SECRET') ?: '',
    'prazo_pareamento' => 180,
    'limite_fila_envios' => 32,
];
