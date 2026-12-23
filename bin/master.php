<?php
declare(strict_types=1);

use App\Application;
use App\Controller\Component\MidiaComponent;
use App\Model\Storage;
use App\Service\ClienteWhatsapp;
use App\Service\GerenciadorSessoes;
use App\Service\{AcessoPainel, PoliticaAcesso, Telemetria};
use Swoole\Coroutine\Http\Server;
use SwooleSlim\HttpBridge;
use SwooleSlim\WebSocketEventos;
use SwooleSlim\WebSocketSessao;
use Swoole\Timer;
use function Swoole\Coroutine\run;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__);
try {
    if (!extension_loaded('swoole') || !class_exists(Server::class)) {
        throw new RuntimeException('Requer Swoole 6.3+ com Coroutine HTTP. No Windows, use iniciar.bat.');
    }
    if (!is_file($root . '/vendor/autoload.php')) {
        throw new RuntimeException('Execute composer install com o PHP da API.');
    }
    require $root . '/vendor/autoload.php';
    try {
        Dotenv\Dotenv::createUnsafeImmutable($root)->safeLoad();
    } catch (Throwable) {
        throw new RuntimeException('Não foi possível carregar o .env. Verifique o formato sem compartilhar o arquivo.');
    }
    $config = require $root . '/configs/app.php';
    umask(0077);
    $diretorio = dirname($config['database']);
    $controle = $diretorio . '/parar-' . $config['port'] . '-';
    if ($argc === 2 && preg_match('/^--parar=([1-9][0-9]{0,9})$/D', $argv[1], $match)) {
        if (!touch($controle . $match[1])) {
            throw new RuntimeException('Falha ao solicitar parada.');
        }
        return;
    }
    if ($argc > 2 || ($argc === 2 && !in_array($argv[1], ['--check', '--emitir-jwt'], true))) {
        throw new InvalidArgumentException('Uso: php inciar.php [--check | --parar=PID | --emitir-jwt]');
    }
    if (($argv[1] ?? '') === '--emitir-jwt') {
        echo PoliticaAcesso::criar($config['sessoes'], 'jwt', jwt: $config['jwt'])->emitir(), PHP_EOL;
        return;
    }
    if (PHP_OS_FAMILY === 'Windows' && function_exists('sapi_windows_cp_set')) {
        sapi_windows_cp_set(65001);
    }
    $origin = $config['origin'];
    $usuario = getenv('APP_ADMIN_USER') ?: 'admin';
    $senha = getenv('APP_ADMIN_PASSWORD');
    $senha = $senha === false ? 'admin' : $senha;
    if ($senha === '' || strlen($senha) > 72 || strlen($usuario) > 128) {
        throw new InvalidArgumentException('Credenciais do painel inválidas. Use senha de 1 a 72 bytes.');
    }
    $wsAtivo = getenv('APP_WEBSOCKET') !== '0';
    if (!$config['loopback'] && (strlen($senha) < 12 || in_array(strtolower($senha), ['admin', 'troque-esta-senha'], true)
        || $config['auth_api'] === 'none' || ($wsAtivo && $config['auth_ws'] === 'none'))) {
        throw new InvalidArgumentException('Para escutar na rede, configure uma senha própria de pelo menos 12 bytes e autenticação bearer ou jwt na API e no WebSocket habilitado.');
    }
    // Reserve antes de criar/verificar o banco e o token. Também protege as migrações em --check.
    $trava = Storage::reservar($diretorio);
    $painel = new AcessoPainel($origin, $usuario, $senha);
    $telemetria = new Telemetria();
    $cliente = new ClienteWhatsapp($diretorio, $telemetria);
    $gerenciador = new GerenciadorSessoes($cliente->criar(...), $config['prazo_pareamento'], telemetria: $telemetria);
    $app = Application::criar($config, $gerenciador, $painel, $telemetria);
    $politicaWs = !$wsAtivo ? null : PoliticaAcesso::criar(
        $config['sessoes'], $config['auth_ws'], $config['bearer'], $config['jwt']
    );

    if (($argv[1] ?? '') === '--check') {
        printf("PHP %s | Swoole %s | Slim %s | SQLite WAL OK\n", PHP_VERSION, swoole_version(), Slim\App::VERSION);
        return;
    }

    $bridge = new HttpBridge($app, $origin);
    $eventos = new WebSocketEventos($painel, $telemetria);
    $socketSessao = $politicaWs === null ? null : new WebSocketSessao($app->websocket, $origin, $politicaWs, !$config['loopback']);
    run(static function () use ($config, $origin, $bridge, $gerenciador, $cliente, $controle, $eventos, $telemetria, $socketSessao): void {
        $server = new Server($config['host'], $config['port']);
        $server->set([
            'package_max_length' => MidiaComponent::LIMITE_HTTP + 65536,
            'upload_tmp_dir' => dirname($config['database']),
        ]);
        $server->handle('/', static function ($request, $response) use ($bridge, $socketSessao): void {
            $handler = $socketSessao !== null && str_starts_with($request->server['request_uri'] ?? '', WebSocketSessao::PREFIXO)
                ? $socketSessao : $bridge;
            $handler($request, $response);
        });
        $server->handle('/api/v1/events', $eventos);
        $pid = getmypid();
        $sinal = $controle . $pid;
        if (is_file($sinal)) {
            unlink($sinal);
        }
        printf("Painel em %s/ | Escuta %s:%d | PID %d | SQLite WAL\n", $origin, $config['host'], $config['port'], $pid);
        $telemetria->amostrar();
        $metricas = Timer::tick(5000, $telemetria->amostrar(...));
        $timer = Timer::tick(400, static function () use ($server, $sinal, $eventos, $socketSessao): void {
            clearstatcache(true, $sinal);
            if (is_file($sinal)) {
                unlink($sinal);
                echo "Parando API e preservando as sessões vinculadas.", PHP_EOL;
                $eventos->encerrar();
                $socketSessao?->encerrar();
                $server->shutdown();
            }
        });
        $inicio = Timer::after(20, static fn() => $gerenciador->restaurar($cliente->vinculada(...)));
        try {
            if (!$server->start()) {
                throw new RuntimeException('Não foi possível iniciar o servidor.');
            }
        } finally {
            $eventos->encerrar();
            $socketSessao?->encerrar();
            Timer::clear($metricas);
            Timer::clear($timer);
            if (Timer::exists($inicio)) {
                Timer::clear($inicio);
            }
            $gerenciador->encerrarTodas();
        }
    });
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
}
