<?php
declare(strict_types=1);

namespace App\Service;

use Closure;
use MVO\WaClient;

/** As duas operações permitidas ao consumidor da fila, isoláveis nos testes. */
final readonly class CanalMensagens
{
    public function __construct(public Closure $enviar, public Closure $consultar)
    {
    }

    public static function doCliente(WaClient $cliente): self
    {
        return new self($cliente->sendMessage(...), $cliente->getMessageStatus(...));
    }
}
