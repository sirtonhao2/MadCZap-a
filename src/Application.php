<?php
declare(strict_types=1);

namespace App;

use App\Controller\Component\AudioComponent;
use App\Controller\Component\DocumentoComponent;
use App\Controller\Component\ImagemComponent;
use App\Controller\Component\LocalizacaoComponent;
use App\Controller\Component\VideoComponent;
use App\Controller\Component\MensagemComponent;
use App\Controller\Component\QrCodeComponent;
use App\Controller\Component\TextoComponent;
use App\Controller\Component\SessaoComponent;
use App\Middleware\AutenticacaoLocal;
use App\Model\Storage;
use App\Model\Table\EnviosTable;
use App\Model\Table\SessoesTable;
use App\Service\GerenciadorSessoes;
use App\Service\{AcessoPainel, ComandosWebSocket, DiagnosticoSessao, FluxoWebSocket, PoliticaAcesso, Telemetria};
use Closure;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ResponseFactory;

final class Application implements RequestHandlerInterface
{
    public function __construct(private readonly Closure $routes, public readonly ?ComandosWebSocket $websocket = null)
    {
    }

    public static function criar(array $config, GerenciadorSessoes $gerenciador, ?AcessoPainel $painel = null, ?Telemetria $telemetria = null): self
    {
        $db = Storage::open($config['database']);
        $tabela = new SessoesTable(['connection' => $db]);
        $envios = new EnviosTable(['connection' => $db]);
        $gerenciador->usarTabelas($tabela, $envios, $config['limite_fila_envios'] ?? 32);
        $mensagens = new MensagemComponent(
            $envios, $gerenciador, new TextoComponent(), new LocalizacaoComponent(),
            new ImagemComponent(), new AudioComponent(), new VideoComponent(), new DocumentoComponent()
        );
        $sessoes = new SessaoComponent($tabela, $gerenciador);
        $qr = new QrCodeComponent($gerenciador);
        $auth = new AutenticacaoLocal(PoliticaAcesso::criar(
            $config['sessoes'], $config['auth_api'] ?? 'bearer', $config['bearer'] ?? '', $config['jwt'] ?? ''
        ), $painel);
        $diagnostico = new DiagnosticoSessao(dirname($config['database']));
        $rotas = require dirname(__DIR__) . '/configs/routes.php';

        $fluxo = new FluxoWebSocket();
        $gerenciador->usarFluxo($fluxo);
        return new self(static fn($app) => $rotas($app, $sessoes, $qr, $auth, $mensagens, $painel, $telemetria, $diagnostico),
            new ComandosWebSocket($tabela, $gerenciador, $fluxo, $sessoes, $qr, $mensagens));
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        // Os argumentos das rotas e os erros pertencem apenas a esta requisição.
        $app = AppFactory::create(new ResponseFactory());
        ($this->routes)($app);
        // O Swoole já leu o multipart. O controller decodifica o JSON uma vez, após autenticar.
        $app->addRoutingMiddleware();
        $errors = $app->addErrorMiddleware(false, true, false);
        $errors->getDefaultErrorHandler()->forceContentType('application/json');

        return $app->handle($request);
    }
}
