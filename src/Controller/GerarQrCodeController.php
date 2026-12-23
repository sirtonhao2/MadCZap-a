<?php
declare(strict_types=1);

namespace App\Controller;

use App\Controller\Component\QrCodeComponent;
use App\Controller\Component\SessaoComponent;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class GerarQrCodeController extends AppController
{
    public function __construct(
        private readonly SessaoComponent $sessoes,
        private readonly QrCodeComponent $qrCode
    ) {
    }

    public function __invoke(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $sessao = $this->sessoes->buscar($request, $args['uuid']);
        $terminal = strtolower(trim($request->getHeaderLine('Accept'))) === 'text/plain';
        $qr = $this->qrCode->gerar($sessao, $terminal);
        if ($qr === null) {
            $estado = $this->sessoes->resumo($sessao)['estado'];
            $aguardar = in_array($estado, [
                'iniciando', 'conectando', 'reconectando', 'renovando_qr', 'aguardando_pareamento',
            ], true);
            return $aguardar
                ? $this->json($response, ['estado' => $estado], 202)->withHeader('Retry-After', '2')
                : $this->json($response, ['estado' => $estado, 'erro' => 'qr_indisponivel'], 409);
        }
        $response->getBody()->write($qr['imagem']);
        return $response->withHeader('Content-Type', $terminal ? 'text/plain; charset=utf-8' : 'image/svg+xml')
            ->withHeader('Vary', 'Accept')
            ->withHeader('Content-Security-Policy', "default-src 'none'; style-src 'unsafe-inline'; sandbox")
            ->withHeader('X-QR-Expira-Em', (string) $qr['segundos']);
    }
}
