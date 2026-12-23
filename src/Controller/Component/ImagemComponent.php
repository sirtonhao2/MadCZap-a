<?php
declare(strict_types=1);

namespace App\Controller\Component;

use DomainException;
use MVO\Media\MediaMetadata;

final class ImagemComponent extends MidiaComponent
{
    protected function formatar(string $bytes, string $mime, ?string $nome, array $dados): array
    {
        $dimensoes = MediaMetadata::probe($bytes, 'image');
        $pixels = ($dimensoes['width'] ?? 0) * ($dimensoes['height'] ?? 0);
        if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true) || $pixels < 1 || $pixels > 20000000) {
            throw new DomainException('Use JPEG, PNG ou WebP com até 20 megapixels.');
        }
        return ['type' => 'image', 'mimetype' => $mime] + $dimensoes;
    }
}
