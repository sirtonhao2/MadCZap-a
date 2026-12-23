<?php
declare(strict_types=1);

namespace App\Controller;

use App\Service\AcessoPainel;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class SairController extends AppController
{
    public function __construct(private readonly AcessoPainel $acesso) {}

    public function __invoke(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        if ($request->getHeaderLine('Origin') !== $this->acesso->origin) {
            return $response->withStatus(403);
        }
        $this->acesso->sair($request->getCookieParams()[AcessoPainel::COOKIE] ?? null);
        return $response->withStatus(204)->withHeader('Set-Cookie', $this->acesso->cookie(''))->withHeader('Cache-Control', 'no-store');
    }
}
