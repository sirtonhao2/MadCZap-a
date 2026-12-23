<?php
declare(strict_types=1);

namespace App\Controller;

use App\Controller\Component\SessaoComponent;
use App\Service\DiagnosticoSessao;
use Psr\Http\Message\{ResponseInterface, ServerRequestInterface};

final class ConsultarDetalhesSessaoController extends AppController
{
    public function __construct(private readonly SessaoComponent $sessoes, private readonly DiagnosticoSessao $diagnostico) {}

    public function __invoke(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $sessao = $this->sessoes->buscar($request, $args['uuid']);
        return $this->json($response, $this->urls($request, $this->sessoes->resumo($sessao)) + [
            'retomada_automatica' => (bool) $sessao->get('restaurar'),
        ] + $this->diagnostico->ler($sessao->uuid, $this->sessoes->contaAtiva($sessao->uuid)));
    }
}
