<?php
declare(strict_types=1);

namespace App\Model\Entity;

use Cake\ORM\Entity;

final class Envio extends Entity
{
    public function resumo(): array
    {
        return [
            'id' => $this->id,
            'sessao_uuid' => $this->sessao_uuid,
            'tipo' => $this->tipo,
            'estado' => $this->estado,
            'criado_em' => $this->criado_em,
            'atualizado_em' => $this->atualizado_em,
            'url_mensagem' => '/sessoes/' . $this->sessao_uuid . '/mensagens/' . $this->id,
        ];
    }
}
