<?php
declare(strict_types=1);

use App\Application;
use App\Model\Storage;
use App\Model\Table\SessoesTable;
use App\Service\{AcessoPainel, GerenciadorSessoes, Telemetria};
use MVO\Auth\CredentialStore;
use Swoole\Coroutine;
use Swoole\Coroutine\Http\{Client, Server};
use SwooleSlim\{HttpBridge, WebSocketEventos};
use function Swoole\Coroutine\run;

require dirname(__DIR__) . '/vendor/autoload.php';

function conferir(bool $valor, string $caso): void
{
    if (!$valor) { throw new RuntimeException($caso); }
}

$sock = stream_socket_server('tcp://127.0.0.1:0');
conferir(is_resource($sock), 'Porta de teste');
$port = (int) explode(':', stream_socket_get_name($sock, false))[1];
fclose($sock);
$origin = "http://127.0.0.1:$port";
$dir = sys_get_temp_dir() . '/wa-painel-' . bin2hex(random_bytes(8));
$acesso = new AcessoPainel($origin, 'admin', 'admin');
$telemetria = new Telemetria();
$telemetria->amostrar();
$gerente = new GerenciadorSessoes(static fn() => throw new LogicException('Sem conexão real.'));
$app = Application::criar(['database' => $dir . '/api.sqlite', 'sessoes' => $dir], $gerente, $acesso, $telemetria);
$db = Storage::open($dir . '/api.sqlite');
$uuid = (new SessoesTable(['connection' => $db]))->criar('Amostra local')->uuid;
$db->getDriver()->disconnect();
$store = new CredentialStore($dir, $uuid);
$credenciais = CredentialStore::fresh();
$store->save(array_replace($credenciais, ['registered' => true, 'meJid' => '12025550123:2@s.whatsapp.net', 'webVersion' => '2.3000.1000000001']));
$impressao = hash('sha256', $credenciais['identityKeyPair']['public']);
$store->close();
unset($store, $credenciais);
$telemetria->ativar($uuid);
$telemetria->fila($uuid, 1, 1024, 256);
$telemetria->contar($uuid, 'ws_rx_bytes', 2048);
$telemetria->contar($uuid, 'io_fila_operacoes', 3);
usleep(10000);
$telemetria->amostrar();
$outro = '2de9fd27-4532-4532-8532-453223458776';
$falha = null;
run(static function () use ($app, $telemetria, $acesso, $origin, $port, $uuid, $outro, $impressao, &$falha): void {
    $server = new Server('127.0.0.1', $port);
    $ws = new WebSocketEventos($acesso, $telemetria);
    $server->handle('/', new HttpBridge($app, $origin));
    $server->handle('/api/v1/events', $ws);
    Coroutine::create(static function () use ($server, $ws, $telemetria, $origin, $port, $uuid, $outro, $impressao, &$falha): void {
        Coroutine::sleep(0.04);
        $http = new Client('127.0.0.1', $port);
        $socket = new Client('127.0.0.1', $port);
        $completo = new Client('127.0.0.1', $port);
        $http->set(['timeout' => 3]);
        $socket->set(['timeout' => 3, 'websocket_mask' => true]);
        $completo->set(['timeout' => 3, 'websocket_mask' => true]);
        try {
            conferir($http->get('/') && $http->statusCode === 200 && str_contains($http->body, 'Entrar no painel'), 'Página de login');
            conferir($http->get('/assets/painel.js') && $http->statusCode === 200, 'Asset do painel');
            conferir($http->get('/api/v1/sessions') && $http->statusCode === 401, 'Sessões v1 protegidas');
            conferir($http->get('/api/v1/metrics') && $http->statusCode === 401, 'Métricas protegidas');
            conferir($http->get("/api/v1/sessions/$uuid/details") && $http->statusCode === 401, 'Detalhes protegidos');
            conferir($http->get('/api/v1/health') && $http->statusCode === 200, 'Health v1');
            $http->setHeaders(['Content-Type' => 'application/json', 'Origin' => 'http://origem.invalida']);
            $login = '{"usuario":"admin","senha":"admin"}';
            conferir($http->post('/api/v1/auth/login', $login) && $http->statusCode === 403, 'Login valida origem');
            $http->setHeaders(['Content-Type' => 'application/json', 'Origin' => $origin]);
            conferir($http->post('/api/v1/auth/login', '{"usuario":"admin","senha":"errada"}') && $http->statusCode === 401, 'Senha incorreta');
            conferir($http->post('/api/v1/auth/login', $login) && $http->statusCode === 200, 'Login inicial');
            $cookie = implode(';', $http->set_cookie_headers ?? []);
            conferir(str_contains($cookie, 'HttpOnly') && str_contains($cookie, 'SameSite=Strict'), 'Atributos do cookie');
            conferir(preg_match('/wa_painel=([a-f0-9]{64})/', $cookie, $m) === 1, 'Cookie do painel');
            $headers = ['Cookie' => 'wa_painel=' . $m[1], 'Origin' => $origin, 'Content-Type' => 'application/json'];
            $http->setHeaders($headers);
            conferir($http->get('/') && str_contains($http->body, 'Visão geral'), 'Dashboard autenticado');
            conferir($http->get('/api/v1/sessions') && json_decode($http->body, true)['sessoes'][0]['url_qrcode'] === "/api/v1/sessions/$uuid/qr", 'Links versionados');
            conferir($http->get('/api/v1/metrics') && isset(json_decode($http->body, true)['processo']['php_bytes']), 'Métricas autenticadas');
            $medicao = json_decode($http->body, true)['sessoes'][$uuid] ?? [];
            conferir(($medicao['fila_ram_bytes_estimados'] ?? null) === 256 && ($medicao['io_fila_por_s'] ?? 0) > 0
                && ($medicao['ws_bytes_por_s'] ?? 0) > 0 && array_key_exists('ram_bytes', $medicao) && $medicao['ram_bytes'] === null, 'Métricas atribuíveis à sessão');
            conferir($http->get("/api/v1/sessions/$uuid/details") && $http->statusCode === 200, 'Detalhes da sessão');
            $detalhe = json_decode($http->body, true);
            conferir($detalhe['conta']['telefone'] === '+12025550123' && $detalhe['conta']['versao_web'] === '2.3000.1000000001'
                && $detalhe['chaves']['impressao_identidade'] === $impressao && $detalhe['chaves']['estado'] === 'vinculadas', 'Projeção do vínculo salvo');
            conferir(count($detalhe['chaves']) === 7 && !str_contains($http->body, 'advSecretKey') && !str_contains($http->body, 'private'), 'Sem exportação de credenciais');
            conferir($http->get("/api/v1/sessions/$outro/details") && $http->statusCode === 404, 'Detalhes restritos à sessão cadastrada');
            conferir($http->get('/sessoes') && $http->statusCode === 401, 'Cookie não substitui Bearer no legado');
            $anonimo = new Client('127.0.0.1', $port);
            $anonimo->setHeaders(['Origin' => $origin]);
            conferir($anonimo->get('/api/v1/events') && $anonimo->statusCode === 401, 'Eventos exigem cookie: ' . $anonimo->statusCode);
            $anonimo->close();
            $http->setHeaders($headers + ['Idempotency-Key' => 'teste-painel']);
            conferir($http->post("/api/v1/sessions/$uuid/send", '{"tipo":"texto","destino":"12025550123","texto":"teste"}') && $http->statusCode === 409, 'Rota send funciona sem enviar para sessão inativa');
            $socket->setHeaders($headers);
            $telemetria->evento($outro, 'Não deve aparecer');
            $telemetria->evento($uuid, 'Evento local 1');
            conferir($socket->upgrade("/api/v1/events?session=$uuid"), 'Upgrade WebSocket');
            $frame = $socket->recv(2);
            $lote = $frame instanceof Swoole\WebSocket\Frame ? json_decode($frame->data, true) : null;
            conferir(($lote['cursor'] ?? 0) === 2 && array_column($lote['eventos'], 'evento') === ['Evento local 1'], 'WebSocket filtra UUID: ' . json_encode($frame));
            Coroutine::sleep(0.7);
            $telemetria->evento($uuid, 'Evento local 2');
            $frame = $socket->recv(2);
            $lote = $frame instanceof Swoole\WebSocket\Frame ? json_decode($frame->data, true) : null;
            conferir(array_column($lote['eventos'] ?? [], 'evento') === ['Evento local 2'], 'WebSocket continua ativo depois de timeout');
            $completo->setHeaders($headers);
            conferir($completo->upgrade("/api/v1/events?session=$uuid&after=3&details=1"), 'Upgrade WebSocket com detalhes');
            $completo->recv(2);
            $telemetria->evento($uuid, 'Mensagem processada', ['texto' => 'Conteúdo visível', 'destino' => '12025550123', 'token' => 'NÃO DEVE SAIR']);
            $frame = $completo->recv(2);
            $lote = $frame instanceof Swoole\WebSocket\Frame ? json_decode($frame->data, true) : null;
            $json = json_decode($lote['eventos'][0]['json'] ?? '', true);
            conferir($json === ['texto' => 'Conteúdo visível', 'destino' => '12025550123'], 'Logs completos incluem conteúdo sem credencial');
            $frame = $socket->recv(2);
            $lote = $frame instanceof Swoole\WebSocket\Frame ? json_decode($frame->data, true) : null;
            conferir(isset($lote['eventos'][0]) && !isset($lote['eventos'][0]['json']), 'Payload não sai no modo comum');
            conferir($http->post('/api/v1/auth/logout', '{}') && $http->statusCode === 204, 'Logout');
            $http->setHeaders($headers);
            conferir($http->get('/api/v1/metrics') && $http->statusCode === 401, 'Cookie revogado');
            $frame = $socket->recv(2);
            conferir(!$frame || $frame->opcode === SWOOLE_WEBSOCKET_OPCODE_CLOSE, 'WebSocket revogado');
        } catch (Throwable $erro) {
            $falha = $erro;
        } finally {
            $completo->close();
            $socket->close();
            $http->close();
            $ws->encerrar();
            $server->shutdown();
        }
    });
    $server->start();
});
unset($app, $gerente, $db);
gc_collect_cycles();
foreach (['api.token', 'api.sqlite-wal', 'api.sqlite-shm', 'api.sqlite'] as $arquivo) {
    if (is_file($dir . '/' . $arquivo)) { unlink($dir . '/' . $arquivo); }
}
rmdir($dir . '/' . $uuid);
rmdir($dir);
if ($falha !== null) { throw $falha; }
echo "OK: painel, login, proteção, rotas v1, métricas, WebSocket por sessão e logout.\n";
