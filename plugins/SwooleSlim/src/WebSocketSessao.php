<?php
declare(strict_types=1);

namespace SwooleSlim;

use App\Controller\Component\MidiaComponent;
use App\Service\ComandosWebSocket;
use App\Service\PoliticaAcesso;
use Swoole\Coroutine;
use Swoole\Http\{Request, Response};
use Swoole\WebSocket\Frame;
use stdClass;
use Throwable;

final class WebSocketSessao
{
    public const PREFIXO = '/api/websocket/';
    private int $abertas = 0;
    private array $porSessao = [];
    private bool $encerrando = false;

    public function __construct(
        private readonly ComandosWebSocket $comandos, private readonly string $origin,
        private readonly ?PoliticaAcesso $politica = null, private readonly bool $permitirRede = false
    ) {}
    public function encerrar(): void { $this->encerrando = true; }

    public function __invoke(Request $input, Response $output): void
    {
        $caminho = $input->server['request_uri'] ?? '';
        $uuid = substr($caminho, strlen(self::PREFIXO));
        $origin = $input->header['origin'] ?? null;
        $authorization = $input->header['authorization'] ?? '';
        $status = match (true) {
            (!$this->permitirRede || !in_array($this->politica?->modo, ['bearer', 'jwt'], true))
                && !in_array($input->server['remote_addr'] ?? '', ['127.0.0.1', '::1'], true) => 403,
            $origin !== null && $origin !== $this->origin => 403,
            ($input->server['request_method'] ?? '') !== 'GET' => 405,
            $this->politica !== null && !$this->politica->aceita($authorization) => 401,
            !$this->comandos->existe($uuid) => 404,
            strtolower($input->header['upgrade'] ?? '') !== 'websocket' => 426,
            $this->abertas >= 16 || ($this->porSessao[$uuid] ?? 0) >= 4 || $this->encerrando => 503,
            default => 101,
        };
        $output->header('Cache-Control', 'no-store');
        if ($status !== 101) {
            $output->status($status);
            if ($status === 401) { $output->header('WWW-Authenticate', 'Bearer'); }
            $output->end();
            return;
        }
        ++$this->abertas;
        $this->porSessao[$uuid] = ($this->porSessao[$uuid] ?? 0) + 1;
        $assinante = $this->comandos->fluxo->assinar($uuid);
        $upgrade = false;
        try {
            if (!($upgrade = $output->upgrade())) { return; }
            $estado = null;
            $qr = null;
            $ultimoEnvio = hrtime(true);
            $verificarJwtEm = 0;
            while (!$this->encerrando) {
                if ($this->politica?->modo === 'jwt' && time() >= $verificarJwtEm) {
                    if (!$this->politica->aceita($authorization)) { return; }
                    $verificarJwtEm = time() + 1;
                }
                [$atual, $marcador] = $this->comandos->progresso($uuid);
                if ($atual !== $estado) {
                    if (!$this->push($output, ['event' => 'status', 'data' => ['uuid' => $uuid, 'estado' => $atual]])) { return; }
                    $estado = $atual;
                    $ultimoEnvio = hrtime(true);
                }
                if ($marcador !== $qr) {
                    $qr = $marcador;
                    [$codigo, $dados] = $qr === null ? [409, ['estado' => $atual, 'erro' => 'qr_indisponivel']]
                        : $this->comandos->executar($uuid, 'qr', new stdClass());
                    if (!$this->push($output, ['event' => 'qr', 'status' => $codigo, 'data' => $dados])) { return; }
                    $ultimoEnvio = hrtime(true);
                }
                foreach ($this->comandos->fluxo->lote($uuid, $assinante) as $json) {
                    if (!$output->push($json)) { return; }
                    $ultimoEnvio = hrtime(true);
                }
                if (hrtime(true) - $ultimoEnvio >= 15000000000) {
                    if (!$output->push('', SWOOLE_WEBSOCKET_OPCODE_PING)) { return; }
                    $ultimoEnvio = hrtime(true);
                }
                $frame = $output->recv(0.25);
                if ($frame instanceof Frame) {
                    if ($frame->opcode === SWOOLE_WEBSOCKET_OPCODE_PING) {
                        if (!$output->push($frame->data, SWOOLE_WEBSOCKET_OPCODE_PONG)) { return; }
                    } elseif ($frame->opcode === SWOOLE_WEBSOCKET_OPCODE_TEXT) {
                        if (!$this->pedido($output, $uuid, $frame->data)) { return; }
                    } elseif ($frame->opcode !== SWOOLE_WEBSOCKET_OPCODE_PONG) {
                        return;
                    }
                } elseif ($frame === '' || ($frame === false && !in_array(swoole_last_error(), [0, 60, 110, 138, 10060], true))) {
                    return;
                } else {
                    Coroutine::sleep(0.01);
                }
            }
        } catch (Throwable) {
            if ($upgrade) { $this->push($output, ['event' => 'error', 'status' => 500, 'data' => ['error' => 'internal_error']]); }
        } finally {
            $this->comandos->fluxo->remover($uuid, $assinante);
            if (--$this->porSessao[$uuid] === 0) { unset($this->porSessao[$uuid]); }
            --$this->abertas;
            if ($upgrade) { $output->close(); }
        }
    }

    private function pedido(Response $output, string $uuid, string $texto): bool
    {
        $id = null;
        if (strlen($texto) > MidiaComponent::LIMITE_HTTP + 8192) {
            [$status, $dados] = [413, ['error' => 'frame_too_large']];
        } else {
            $pedido = json_decode($texto, false, 16);
            if ($pedido instanceof stdClass && is_string($pedido->id ?? null) && strlen($pedido->id) <= 128) {
                $id = $pedido->id;
            }
            $acao = $pedido instanceof stdClass ? ($pedido->action ?? (isset($pedido->tipo) ? 'send' : null)) : null;
            if (!$pedido instanceof stdClass || !is_string($acao)
                || (isset($pedido->id) && (!is_string($pedido->id) || strlen($pedido->id) > 128))
                || property_exists($pedido, 'uuid')) {
                [$status, $dados] = [400, ['error' => 'invalid_request']];
            } else {
                [$status, $dados] = $acao === 'ping' ? [200, ['pong' => true]]
                    : $this->comandos->executar($uuid, $acao, $pedido);
            }
        }
        return $this->push($output, ($id === null ? [] : ['id' => $id]) + ['status' => $status, 'data' => $dados]);
    }

    private function push(Response $output, array $dados): bool
    {
        return $output->push(json_encode($dados, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE));
    }
}
