<?php
declare(strict_types=1);

namespace App\Controller;

use App\Controller\Component\MensagemComponent;
use App\Controller\Component\MidiaComponent;
use App\Controller\Component\SessaoComponent;
use DomainException;
use JsonException;
use OverflowException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class EnviarMensagemController extends AppController
{
    public function __construct(
        private readonly SessaoComponent $sessoes,
        private readonly MensagemComponent $mensagens
    ) {
    }

    public function __invoke(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $sessao = $this->sessoes->buscar($request, $args['uuid']);
        try {
            if ($request->hasHeader('Idempotency-Key') && $request->getHeaderLine('Idempotency-Key') === '') {
                throw new DomainException('Idempotency-Key vazia; omita o cabeçalho para usar o modo automático.', 400);
            }
            [$envio, $novo] = $this->mensagens->solicitar(
                $sessao->uuid, $request->getHeaderLine('Idempotency-Key'), $this->dados($request)
            );
        } catch (JsonException) {
            return $this->json($response, ['erro' => 'JSON inválido.'], 400);
        } catch (DomainException $erro) {
            return $this->json($response, ['erro' => $erro->getMessage()], $erro->getCode() ?: 422);
        } catch (OverflowException $erro) {
            return $this->json($response, ['erro' => $erro->getMessage()], 429)->withHeader('Retry-After', '2');
        }
        $dados = $this->urls($request, $envio->resumo());
        return $this->json($response, $dados, $novo ? 202 : 200)->withHeader('Location', $dados['url_mensagem']);
    }

    private function dados(ServerRequestInterface $request): array
    {
        $mime = strtolower(trim(explode(';', $request->getHeaderLine('Content-Type'))[0]));
        if ((int) $request->getHeaderLine('Content-Length') > MidiaComponent::LIMITE_HTTP) {
            throw new DomainException('Corpo da requisição muito grande.', 413);
        }
        if ($mime === 'multipart/form-data') {
            $campos = $request->getParsedBody();
            $arquivos = $request->getUploadedFiles();
            if (!is_array($campos) || array_keys($arquivos) !== ['arquivo']
                || !$arquivos['arquivo'] instanceof \Psr\Http\Message\UploadedFileInterface
                || array_key_exists('arquivo', $campos) || array_key_exists('base64', $campos)) {
                throw new DomainException('Envie um arquivo no campo arquivo do multipart.');
            }
            return $campos + $arquivos;
        }
        if ($mime !== 'application/json') {
            throw new DomainException('Use application/json ou multipart/form-data.', 415);
        }
        $corpo = (string) $request->getBody();
        $grande = strlen($corpo) > 524288;
        if (strlen($corpo) > MidiaComponent::LIMITE_HTTP) {
            throw new DomainException('Corpo da requisição muito grande.', 413);
        }
        try {
            $json = json_decode($corpo, false, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException $erro) {
            if ($grande) {
                throw new DomainException('JSON inválido acima do limite de 512 KiB.', 413);
            }
            throw $erro;
        }
        if (!$json instanceof \stdClass) {
            throw new DomainException('Envie um objeto JSON.');
        }
        if ($grande && !in_array($json->tipo ?? null, ['imagem', 'audio', 'video', 'documento'], true)) {
            throw new DomainException('Corpo maior que 512 KiB.', 413);
        }
        return (array) $json;
    }
}
