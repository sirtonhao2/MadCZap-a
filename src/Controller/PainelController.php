<?php
declare(strict_types=1);

namespace App\Controller;

use App\Service\AcessoPainel;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class PainelController extends AppController
{
    public function __construct(private readonly AcessoPainel $acesso) {}

    public function __invoke(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $autenticado = $this->acesso->valido($request->getCookieParams()[AcessoPainel::COOKIE] ?? null);
        ob_start();
        try {
            require dirname(__DIR__, 2) . '/templates/painel.php';
            $response->getBody()->write((string) ob_get_contents());
        } finally {
            ob_end_clean();
        }
        $socketOrigin = str_starts_with($this->acesso->origin, 'https://')
            ? 'wss://' . substr($this->acesso->origin, 8) : 'ws://' . substr($this->acesso->origin, 7);
        return $response->withHeader('Content-Type', 'text/html; charset=utf-8')
            ->withHeader('Cache-Control', 'private, no-store')->withHeader('Referrer-Policy', 'no-referrer')
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('Content-Security-Policy', "default-src 'none'; script-src 'self'; style-src 'self' 'unsafe-inline'; connect-src 'self' " . $socketOrigin . "; img-src 'self'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'");
    }
}
