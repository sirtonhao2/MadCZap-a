<?php
declare(strict_types=1);

namespace SwooleSlim;

use App\Service\{AcessoPainel, Telemetria};
use Swoole\Coroutine;
use Swoole\Http\{Request, Response};

final class WebSocketEventos
{
    private int $abertas = 0;
    private bool $encerrando = false;

    public function __construct(private readonly AcessoPainel $acesso, private readonly Telemetria $telemetria) {}

    public function encerrar(): void { $this->encerrando = true; }

    public function __invoke(Request $input, Response $output): void
    {
        $token = $input->cookie[AcessoPainel::COOKIE] ?? null;
        $uuid = $input->get['session'] ?? '';
        $apos = $input->get['after'] ?? '0';
        $detalhes = ($input->get['details'] ?? '0') === '1';
        $status = match (true) {
            ($input->server['request_uri'] ?? '') !== '/api/v1/events' => 404,
            ($input->server['request_method'] ?? '') !== 'GET' => 405,
            ($input->header['origin'] ?? '') !== $this->acesso->origin => 403,
            !$this->acesso->valido($token) => 401,
            !is_string($uuid) || ($uuid !== '' && !preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D', $uuid)) => 400,
            !is_string($apos) || !preg_match('/^[0-9]{1,16}$/D', $apos) => 400,
            strtolower($input->header['upgrade'] ?? '') !== 'websocket' => 426,
            $this->abertas >= 16 || $this->encerrando => 503,
            default => 101,
        };
        if ($status !== 101) {
            $output->status($status);
            $output->header('Cache-Control', 'no-store');
            $output->end();
            return;
        }
        ++$this->abertas;
        if ($detalhes) {
            $this->telemetria->abrirDetalhes();
        }
        try {
            if (!$output->upgrade()) {
                return;
            }
            $cursor = (int) $apos;
            $ultimo = 0.0;
            while (!$this->encerrando && $this->acesso->valido($token)) {
                $agora = hrtime(true) / 1e9;
                $lote = $this->telemetria->lote($uuid, $cursor, $detalhes);
                if ($lote['cursor'] !== $cursor || $lote['lacuna'] || $agora - $ultimo >= 10) {
                    if (!$output->push(json_encode($lote, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE))) {
                        break;
                    }
                    $cursor = $lote['cursor'];
                    $ultimo = $agora;
                }
                // recv trata o fechamento do navegador. O timeout apenas cede execução.
                $frame = $output->recv(0.25);
                if ($frame instanceof \Swoole\WebSocket\Frame) {
                    if ($frame->opcode === SWOOLE_WEBSOCKET_OPCODE_PING) {
                        $output->push($frame->data, SWOOLE_WEBSOCKET_OPCODE_PONG);
                    } elseif ($frame->opcode !== SWOOLE_WEBSOCKET_OPCODE_PONG) {
                        break;
                    }
                } elseif ($frame === '' || ($frame === false && !in_array(swoole_last_error(), [0, 60, 110, 138, 10060], true))) {
                    break;
                }
                if ($frame === false) {
                    Coroutine::sleep(0.01);
                }
            }
        } finally {
            if ($detalhes) {
                $this->telemetria->fecharDetalhes();
            }
            --$this->abertas;
            $output->close();
        }
    }
}
