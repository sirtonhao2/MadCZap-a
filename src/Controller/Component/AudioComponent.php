<?php
declare(strict_types=1);

namespace App\Controller\Component;

use DomainException;

final class AudioComponent extends MidiaComponent
{
    protected const CAMPOS = ['voz'];

    protected function formatar(string $bytes, string $mime, ?string $nome, array $dados): array
    {
        $voz = array_key_exists('voz', $dados) ? $dados['voz'] : false;
        if (is_string($voz) && isset($dados['arquivo'])) {
            $voz = match ($voz) {
                'true', '1' => true,
                'false', '0' => false,
                default => null,
            };
        }
        if (!is_bool($voz)) {
            throw new DomainException('O campo voz deve ser booleano.');
        }
        $opus = str_starts_with($bytes, 'OggS') && str_contains(substr($bytes, 0, 100), 'OpusHead');
        if ($voz && !$opus) {
            throw new DomainException('Uma mensagem de voz requer áudio OGG com codec Opus.');
        }
        $tipo = $opus ? 'audio/ogg; codecs=opus' : match ($mime) {
            'audio/mpeg', 'audio/ogg', 'audio/aac', 'audio/mp4', 'audio/flac', 'audio/wav' => $mime,
            'audio/x-m4a' => 'audio/mp4',
            'audio/x-wav' => 'audio/wav',
            'audio/x-hx-aac-adts', 'audio/x-aac' => 'audio/aac',
            'audio/x-flac' => 'audio/flac',
            default => throw new DomainException('Formato de áudio não reconhecido.'),
        };
        return ['type' => $voz ? 'ptt' : 'audio', 'mimetype' => $tipo, 'ptt' => $voz];
    }
}
