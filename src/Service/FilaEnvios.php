<?php
declare(strict_types=1);

namespace App\Service;

use App\Model\Entity\Envio;
use App\Model\Table\EnviosTable;
use OverflowException;
use SplQueue;
use Throwable;

final class FilaEnvios
{
    private SplQueue $pendentes;
    private array $revisar = [];
    private int $bytes = 0;
    private int $bytesRam = 0;

    public function __construct(
        private readonly string $uuid,
        private readonly EnviosTable $tabela,
        private readonly int $limite,
        private readonly ?Telemetria $telemetria = null
    ) {
        $this->pendentes = new SplQueue();
    }

    public function adicionar(string $tipo, string $destino, array $conteudo): Envio
    {
        if ($this->pendentes->count() >= $this->limite) {
            throw new OverflowException('Fila cheia.');
        }
        $this->contarIO();
        $envio = $this->tabela->reservar($this->uuid, $tipo);
        [$bytes, $ram] = $this->tamanhos($conteudo);
        $this->pendentes->enqueue([$envio->id, $destino, $conteudo, $bytes, $ram]);
        $this->bytes += $bytes;
        $this->bytesRam += $ram;
        $this->telemetria?->fila($this->uuid, $this->pendentes->count(), $this->bytes, $this->bytesRam);
        return $envio;
    }

    private function contarIO(): void
    {
        $this->telemetria?->contar($this->uuid, 'io_fila_operacoes');
    }

    private function tamanhos(array $conteudo): array
    {
        $soma = 0;
        $ram = 0;
        foreach ($conteudo as $valor) {
            if (is_string($valor)) {
                $soma += strlen($valor);
                $ram += strlen($valor);
            } elseif (is_array($valor)) {
                [$bytes, $memoria] = $this->tamanhos($valor);
                $soma += $bytes;
                $ram += $memoria;
            } elseif (is_resource($valor)) {
                $bytes = fstat($valor)['size'] ?? 0;
                $soma += $bytes;
                $uri = stream_get_meta_data($valor)['uri'] ?? '';
                if ($uri === 'php://memory' || (preg_match('#^php://temp/maxmemory:([0-9]+)$#D', $uri, $m) && $bytes < (int) $m[1])) {
                    $ram += $bytes;
                }
            }
        }
        return [$soma, $ram];
    }

    /** O callback apenas sinaliza. O status efetivo vem da caixa de saída validada pelo MVO. */
    public function sinalizar(array $evento): void
    {
        $id = $evento['id'] ?? null;
        if (is_string($id) && preg_match('/^3EB0[A-F0-9]{18}$/D', $id) && count($this->revisar) < 1024) {
            $this->revisar[$id] = true;
        }
    }

    public function processar(CanalMensagens $canal): void
    {
        foreach (array_slice(array_keys($this->revisar), 0, 16) as $id) {
            unset($this->revisar[$id]);
            $this->contarIO();
            if ($this->tabela->buscar($this->uuid, $id) === null) {
                continue;
            }
            try {
                $registro = ($canal->consultar)($id);
            } catch (Throwable) {
                Terminal::evento($this->uuid, 'Falha ao consultar confirmação local', $this->telemetria);
                continue;
            }
            if (isset($registro['status'])) {
                $this->contarIO();
                $this->tabela->registrar($this->uuid, $id, $registro['status']);
            }
        }
        if ($this->pendentes->isEmpty()) {
            return;
        }
        // Um envio por ciclo. A gravação deve terminar antes da chamada de rede.
        [$id, $destino, $conteudo, $bytes, $ram] = $this->pendentes->dequeue();
        $this->bytes -= $bytes;
        $this->bytesRam -= $ram;
        $this->telemetria?->fila($this->uuid, $this->pendentes->count(), $this->bytes, $this->bytesRam);
        $this->contarIO();
        if (!$this->tabela->iniciar($this->uuid, $id)) {
            return;
        }
        try {
            $this->telemetria?->contar($this->uuid, 'envios_tentados');
            $this->telemetria?->evento($this->uuid, 'Saída WhatsApp | Tentativa de envio', [
                'direcao' => 'saida', 'evento' => 'send', 'destino' => $destino, 'id' => $id, 'dados' => $conteudo,
            ]);
            $retorno = ($canal->enviar)($destino, $conteudo + ['messageId' => $id]);
        } catch (Throwable) {
            // A transmissão pode ter ocorrido antes da falha. Não repetir o envio.
            $retorno = null;
            $this->sinalizar(['id' => $id]);
        }
        $status = ($retorno['id'] ?? null) === $id ? ($retorno['status'] ?? null) : null;
        if ($this->telemetria?->detalhesAtivos()) {
            $this->telemetria->evento($this->uuid, 'WhatsApp | Resultado do envio', [
                'direcao' => 'entrada', 'evento' => 'send_result', 'id' => $id, 'dados' => $retorno,
            ]);
        }
        $this->contarIO();
        $this->tabela->registrar($this->uuid, $id, $status);
        Terminal::evento($this->uuid, match ($status) {
            'server_ack' => 'Mensagem confirmada pelo servidor',
            'delivered', 'read', 'played' => 'Entrega de mensagem confirmada',
            'rejected' => 'Mensagem recusada',
            'not_executed' => 'Mensagem não enviada',
            default => 'Envio com resultado incerto',
        }, $this->telemetria);
    }

    public function encerrar(): void
    {
        $this->pendentes = new SplQueue();
        $this->bytes = 0;
        $this->bytesRam = 0;
        $this->telemetria?->fila($this->uuid, 0, 0);
        $this->revisar = [];
        $this->contarIO();
        $this->tabela->finalizarPendentes($this->uuid);
    }
}
