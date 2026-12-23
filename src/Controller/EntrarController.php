<?php
declare(strict_types=1);

namespace App\Controller;

use App\Service\AcessoPainel;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class EntrarController extends AppController
{
    public function __construct(private readonly AcessoPainel $acesso) {}

    public function __invoke(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $response = $response->withHeader('Cache-Control', 'no-store');
        if ($request->getHeaderLine('Origin') !== $this->acesso->origin) {
            return $this->json($response, ['erro' => 'Origem inválida. Abra o endereço local indicado no terminal.'], 403);
        }
        $body = $request->getBody();
        $dados = json_decode($body->read(1025), true);
        if (!$body->eof() || !is_array($dados) || !is_string($dados['usuario'] ?? null) || !is_string($dados['senha'] ?? null)
            || strlen($dados['usuario']) > 128 || strlen($dados['senha']) > 72 || str_contains($dados['senha'], "\0")) {
            return $this->json($response, ['erro' => 'Informe usuário e senha válidos.'], 400);
        }
        $token = $this->acesso->autenticar($dados['usuario'], $dados['senha']);
        if ($token === null) {
            return $this->json($response->withHeader('Retry-After', '60'), ['erro' => 'Muitas tentativas. Aguarde um minuto.'], 429);
        }
        if ($token === false) {
            return $this->json($response, ['erro' => 'Usuário ou senha inválidos.'], 401);
        }
        $this->acesso->sair($request->getCookieParams()[AcessoPainel::COOKIE] ?? null);
        return $this->json($response->withHeader('Set-Cookie', $this->acesso->cookie($token)), ['autenticado' => true]);
    }
}
