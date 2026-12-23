<?php
declare(strict_types=1);

namespace App\Controller\Component;

use App\Model\Entity\Envio;
use App\Model\Table\EnviosTable;
use App\Service\GerenciadorSessoes;
use App\Service\IdempotenciaEnvios;
use DomainException;
use MVO\Service\RecipientResolver;

final readonly class MensagemComponent
{
    public function __construct(
        private EnviosTable $envios,
        private GerenciadorSessoes $gerenciador,
        private TextoComponent $texto,
        private LocalizacaoComponent $localizacao,
        private ImagemComponent $imagem,
        private AudioComponent $audio,
        private VideoComponent $video,
        private DocumentoComponent $documento,
        private IdempotenciaEnvios $idempotencia = new IdempotenciaEnvios()
    ) {
    }

    public function buscar(string $uuid, string $id): ?Envio
    {
        return $this->envios->buscar($uuid, $id);
    }

    /** @return array{0:Envio,1:bool} Registro e indicador de nova aceitação. */
    public function solicitar(string $uuid, string $chave, array $dados): array
    {
        if ($chave !== '' && !preg_match('/^[A-Za-z0-9._:-]{1,128}$/D', $chave)) {
            throw new DomainException('Informe uma Idempotency-Key válida por operação.', 400);
        }
        $numero = $dados['destino'] ?? null;
        if (!is_string($numero) || !preg_match('/^\+?[1-9][0-9]{6,14}$/D', $numero)) {
            throw new DomainException('Informe destino como texto com DDI e número, sem espaços.');
        }
        $destino = RecipientResolver::normalize($numero);
        $tipo = $dados['tipo'] ?? null;
        unset($dados['destino'], $dados['tipo']);
        $conteudo = match ($tipo) {
            'texto' => $this->texto->preparar($dados),
            'localizacao' => $this->localizacao->preparar($dados),
            'imagem' => $this->imagem->preparar($dados),
            'audio' => $this->audio->preparar($dados),
            'video' => $this->video->preparar($dados),
            'documento' => $this->documento->preparar($dados),
            default => throw new DomainException('Use texto, localizacao, imagem, audio, video ou documento.'),
        };

        // Normalizar antes da comparação permite repetir a mesma requisição com outra ordem dos campos.
        $identidade = $conteudo;
        if (isset($conteudo['media'])) {
            $hash = hash_init('sha256');
            $tamanho = hash_update_stream($hash, $conteudo['media']);
            if ($tamanho !== fstat($conteudo['media'])['size'] || !rewind($conteudo['media'])) {
                throw new \RuntimeException('Falha ao verificar a mídia.');
            }
            $identidade['media'] = hash_final($hash);
        }
        $assinatura = hash('sha256', json_encode([$destino, $identidade], JSON_THROW_ON_ERROR));
        return $this->idempotencia->executar($uuid, $chave, $assinatura,
            fn(string $id) => $this->envios->buscar($uuid, $id),
            function () use ($uuid, $tipo, $destino, $conteudo): Envio {
                $ativa = $this->gerenciador->obter($uuid);
                if ($ativa?->estado() !== 'conectada') {
                    throw new DomainException('A sessão precisa estar conectada.', 409);
                }
                return $ativa->enfileirar($tipo, $destino, $conteudo);
            });
    }
}
