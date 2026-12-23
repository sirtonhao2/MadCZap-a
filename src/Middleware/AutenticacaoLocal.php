<?php
declare(strict_types=1);

namespace App\Middleware;

use App\Service\AcessoPainel;
use App\Service\PoliticaAcesso;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Response;

final class AutenticacaoLocal implements MiddlewareInterface
{
    public function __construct(private readonly PoliticaAcesso $politica, private readonly ?AcessoPainel $painel)
    {
    }

    public static function carregar(string $diretorio, ?AcessoPainel $painel = null): self
    {
        return new self(PoliticaAcesso::criar($diretorio), $painel);
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $origin = $request->getHeaderLine('Origin');
        $parametros = $request->getServerParams();
        $livre = $this->politica->modo === 'none';
        if ($livre && (!in_array($parametros['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)
            || ($origin !== '' && $origin !== $this->painel?->origin)
            || in_array($request->getHeaderLine('Sec-Fetch-Site'), ['cross-site', 'same-site'], true)
            || $request->getHeaderLine('Host') !== $request->getUri()->getAuthority())) {
            return $this->negar(403);
        }
        $bearer = $this->politica->aceita($request->getHeaderLine('Authorization'));
        $cookie = str_starts_with($request->getUri()->getPath(), '/api/v1/') && $this->painel !== null
            && $this->painel->valido($request->getCookieParams()[AcessoPainel::COOKIE] ?? null)
            && (in_array($request->getMethod(), ['GET', 'HEAD'], true)
                || $request->getHeaderLine('Origin') === $this->painel->origin);
        if (!$bearer && !$cookie) {
            return $this->negar(401)->withHeader('WWW-Authenticate', 'Bearer');
        }

        return $handler->handle($request->withoutHeader('Authorization'))
            ->withHeader('Cache-Control', 'private, no-store')
            ->withHeader('X-Content-Type-Options', 'nosniff');
    }

    private function negar(int $status): ResponseInterface
    {
        $response = new Response($status);
        $response->getBody()->write('{"erro":"nao_autorizado"}');
        return $response->withHeader('Content-Type', 'application/json')->withHeader('Cache-Control', 'no-store');
    }
}
