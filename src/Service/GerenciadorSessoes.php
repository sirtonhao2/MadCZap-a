<?php
declare(strict_types=1);

namespace App\Service;

use App\Model\Table\EnviosTable;
use App\Model\Table\SessoesTable;
use Closure;
use RuntimeException;
use Swoole\Coroutine;
use Throwable;

final class GerenciadorSessoes
{
    /** @var array<string, SessaoAtiva> */
    private array $ativas = [];
    private SessoesTable $tabela;

    private EnviosTable $envios;
    private int $limiteFila;
    private ?FluxoWebSocket $fluxo = null;

    public function usarFluxo(FluxoWebSocket $fluxo): void { $this->fluxo = $fluxo; }

    public function usarTabelas(SessoesTable $tabela, EnviosTable $envios, int $limiteFila): void
    {
        $this->tabela = $tabela;
        $this->envios = $envios;
        $this->limiteFila = $limiteFila;
    }

    public function restaurar(Closure $vinculada): void
    {
        $this->envios->finalizarPendentes();
        foreach ($this->tabela->paraRetomar() as $uuid) {
            try {
                if (!$vinculada($uuid)) {
                    $this->tabela->definirRetomada($uuid, false);
                    continue;
                }
                Terminal::evento($uuid, 'Restaurando sessão vinculada', $this->telemetria);
                $this->iniciar($uuid);
            } catch (Throwable $erro) {
                Terminal::evento($uuid, 'Falha na restauração (' . $erro::class . ')', $this->telemetria);
            }
        }
    }

    /** @param Closure(string):\MVO\WaClient $fabrica */
    public function __construct(
        private readonly Closure $fabrica,
        private readonly int $prazoPareamento = 180,
        private readonly ?Closure $criarCanal = null,
        private readonly ?Telemetria $telemetria = null
    ) {
    }

    public function obter(string $uuid): ?SessaoAtiva
    {
        return $this->ativas[$uuid] ?? null;
    }

    public function iniciar(string $uuid): SessaoAtiva
    {
        if (isset($this->ativas[$uuid])) {
            return $this->ativas[$uuid];
        }

        // Reserve o UUID antes de qualquer operação que possa suspender a corrotina.
        $this->telemetria?->ativar($uuid);
        $sessao = $this->ativas[$uuid] = new SessaoAtiva(
            $uuid, $this->tabela, new FilaEnvios($uuid, $this->envios, $this->limiteFila, $this->telemetria), $this->telemetria, $this->fluxo
        );
        try {
            $cid = Coroutine::create(function () use ($uuid, $sessao): void {
                try {
                    Coroutine::sleep(0.001);
                    $cliente = ($this->fabrica)($uuid);
                    $canal = $this->criarCanal === null
                        ? CanalMensagens::doCliente($cliente)
                        : ($this->criarCanal)($cliente);
                    $sessao->executar($cliente, $this->prazoPareamento, $canal);
                } catch (Throwable $erro) {
                    // A mensagem da exceção e o payload do cliente podem conter segredos.
                    Terminal::evento($uuid, 'Falha na sessão (' . $erro::class . ')', $this->telemetria);
                } finally {
                    $this->telemetria?->desativar($uuid);
                    unset($this->ativas[$uuid]);
                }
            });
            if ($cid === false) {
                throw new RuntimeException('Falha ao iniciar corrotina.');
            }
        } catch (Throwable $erro) {
            $this->telemetria?->desativar($uuid);
            unset($this->ativas[$uuid]);
            throw $erro;
        }

        return $sessao;
    }

    public function encerrarTodas(): void
    {
        foreach ($this->ativas as $sessao) {
            $sessao->solicitarParada();
        }
    }
}
