<?php
declare(strict_types=1);

namespace App\Model\Table;

use App\Model\Entity\Envio;
use Cake\ORM\Table;

final class EnviosTable extends Table
{
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->setTable('envios');
        $this->setPrimaryKey('id');
        $this->setEntityClass(Envio::class);
    }

    public function buscar(string $uuid, string $id): ?Envio
    {
        return $this->find()->where(['sessao_uuid' => $uuid, 'id' => $id])->first();
    }

    public function reservar(string $uuid, string $tipo): Envio
    {
        $agora = gmdate(DATE_ATOM);
        // O mesmo identificador segue para o outbox do MVO.
        $envio = new Envio([
            'id' => '3EB0' . strtoupper(bin2hex(random_bytes(9))),
            'sessao_uuid' => $uuid,
            'tipo' => $tipo,
            'estado' => 'na_fila',
            'criado_em' => $agora,
            'atualizado_em' => $agora,
        ]);
        $this->saveOrFail($envio);
        return $envio;
    }

    public function iniciar(string $uuid, string $id): bool
    {
        return $this->updateAll(
            ['estado' => 'enviando', 'atualizado_em' => gmdate(DATE_ATOM)],
            ['sessao_uuid' => $uuid, 'id' => $id, 'estado' => 'na_fila']
        ) === 1;
    }

    public function registrar(string $uuid, string $id, ?string $status): void
    {
        // Um ACK atrasado não deve rebaixar uma entrega ou leitura já registrada.
        [$estado, $anteriores] = match ($status) {
            'read', 'played' => ['lida', ['enviando', 'incerto', 'confirmada', 'entregue']],
            'delivered' => ['entregue', ['enviando', 'incerto', 'confirmada']],
            'server_ack' => ['confirmada', ['enviando', 'incerto']],
            'rejected' => ['recusada', ['enviando', 'incerto']],
            'not_executed' => ['nao_enviada', ['enviando']],
            default => ['incerto', ['enviando']],
        };
        $this->updateAll(
            ['estado' => $estado, 'atualizado_em' => gmdate(DATE_ATOM)],
            ['sessao_uuid' => $uuid, 'id' => $id, 'estado IN' => $anteriores]
        );
    }

    /** O corpo dos comandos só existe na fila em memória. Nunca reenfileirar uma tentativa. */
    public function finalizarPendentes(?string $uuid = null): void
    {
        $filtro = $uuid === null ? [] : ['sessao_uuid' => $uuid];
        foreach (['na_fila' => 'nao_enviada', 'enviando' => 'incerto'] as $de => $para) {
            $this->updateAll(
                ['estado' => $para, 'atualizado_em' => gmdate(DATE_ATOM)],
                $filtro + ['estado' => $de]
            );
        }
    }
}
