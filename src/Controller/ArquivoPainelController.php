<?php
declare(strict_types=1);

namespace App\Controller;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class ArquivoPainelController extends AppController
{
    private const TIPOS = ['painel.css' => 'text/css', 'painel.js' => 'text/javascript', 'alpine.min.js' => 'text/javascript'];

    public function __invoke(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $nome = $args['arquivo'];
        if (!isset(self::TIPOS[$nome])) {
            return $response->withStatus(404);
        }
        $response->getBody()->write((string) file_get_contents(dirname(__DIR__, 2) . '/webroot/' . $nome));
        return $response->withHeader('Content-Type', self::TIPOS[$nome] . '; charset=utf-8')
            ->withHeader('X-Content-Type-Options', 'nosniff')->withHeader('Cache-Control', 'no-cache');
    }
}
