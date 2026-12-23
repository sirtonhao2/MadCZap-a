<?php
declare(strict_types=1);

namespace App\Controller;

use App\Controller\Component\MensagemComponent;
use App\Controller\Component\SessaoComponent;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Exception\HttpNotFoundException;

final class ConsultarMensagemController extends AppController
{
    public function __construct(
        private readonly SessaoComponent $sessoes,
        private readonly MensagemComponent $mensagens
    ) {
    }

    public function __invoke(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $sessao = $this->sessoes->buscar($request, $args['uuid']);
        $envio = $this->mensagens->buscar($sessao->uuid, $args['id']) ?? throw new HttpNotFoundException($request);
        return $this->json($response, $this->urls($request, $envio->resumo()));
    }
}
