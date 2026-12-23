<?php
declare(strict_types=1);

namespace App\Service;

use MVO\Auth\CredentialStore;
use MVO\Media\MediaProcessor;
use MVO\Media\MediaTransfer;
use MVO\Transport\NoiseSession;
use MVO\WaClient;

final class ClienteWhatsapp
{
    public function __construct(private readonly string $diretorio, private readonly ?Telemetria $telemetria = null)
    {
    }

    public function vinculada(string $uuid): bool
    {
        $store = new CredentialStore($this->diretorio, $uuid);
        try {
            $dados = $store->load();
            return ($dados['registered'] ?? false) === true && !($dados['revoked'] ?? false);
        } finally {
            $store->close();
        }
    }

    public function criar(string $uuid): WaClient
    {
        return new WaClient(
            sessionId: $uuid,
            authDirectory: $this->diretorio,
            sessionFactory: function () use ($uuid): NoiseSession {
                // O WaClient já obteve o lock. Releia a identidade a cada reconexão.
                $store = new CredentialStore($this->diretorio, $uuid);
                try {
                    $dados = $store->load();
                    $chave = ($dados['registered'] ?? false) ? ($dados['serverStaticKey'] ?? null) : null;
                    $rota = $dados['routingInfo'] ?? null;
                } finally {
                    $store->close();
                    unset($dados);
                }
                $socket = new WebSocketCorrotina($uuid, $this->telemetria);
                $socket->connect();

                return new NoiseSession($socket, serverStaticKey: $chave, routingInfo: $rota);
            },
            mediaTransferFactory: fn(callable $consulta): MediaTransfer => new MediaTransfer(
                $consulta, new HttpMidia($uuid, $this->telemetria), processor: new MediaProcessor()
            ),
            autoConfirmPasskey: false
        );
    }
}
