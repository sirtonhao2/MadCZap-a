<?php
declare(strict_types=1);

namespace App\Controller\Component;

use DomainException;

final class VideoComponent extends MidiaComponent
{
    protected function formatar(string $bytes, string $mime, ?string $nome, array $dados): array
    {
        if (!in_array($mime, ['video/mp4', 'video/quicktime', 'video/webm', 'video/3gpp'], true)) {
            throw new DomainException('Use um vídeo MP4, MOV, WebM ou 3GP.');
        }
        return ['type' => 'video', 'mimetype' => $mime];
    }
}
