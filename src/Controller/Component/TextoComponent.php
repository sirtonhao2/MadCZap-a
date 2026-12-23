<?php
declare(strict_types=1);

namespace App\Controller\Component;

use DomainException;
use MVO\Message\MessageCodec;

final class TextoComponent
{
    public function preparar(array $dados): array
    {
        $texto = $dados['texto'] ?? null;
        if (array_diff(array_keys($dados), ['texto']) || !is_string($texto) || !preg_match('/\S/u', $texto)) {
            throw new DomainException('Envie somente o campo texto com uma mensagem não vazia.');
        }
        try {
            MessageCodec::text($texto);
        } catch (\InvalidArgumentException) {
            throw new DomainException('O texto deve ter até 65.536 bytes em UTF-8.');
        }
        return ['type' => 'text', 'text' => $texto];
    }
}
