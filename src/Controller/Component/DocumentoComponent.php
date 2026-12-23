<?php
declare(strict_types=1);

namespace App\Controller\Component;

use DomainException;

final class DocumentoComponent extends MidiaComponent
{
    protected function formatar(string $bytes, string $mime, ?string $nome, array $dados): array
    {
        if ($nome === null) {
            throw new DomainException('Informe nome_arquivo ou envie um arquivo com nome no multipart.');
        }
        $extensao = strtolower(pathinfo($nome, PATHINFO_EXTENSION));
        if ($extensao === 'pdf' && $mime !== 'application/pdf') {
            throw new DomainException('O arquivo enviado não foi reconhecido como PDF.');
        }
        if ($mime === 'text/plain' && $extensao === 'csv') {
            $mime = 'text/csv';
        }
        return ['type' => 'document', 'fileName' => $nome, 'title' => $nome, 'mimetype' => $mime];
    }
}
