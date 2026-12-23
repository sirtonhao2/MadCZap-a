<?php
declare(strict_types=1);

namespace App\Controller;

use App\Controller\Component\SessaoComponent;
use DomainException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class CriarSessaoController extends AppController
{
    public function __construct(private readonly SessaoComponent $sessoes)
    {
    }

    public function __invoke(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $corpo = (string) $request->getBody();
        $tipo = strtolower(trim(explode(';', $request->getHeaderLine('Content-Type'))[0]));
        if ($tipo === 'multipart/form-data' || ($corpo !== '' && $tipo !== 'application/json')) {
            return $this->json($response, ['erro' => 'Use application/json.'], 415);
        }
        try {
            $sessao = $this->sessoes->criar($corpo);
        } catch (DomainException $erro) {
            return $this->json($response, ['erro' => $erro->getMessage()], 422);
        }

        $sessao = $this->urls($request, $sessao);
        return $this->json($response, $sessao, 201)->withHeader('Location', $sessao['url_sessao']);
    }
}
