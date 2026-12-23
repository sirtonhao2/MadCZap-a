<?php
declare(strict_types=1);

namespace App\Controller;

use App\Service\Telemetria;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class ConsultarMetricasController extends AppController
{
    public function __construct(private readonly Telemetria $telemetria) {}

    public function __invoke(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        return $this->json($response, $this->telemetria->resumo());
    }
}
