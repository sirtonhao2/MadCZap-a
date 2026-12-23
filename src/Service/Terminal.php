<?php
declare(strict_types=1);

namespace App\Service;

final class Terminal
{
    /** Recebe descrições locais, nunca payloads do protocolo. */
    public static function evento(string $uuid, string $descricao, ?Telemetria $telemetria = null): void
    {
        printf("[%s] [%s] %s\n", date('H:i:s'), substr($uuid, 0, 8), $descricao);
        $telemetria?->evento($uuid, $descricao);
    }
}
