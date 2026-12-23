<?php
declare(strict_types=1);

use App\Application;
use App\Model\Storage;
use App\Model\Table\SessoesTable;
use App\Service\{CanalMensagens, GerenciadorSessoes, PoliticaAcesso};
use MVO\WaClient;
use Swoole\Coroutine;
use Swoole\Coroutine\Http\{Client, Server};
use SwooleSlim\{HttpBridge, WebSocketSessao};

require dirname(__DIR__) . '/vendor/autoload.php';
require __DIR__ . '/Suporte/TransporteLocal.php';

function testar(bool $ok, string $caso): void { if (!$ok) { throw new RuntimeException($caso); } }
function receber(Client $socket, Closure $aceitar): array
{
    $ate = hrtime(true) + 3000000000;
    do {
        $frame = $socket->recv(0.45);
        if (!$frame instanceof Swoole\WebSocket\Frame || $frame->opcode !== SWOOLE_WEBSOCKET_OPCODE_TEXT) { continue; }
        $json = json_decode($frame->data, true, 32, JSON_THROW_ON_ERROR);
        if ($aceitar($json)) { return $json; }
    } while (hrtime(true) < $ate);
    throw new RuntimeException('Frame esperado não recebido.');
}

$dir = sys_get_temp_dir() . '/wa-ws-' . bin2hex(random_bytes(8));
$reserva = stream_socket_server('tcp://127.0.0.1:0');
testar(is_resource($reserva), 'Porta de teste');
$port = (int) explode(':', stream_socket_get_name($reserva, false))[1];
fclose($reserva);
$origin = "http://127.0.0.1:$port";
$falha = null;
try {
    Coroutine\run(static function () use ($dir, $port, $origin, &$falha): void {
        $cliente = null; $envios = 0;
        $gerente = new GerenciadorSessoes(static function (string $uuid) use ($dir, &$cliente): WaClient {
            $peer = new TransporteLocal();
            $peer->liberado = true;
            return $cliente = new WaClient(sessionId: $uuid, authDirectory: $dir, sessionFactory: static fn() => $peer, autoReconnect: false);
        }, 20, static function (WaClient $ignoravel) use (&$envios): CanalMensagens {
            return new CanalMensagens(static function (string $destino, array $conteudo) use (&$envios): array {
                ++$envios;
                return ['id' => $conteudo['messageId'], 'status' => 'server_ack'];
            }, static fn(string $id) => null);
        });
        $app = Application::criar(['database' => $dir . '/api.sqlite', 'sessoes' => $dir . '/tokens'], $gerente);
        $db = Storage::open($dir . '/api.sqlite');
        $tabela = new SessoesTable(['connection' => $db]);
        $uuid = $tabela->criar('A')->uuid; $outro = $tabela->criar('B')->uuid;
        $db->getDriver()->disconnect();
        $root = new HttpBridge($app, $origin);
        $ws = new WebSocketSessao($app->websocket, $origin);
        $politicaJwt = PoliticaAcesso::criar($dir, 'jwt', jwt: bin2hex(random_bytes(32)));
        $wsJwt = new WebSocketSessao($app->websocket, $origin, $politicaJwt);
        $server = new Server('127.0.0.1', $port);
        $server->handle('/', static function ($req, $res) use ($root, $ws, $wsJwt, $outro): void {
            if ($req->server['request_uri'] === WebSocketSessao::PREFIXO . $outro) { $wsJwt($req, $res); return; }
            (str_starts_with($req->server['request_uri'], WebSocketSessao::PREFIXO) ? $ws : $root)($req, $res);
        });
        Coroutine::create(static function () use ($server, $port, $origin, $dir, $gerente, $uuid, $outro, $ws, $wsJwt, $politicaJwt, $app, &$cliente, &$envios, &$falha): void {
            Coroutine::sleep(0.05);
            $socket = new Client('127.0.0.1', $port); $http = new Client('127.0.0.1', $port);
            $socket->set(['timeout' => 2, 'websocket_mask' => true]); $http->set(['timeout' => 2]);
            $rota = '/api/websocket/' . $uuid;
            try {
                $rotaJwt = WebSocketSessao::PREFIXO . $outro;
                testar($http->get($rotaJwt) && $http->statusCode === 401, 'WebSocket protegido exige token');
                $clienteJwt = new Client('127.0.0.1', $port);
                try {
                    $clienteJwt->set(['timeout' => 2, 'websocket_mask' => true]);
                    $clienteJwt->setHeaders(['Authorization' => 'Bearer ' . $politicaJwt->emitir()]);
                    testar($clienteJwt->upgrade($rotaJwt), 'Upgrade com JWT');
                    testar(receber($clienteJwt, static fn($x) => ($x['event'] ?? '') === 'status')['data']['uuid'] === $outro, 'JWT opera no UUID esperado');
                } finally { $clienteJwt->close(); }
                testar($http->get('/api/websocket/nao-existe') && $http->statusCode === 404, 'UUID obrigatório e cadastrado');
                testar($http->get($rota) && $http->statusCode === 426, 'Upgrade obrigatório');
                $http->setHeaders(['Origin' => 'http://site-invalido.test']);
                testar($http->get($rota) && $http->statusCode === 403, 'Bloqueia navegador de outra origem');
                testar($socket->upgrade($rota), 'Upgrade só com o UUID, sem token');
                testar(receber($socket, static fn($x) => ($x['event'] ?? '') === 'status')['data']['estado'] === 'inativa', 'Estado automático');
                $pedir = static function (string $id, string $acao, array $dados = []) use ($socket): array {
                    testar($socket->push(json_encode(['id' => $id, 'action' => $acao] + $dados, JSON_THROW_ON_ERROR)), 'Envia comando WS');
                    return receber($socket, static fn($x) => ($x['id'] ?? null) === $id);
                };
                testar($pedir('cruzado', 'status', ['uuid' => $outro])['status'] === 400, 'Não permite trocar o UUID do socket');
                testar($pedir('iniciar', 'start')['status'] === 202, 'Inicia sessão via WS');
                $qr = receber($socket, static fn($x) => ($x['event'] ?? '') === 'qr' && $x['status'] === 200);
                testar(str_contains($qr['data']['svg'], '<svg') && $qr['data']['expiresIn'] > 0, 'QR renderizado por evento');
                testar($pedir('consultar-qr', 'qr')['status'] === 200, 'QR por comando');
                $cliente->emitEvent('connection', ['state' => 'connected']);
                $app->websocket->fluxo->publicar($outro, 'message', ['text' => 'isolada']);
                $cliente->emitEvent('message', ['type' => 'text', 'text' => 'mensagem simulada']);
                $evt = receber($socket, static fn($x) => ($x['event'] ?? '') === 'message');
                testar($evt['data']['text'] === 'mensagem simulada', 'Mensagem recebida por sessão');
                $corpo = ['tipo' => 'texto', 'destino' => '12025550123', 'texto' => 'envio simulado'];
                $retorno = $pedir('envio', 'send', ['idempotencyKey' => 'teste-ws', 'data' => $corpo]);
                testar($retorno['status'] === 202, 'Envio entra na fila');
                $id = $retorno['data']['id'];
                $token = trim(file_get_contents($dir . '/tokens/api.token'));
                $http->setHeaders(['Origin' => $origin, 'Content-Type' => 'application/json', 'Authorization' => 'Bearer ' . $token, 'Idempotency-Key' => 'teste-ws']);
                testar($http->post("/api/v1/sessions/$uuid/send", json_encode($corpo, JSON_THROW_ON_ERROR)) && $http->statusCode === 200, 'HTTP reaproveita o envio WS');
                testar(json_decode($http->body, true)['id'] === $id, 'Mesmo ID nos dois transportes');
                Coroutine::sleep(0.08);
                testar($pedir('consulta', 'message', ['messageId' => $id])['data']['estado'] === 'confirmada' && $envios === 1, 'Consulta e sem envio duplicado');
                $direto = ['texto' => 'sem ID nem chave'] + $corpo;
                testar($socket->push(json_encode($direto, JSON_THROW_ON_ERROR)), 'Envia os três campos diretamente');
                $automatico = receber($socket, static fn($x) => !isset($x['event']) && isset($x['status']));
                testar($automatico['status'] === 202 && !isset($automatico['id']), 'Sem ID de correlação e com ID de envio gerado');
                $repetido = $pedir('envio-direto', 'send', $direto);
                testar($repetido['status'] === 200 && $repetido['data']['id'] === $automatico['data']['id'], 'Deduplicação automática WS');
                $http->setHeaders(['Content-Type' => 'application/json', 'Authorization' => 'Bearer ' . $token]);
                testar($http->post("/api/v1/sessions/$uuid/send", json_encode($direto, JSON_THROW_ON_ERROR)) && $http->statusCode === 200, 'Deduplicação automática compartilhada com HTTP');
                testar(json_decode($http->body, true)['id'] === $automatico['data']['id'], 'Mesmo ID no retry automático');
                Coroutine::sleep(0.08);
                testar($envios === 2, 'Uma tentativa por operação');
                testar($pedir('parar', 'stop')['status'] === 202, 'Parada via WS');
            } catch (Throwable $erro) {
                $falha = $erro;
            } finally {
                $socket->close(); $http->close(); $ws->encerrar(); $wsJwt->encerrar(); $gerente->encerrarTodas(); $server->shutdown();
            }
        });
        $server->start();
    });
    if ($falha !== null) { throw $falha; }
    echo "OK: WebSocket por UUID, acesso local, QR, mensagem recebida e mesma fila/idempotência do HTTP.\n";
} finally {
    gc_collect_cycles();
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $item) {
        $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }
    rmdir($dir);
}
