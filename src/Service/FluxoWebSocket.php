<?php
declare(strict_types=1);

namespace App\Service;

use SplQueue;

/** Eventos de entrega ao vivo, separados dos logs e sem persistência. */
final class FluxoWebSocket
{
    private array $assinantes = [];
    private int $sequencia = 0;

    public function assinar(string $uuid): int
    {
        $id = ++$this->sequencia;
        $this->assinantes[$uuid][$id] = ['fila' => new SplQueue(), 'bytes' => 0, 'perdidos' => 0];
        return $id;
    }

    public function remover(string $uuid, int $id): void
    {
        unset($this->assinantes[$uuid][$id]);
        if (empty($this->assinantes[$uuid])) { unset($this->assinantes[$uuid]); }
    }

    public function publicar(string $uuid, string $evento, array $dados): void
    {
        if (empty($this->assinantes[$uuid])) { return; }
        $json = json_encode(['event' => $evento, 'data' => ProjetorEventos::dados($dados)], JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_UNESCAPED_UNICODE);
        if (!is_string($json) || strlen($json) > 524288) {
            foreach ($this->assinantes[$uuid] as &$assinante) { ++$assinante['perdidos']; }
            return;
        }
        foreach ($this->assinantes[$uuid] as &$assinante) {
            $fila = $assinante['fila'];
            while ($fila->count() >= 64 || $assinante['bytes'] + strlen($json) > 1048576) {
                $assinante['bytes'] -= strlen($fila->dequeue());
                ++$assinante['perdidos'];
            }
            $fila->enqueue($json);
            $assinante['bytes'] += strlen($json);
        }
    }

    public function lote(string $uuid, int $id): array
    {
        $assinante = &$this->assinantes[$uuid][$id];
        $lote = [];
        if ($assinante['perdidos'] > 0) {
            $lote[] = json_encode(['event' => 'gap', 'data' => ['lost' => $assinante['perdidos']]], JSON_THROW_ON_ERROR);
            $assinante['perdidos'] = 0;
        }
        for ($i = 0; $i < 8 && !$assinante['fila']->isEmpty(); ++$i) {
            $json = $assinante['fila']->dequeue();
            $assinante['bytes'] -= strlen($json);
            $lote[] = $json;
        }
        return $lote;
    }
}
