<?php
declare(strict_types=1);

namespace App\Model\Entity;

use Cake\ORM\Entity;

final class Sessao extends Entity
{
    protected array $_accessible = ['nome' => true];

    public function resumo(): array
    {
        return [
            'uuid' => $this->get('uuid'),
            'nome' => $this->get('nome'),
            'criada_em' => $this->get('criada_em'),
        ];
    }
}
