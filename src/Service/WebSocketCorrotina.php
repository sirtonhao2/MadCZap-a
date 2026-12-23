<?php
declare(strict_types=1);

namespace App\Service;

use MVO\Transport\WebSocket;
use RuntimeException;
use Swoole\Coroutine\Http\Client;
use Swoole\WebSocket\Frame;
use UnexpectedValueException;

/** Apenas o transporte. O protocolo e sua autenticação continuam no MVO. */
final class WebSocketCorrotina extends WebSocket
{
    private const HOST = 'web.whatsapp.com';
    private const LIMITE = 16777215;
    private ?Client $http = null;

    public function __construct(private readonly string $uuid = '', private readonly ?Telemetria $telemetria = null) {}

    public function connect(): void
    {
        if ($this->isConnected()) {
            return;
        }
        $http = new Client(self::HOST, 443, true);
        $opcoes = [
            'connect_timeout' => 10,
            'timeout' => 15,
            'ssl_verify_peer' => true,
            'ssl_allow_self_signed' => false,
            'ssl_host_name' => self::HOST,
            'websocket_mask' => true,
            'package_max_length' => self::LIMITE,
        ];
        if ($ca = ini_get('openssl.cafile')) {
            $opcoes['ssl_cafile'] = $ca;
        }
        $http->set($opcoes);
        $http->setHeaders([
            'Host' => self::HOST,
            'Origin' => 'https://' . self::HOST,
            'User-Agent' => 'Mozilla/5.0',
        ]);
        if (!$http->upgrade('/ws/chat') || $http->statusCode !== 101) {
            $status = $http->statusCode;
            $http->close();
            if ($status > 0) {
                throw new UnexpectedValueException('Server refused WebSocket upgrade: HTTP/1.1 ' . $status);
            }
            throw new RuntimeException('WebSocket connection failed: upgrade');
        }
        $this->http = $http;
    }

    public function isConnected(): bool
    {
        return $this->http?->connected === true;
    }

    public function send(string $payload): void
    {
        if (strlen($payload) > self::LIMITE) {
            throw new \LengthException('WebSocket message too large');
        }
        if (!$this->http?->push($payload, SWOOLE_WEBSOCKET_OPCODE_BINARY)) {
            throw new RuntimeException('WebSocket write failed');
        }
        $this->telemetria?->contar($this->uuid, 'ws_tx_bytes', strlen($payload));
        if ($this->telemetria?->detalhesAtivos()) {
            $this->telemetria->evento($this->uuid, 'Saída WebSocket | Quadro binário', ['direcao' => 'saida', 'bytes' => strlen($payload), 'formato' => 'binario']);
        }
    }

    public function receive(float $timeoutSeconds = 20.0): ?string
    {
        $http = $this->http ?? throw new RuntimeException('WebSocket connection ended');
        // recv(0) usa o timeout padrão do cliente. poll(0) precisa retornar de imediato.
        $frame = $http->recv(max(0.001, $timeoutSeconds));
        if ($frame === false && $http->connected && in_array($http->errCode, [110, 60, 10060], true)) {
            return null;
        }
        if (!$frame instanceof Frame || $frame->opcode === SWOOLE_WEBSOCKET_OPCODE_CLOSE) {
            throw new RuntimeException('WebSocket connection ended');
        }
        if ($frame->opcode !== SWOOLE_WEBSOCKET_OPCODE_BINARY || strlen($frame->data) > self::LIMITE) {
            throw new UnexpectedValueException('Invalid binary WebSocket frame');
        }
        $this->telemetria?->contar($this->uuid, 'ws_rx_bytes', strlen($frame->data));
        if ($this->telemetria?->detalhesAtivos()) {
            $this->telemetria->evento($this->uuid, 'Entrada WebSocket | Quadro binário', ['direcao' => 'entrada', 'bytes' => strlen($frame->data), 'formato' => 'binario']);
        }
        return $frame->data;
    }

    public function close(): void
    {
        $this->http?->close();
        $this->http = null;
    }
}
