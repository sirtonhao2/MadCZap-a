<?php
declare(strict_types=1);

namespace App\Controller\Component;

use App\Model\Entity\Sessao;
use App\Model\Table\SessoesTable;
use App\Service\GerenciadorSessoes;
use DomainException;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Exception\HttpNotFoundException;

final class SessaoComponent
{
    public function __construct(
        private readonly SessoesTable $tabela,
        private readonly GerenciadorSessoes $gerenciador
    ) {
    }

    public function criar(string $corpo): array
    {
        $dados = $corpo === '' ? new \stdClass() : json_decode($corpo);
        if (!$dados instanceof \stdClass || array_diff(array_keys((array) $dados), ['nome'])) {
            throw new DomainException('Envie um objeto JSON com o campo opcional nome.');
        }
        $nome = property_exists($dados, 'nome') ? $dados->nome : 'WhatsApp';
        if (!is_string($nome) || trim($nome) === '' || !preg_match('/^.{1,100}$/usD', $nome) || preg_match('/\p{Cc}/u', $nome)) {
            throw new DomainException('O nome deve ter entre 1 e 100 caracteres válidos.');
        }
        $sessao = $this->tabela->criar(trim($nome));
        $this->gerenciador->iniciar($sessao->uuid);

        return $this->resumo($sessao);
    }

    public function listar(): array
    {
        $resultado = [];
        foreach ($this->tabela->find()->orderBy(['criada_em' => 'ASC', 'uuid' => 'ASC']) as $sessao) {
            $resultado[] = $this->resumo($sessao);
        }
        return $resultado;
    }

    public function buscar(ServerRequestInterface $request, string $uuid): Sessao
    {
        return $this->tabela->buscar($uuid) ?? throw new HttpNotFoundException($request);
    }

    public function iniciar(Sessao $sessao): array
    {
        $this->gerenciador->iniciar($sessao->uuid);
        return $this->resumo($sessao);
    }

    public function parar(Sessao $sessao): array
    {
        $this->tabela->definirRetomada($sessao->uuid, false);
        $this->gerenciador->obter($sessao->uuid)?->solicitarParada();
        return $this->resumo($sessao);
    }

    public function resumo(Sessao $sessao): array
    {
        $ativa = $this->gerenciador->obter($sessao->uuid);
        $url = '/sessoes/' . $sessao->uuid;
        return $sessao->resumo() + [
            'estado' => $ativa?->estado() ?? 'inativa',
            'qr_disponivel' => $ativa?->qrAtual() !== null,
            'url_sessao' => $url,
            'url_qrcode' => $url . '/qrcode',
        ];
    }

    public function contaAtiva(string $uuid): ?array
    {
        return $this->gerenciador->obter($uuid)?->conta();
    }
}
