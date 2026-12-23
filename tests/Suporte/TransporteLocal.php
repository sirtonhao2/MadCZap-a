<?php
declare(strict_types=1);

use MVO\Protocol\BinaryNode;
use MVO\Transport\NodeSession;
use Swoole\Coroutine;

/** Só o transporte é simulado. O WaClient processa os eventos e grava o SQLite real. */
final class TransporteLocal implements NodeSession
{
    public bool $liberado = false;
    public bool $aberto = false;
    public string $identidade;
    public int $cid;
    public float $agora = 1000.0;
    private bool $enviado = false;

    public function start(string $staticPrivate, string $staticPublic, string $clientPayload): string
    {
        $this->cid = Coroutine::getCid();
        $this->identidade = hash('sha256', $staticPublic);
        $this->aberto = true;
        return str_repeat('T', 32);
    }

    public function sendNode(BinaryNode $node): void
    {
    }

    public function receiveNode(float $timeoutSeconds = 1.0): ?BinaryNode
    {
        Coroutine::sleep(0.005);
        if ($this->enviado || !$this->liberado) {
            return null;
        }
        $this->enviado = true;
        return new BinaryNode('iq', ['from' => 's.whatsapp.net', 'type' => 'set', 'id' => 'teste'], [
            new BinaryNode('pair-device', [], [
                new BinaryNode('ref', [], 'teste-1'),
                new BinaryNode('ref', [], 'teste-2'),
            ]),
        ]);
    }

    public function close(): void
    {
        $this->aberto = false;
    }
}
