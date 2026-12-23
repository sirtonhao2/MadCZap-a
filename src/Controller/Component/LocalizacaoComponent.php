<?php
declare(strict_types=1);

namespace App\Controller\Component;

use DomainException;

final class LocalizacaoComponent
{
    public function preparar(array $dados): array
    {
        if (array_diff(array_keys($dados), ['latitude', 'longitude', 'nome', 'endereco'])) {
            throw new DomainException('Campo de localização desconhecido.');
        }
        $local = ['type' => 'location'];
        foreach (['latitude' => 90, 'longitude' => 180] as $campo => $limite) {
            $valor = $dados[$campo] ?? null;
            if ((!is_float($valor) && !is_int($valor)) || !is_finite($valor) || abs($valor) > $limite) {
                throw new DomainException("Informe $campo como número entre -$limite e $limite.");
            }
            $local[$campo] = (float) $valor;
        }
        foreach (['nome' => 'name', 'endereco' => 'address'] as $campo => $chave) {
            if (array_key_exists($campo, $dados)) {
                if (!is_string($dados[$campo]) || trim($dados[$campo]) === '' || strlen($dados[$campo]) > 512) {
                    throw new DomainException("Informe $campo com até 512 bytes.");
                }
                $local[$chave] = $dados[$campo];
            }
        }
        return $local;
    }
}
