<?php
declare(strict_types=1);

namespace App\Service;

use App\Model\Entity\Envio;
use Closure;
use DomainException;
use OverflowException;
use Throwable;

/** Estado por processo, sem dados da mensagem em claro e sem escrita em disco. */
final class IdempotenciaEnvios
{
    private const LIMITE = 4096;
    private array $registros = [];

    /** @param Closure(string):?Envio $buscar */
    public function executar(string $uuid, string $chave, string $assinatura, Closure $buscar, Closure $enfileirar): array
    {
        $agora = hrtime(true);
        $automatica = $chave === '';
        $indice = $uuid . ($automatica ? ':auto:' . $assinatura : ':chave:' . hash('sha256', $chave));
        $registro = $this->registros[$indice] ?? null;
        if ($registro !== null && ($registro['id'] === null || $registro['expira'] > $agora)) {
            if (!hash_equals($registro['assinatura'], $assinatura)) {
                throw new DomainException('Chave já usada com outro conteúdo ou destino.', 409);
            }
            if ($registro['id'] === null) { throw new OverflowException('A mesma operação ainda está sendo aceita.'); }
            $envio = $buscar($registro['id']);
            if ($envio !== null) { return [$envio, false]; }
        }
        unset($this->registros[$indice]);
        if (count($this->registros) >= self::LIMITE) {
            foreach ($this->registros as $k => $item) {
                if ($item['id'] !== null && $item['expira'] <= $agora) { unset($this->registros[$k]); }
            }
            if (count($this->registros) >= self::LIMITE) { throw new OverflowException('Limite temporário de operações.'); }
        }
        $this->registros[$indice] = ['id' => null, 'expira' => null, 'assinatura' => $assinatura];
        try {
            $envio = $enfileirar();
        } catch (Throwable $erro) {
            unset($this->registros[$indice]);
            throw $erro;
        }
        $this->registros[$indice] = ['id' => $envio->id, 'assinatura' => $assinatura,
            'expira' => hrtime(true) + ($automatica ? 5 : 900) * 1000000000];
        return [$envio, true];
    }
}
