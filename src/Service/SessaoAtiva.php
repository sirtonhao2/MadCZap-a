<?php
declare(strict_types=1);

namespace App\Service;

use App\Model\Table\SessoesTable;
use MVO\WaClient;
use Swoole\Coroutine;

/** Um único dono do WaClient. Os controllers consultam o estado, enfileiram comandos e sinalizam parada. */
final class SessaoAtiva
{
    private string $estado = 'iniciando';
    private bool $parar = false;
    private ?string $qr = null;
    private float $validade = 0;
    private ?array $conta = null;

    public function __construct(
        private readonly string $uuid,
        private readonly SessoesTable $tabela,
        private readonly FilaEnvios $fila,
        private readonly ?Telemetria $telemetria = null,
        private readonly ?FluxoWebSocket $fluxo = null
    ) {
    }

    private function evento(string $descricao): void
    {
        Terminal::evento($this->uuid, $descricao, $this->telemetria);
    }

    public function estado(): string
    {
        return $this->parar ? 'encerrando' : $this->estado;
    }

    public function conta(): ?array
    {
        return $this->estado() === 'conectada' ? $this->conta : null;
    }

    public function qrAtual(): ?array
    {
        $restante = $this->validade - hrtime(true) / 1e9;
        if ($this->parar || $this->qr === null || $restante <= 0) {
            return null;
        }
        return ['conteudo' => $this->qr, 'segundos' => (int) ceil($restante)];
    }

    public function marcadorQr(): ?float
    {
        return $this->qrAtual() === null ? null : $this->validade;
    }

    public function solicitarParada(): void
    {
        $this->parar = true;
    }

    private function mudarEstado(string $estado): void
    {
        $this->qr = null;
        $this->validade = 0;
        $this->estado = $estado;
        $this->evento(ucfirst(str_replace('_', ' ', $estado)));
        if ($estado === 'desvinculada') {
            $this->tabela->definirRetomada($this->uuid, false);
        } elseif (!$this->parar && in_array($estado, ['pareada', 'conectada'], true)) {
            $this->tabela->definirRetomada($this->uuid, true);
        }
    }

    public function enfileirar(string $tipo, string $destino, array $conteudo): \App\Model\Entity\Envio
    {
        if ($this->estado() !== 'conectada') {
            throw new \LogicException('Sessão indisponível para envio.');
        }
        return $this->fila->adicionar($tipo, $destino, $conteudo);
    }

