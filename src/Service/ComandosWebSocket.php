<?php
declare(strict_types=1);

namespace App\Service;

use App\Controller\{ConsultarMensagemController, ConsultarSessaoController, EnviarMensagemController, GerarQrCodeController, IniciarSessaoController, PararSessaoController};
use App\Controller\Component\{MensagemComponent, QrCodeComponent, SessaoComponent};
use App\Model\Table\SessoesTable;
use Slim\Exception\HttpException;
use Slim\Psr7\Factory\{ServerRequestFactory, StreamFactory};
use Slim\Psr7\Response;
use stdClass;

/** Adaptador interno para os mesmos controllers PSR-7 usados pelo HTTP. */
final class ComandosWebSocket
{
    private array $acoes;

    public function __construct(
        private readonly SessoesTable $tabela,
        private readonly GerenciadorSessoes $gerenciador,
        public readonly FluxoWebSocket $fluxo,
        SessaoComponent $sessoes, QrCodeComponent $qr, MensagemComponent $mensagens
    ) {
        $this->acoes = [
            'status' => new ConsultarSessaoController($sessoes),
            'start' => new IniciarSessaoController($sessoes),
            'stop' => new PararSessaoController($sessoes),
            'qr' => new GerarQrCodeController($sessoes, $qr),
            'send' => new EnviarMensagemController($sessoes, $mensagens),
            'message' => new ConsultarMensagemController($sessoes, $mensagens),
        ];
    }

    public function existe(string $uuid): bool { return $this->tabela->buscar($uuid) !== null; }

    public function progresso(string $uuid): array
    {
        $sessao = $this->gerenciador->obter($uuid);
        return [$sessao?->estado() ?? 'inativa', $sessao?->marcadorQr()];
    }

    public function executar(string $uuid, string $acao, stdClass $pedido): array
    {
        $controller = $this->acoes[$acao] ?? null;
        if ($controller === null) { return [400, ['error' => 'unknown_action']]; }
        $argumentos = ['uuid' => $uuid];
        $request = (new ServerRequestFactory())->createServerRequest(
            in_array($acao, ['send', 'start', 'stop'], true) ? 'POST' : 'GET',
            '/api/v1/sessions/' . $uuid
        );
        if ($acao === 'message') {
            $id = $pedido->messageId ?? null;
            if (!is_string($id)) { return [400, ['error' => 'message_id_required']]; }
            $argumentos['id'] = $id;
        }
        if ($acao === 'send') {
            $direto = array_diff_key((array) $pedido, array_flip(['action', 'id', 'idempotencyKey', 'data']));
            if (property_exists($pedido, 'data') && (!$pedido->data instanceof stdClass || $direto !== [])) {
                return [400, ['error' => 'use_flat_payload_or_data_object']];
            }
            $request = $request->withHeader('Content-Type', 'application/json');
            if (property_exists($pedido, 'idempotencyKey')) {
                if (!is_string($pedido->idempotencyKey) || !preg_match('/^[A-Za-z0-9._:-]{1,128}$/D', $pedido->idempotencyKey)) {
                    return [400, ['error' => 'invalid_idempotency_key']];
                }
                $request = $request->withHeader('Idempotency-Key', $pedido->idempotencyKey);
            }
            try {
                $json = json_encode($pedido->data ?? (object) $direto, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            } catch (\JsonException) {
                return [422, ['error' => 'invalid_message_data']];
            }
            $request = $request->withBody((new StreamFactory())->createStream($json));
        }
        try {
            $resposta = $controller($request, new Response(), $argumentos);
        } catch (HttpException $erro) {
            return [$erro->getCode(), ['error' => 'not_found']];
        }
        $status = $resposta->getStatusCode();
        $corpo = (string) $resposta->getBody();
        return [$status, $acao === 'qr' && $status === 200 ? [
            'svg' => $corpo, 'expiresIn' => (int) $resposta->getHeaderLine('X-QR-Expira-Em'),
        ] : json_decode($corpo, true, 32, JSON_THROW_ON_ERROR)];
    }
}
