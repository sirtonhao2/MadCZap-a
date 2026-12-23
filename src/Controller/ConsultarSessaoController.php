<?php
declare(strict_types=1);

namespace App\Controller;

use App\Controller\Component\SessaoComponent;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class ConsultarSessaoController extends AppController
{
    public function __construct(private readonly SessaoComponent $sessoes)
    {
    }

    public function __invoke(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $sessao = $this->sessoes->buscar($request, $args['uuid']);
        return $this->json($response, $this->urls($request, $this->sessoes->resumo($sessao)), 200);
    }
}