    public function executar(WaClient $cliente, int $prazo, CanalMensagens $canal): void
    {
        foreach (['message_ack', 'message_receipt', 'message_error'] as $evento) {
            $cliente->on($evento, function (array $dados) use ($evento): void {
                $this->fila->sinalizar($dados);
                $this->fluxo?->publicar($this->uuid, $evento, $dados);
                if ($this->telemetria?->detalhesAtivos()) {
                    $this->telemetria->evento($this->uuid, 'WhatsApp | ' . $evento, ['direcao' => 'entrada', 'evento' => $evento, 'dados' => $dados]);
                }
            });
        }
        $cliente->on('connection', function (array $evento): void {
            $this->mudarEstado(match ($evento['state']) {
                'connecting' => 'conectando',
                'pairing' => 'aguardando_pareamento',
                'authenticating' => 'autenticando',
                'connected' => 'conectada',
                'reconnecting' => 'reconectando',
                default => 'desconectada',
            });
        });
        $cliente->on('auth_qr', function (array $evento): void {
            $this->estado = 'aguardando_pareamento';
            $this->validade = hrtime(true) / 1e9 + $evento['expiresIn'];
            $this->qr = $evento['qr'];
            $this->evento('QR disponível por ' . (int) $evento['expiresIn'] . ' s');
        });
        $cliente->on('auth_qr_expired', fn() => $this->mudarEstado('renovando_qr'));
        $cliente->on('auth_paired', fn() => $this->mudarEstado('pareada'));
        $cliente->on('logged_out', fn() => $this->mudarEstado('desvinculada'));
        $cliente->on('auth_passkey_required', fn() => $this->mudarEstado('confirmacao_necessaria'));

        $cliente->on('appstate_missing_keys', fn() => $this->evento('Sincronização aguardando chaves do WhatsApp'));
        $cliente->on('reconnect', function (array $evento): void {
            $this->evento(sprintf('Reconexão %d em %.1f s', $evento['attempt'], $evento['delay']));
        });
        $cliente->on('node', function (array $evento): void {
            $descricao = match ($evento['node']->tag ?? null) {
                'message' => 'Mensagem recebida',
                'receipt' => 'Recibo recebido',
                'notification' => 'Notificação do WhatsApp',
                'presence' => 'Atualização de presença',
                'ack' => 'Confirmação recebida',
                'stream:error' => 'Falha de conexão',
                default => null,
            };
            if ($descricao !== null) {
                Terminal::evento($this->uuid, 'Entrada WebSocket | ' . $descricao);
                $this->telemetria?->evento($this->uuid, 'Entrada WebSocket | ' . $descricao, ['direcao' => 'entrada', 'evento' => 'node', 'dados' => $evento]);
            } elseif ($this->telemetria?->detalhesAtivos()) {
                $this->telemetria->evento($this->uuid, 'Entrada WebSocket | Nó sem classificação', ['direcao' => 'entrada', 'evento' => 'node', 'dados' => $evento]);
            }
        });
        $cliente->on('message', function (array $evento): void {
            $this->fluxo?->publicar($this->uuid, 'message', $evento);
            $tipo = match ($evento['type'] ?? '') {
                'text', 'conversation', 'extendedTextMessage' => 'texto',
                'audio', 'ptt', 'audioMessage' => 'áudio',
                'image', 'imageMessage' => 'imagem',
                'video', 'videoMessage' => 'vídeo',
                'sticker', 'stickerMessage' => 'figurinha',
                'document', 'documentMessage' => 'documento',
                default => 'outro formato',
            };
            $this->telemetria?->contar($this->uuid, 'recebidas');
            Terminal::evento($this->uuid, 'Mensagem processada (' . $tipo . ')');
            $this->telemetria?->evento($this->uuid, 'Mensagem processada (' . $tipo . ')', ['direcao' => 'entrada', 'evento' => 'message', 'dados' => $evento]);
        });
        foreach (['error', 'service_error', 'appstate_error', 'message_error', 'version_error'] as $evento) {
            $cliente->on($evento, fn() => $this->evento('Cliente local | Falha (' . $evento . ')'));
        }

        $limite = hrtime(true) / 1e9 + $prazo;
        $atualizarContaEm = 0.0;
        try {
            if ($this->parar) {
                return;
            }
            $cliente->connect();
            while (!$this->parar && $cliente->isRunning()) {
                if (!$cliente->isRegistered() && hrtime(true) / 1e9 >= $limite) {
                    $this->evento('Tempo de pareamento esgotado');
                    break;
                }
                $cliente->poll(0.15);
                if ($this->estado() === 'conectada' && $cliente->isRunning()) {
                    $agora = hrtime(true) / 1e9;
                    if ($this->conta === null || $agora >= $atualizarContaEm) {
                        $atualizarContaEm = $agora + 10;
                        try { $this->conta = $cliente->accountInfo(); } catch (\Throwable) { $this->conta = []; }
                    }
                    $this->fila->processar($canal);
                } else {
                    $this->conta = null;
                }
                // Garanta tempo para a API mesmo com muitas mensagens já no buffer.
                Coroutine::sleep(0.002);
            }
        } finally {
            $this->mudarEstado('encerrando');
            try {
                $this->fila->encerrar();
            } finally {
                $cliente->disconnect();
            }
        }
    }
}
