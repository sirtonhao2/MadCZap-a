<?php
declare(strict_types=1);

namespace App\Controller\Component;

use App\Model\Entity\Sessao;
use App\Service\GerenciadorSessoes;
use MVO\Auth\QrCode;

final class QrCodeComponent
{
    public function __construct(private readonly GerenciadorSessoes $gerenciador)
    {
    }

    public function gerar(Sessao $sessao, bool $terminal): ?array
    {
        $ativa = $this->gerenciador->obter($sessao->uuid);
        $qr = $ativa?->qrAtual();
        if ($qr === null) {
            return null;
        }

        $imagem = $terminal ? QrCode::terminal($qr['conteudo'], false) : QrCode::svg($qr['conteudo']);
        $atual = $ativa->qrAtual();
        if ($atual === null || $atual['conteudo'] !== $qr['conteudo']) {
            return null;
        }

        return ['imagem' => $imagem, 'segundos' => $atual['segundos']];
    }
}
