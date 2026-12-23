<?php
declare(strict_types=1);

namespace App\Controller;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

abstract class AppController
{
    abstract public function __invoke(
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $args
    ): ResponseInterface;

    protected function json(ResponseInterface $response, array $data, int $status = 200): ResponseInterface
    {
        $response->getBody()->write(json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        return $response->withStatus($status)->withHeader('Content-Type', 'application/json');
    }

    protected function urls(ServerRequestInterface $request, array $dados): array
    {
        if (!str_starts_with($request->getUri()->getPath(), '/api/v1/')) {
            return $dados;
        }
        foreach (['url_sessao', 'url_qrcode', 'url_mensagem'] as $campo) {
            if (isset($dados[$campo])) {
                $dados[$campo] = str_replace(['/sessoes/', '/qrcode', '/mensagens/'], ['/api/v1/sessions/', '/qr', '/messages/'], $dados[$campo]);
            }
        }
        return $dados;
    }
}
