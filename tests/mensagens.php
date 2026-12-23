<?php
declare(strict_types=1);

use App\Application;
use App\Model\Storage;
use App\Model\Table\EnviosTable;
use App\Service\CanalMensagens;
use App\Service\GerenciadorSessoes;
use MVO\Message\ContentBuilder;
use MVO\Protocol\SchemaCodec;
use MVO\WaClient;
use Slim\Psr7\Factory\ServerRequestFactory;
use Swoole\Coroutine;
use function Swoole\Coroutine\run;

require dirname(__DIR__) . '/vendor/autoload.php';
require __DIR__ . '/Suporte/TransporteLocal.php';
require __DIR__ . '/Suporte/MidiasLocais.php';

function exigir(bool $ok, string $caso): void
{
    if (!$ok) {
        throw new RuntimeException('Falha em ' . $caso);
    }
}

function esperar(Closure $pronto, string $caso): void
{
    $limite = microtime(true) + 5;
    while (!$pronto()) {
        exigir(microtime(true) < $limite, $caso);
        Coroutine::sleep(0.01);
    }
}

umask(0077);
$dir = sys_get_temp_dir() . '/teste-envios-' . bin2hex(random_bytes(10));
$config = ['database' => $dir . '/api.sqlite', 'sessoes' => $dir . '/sessoes', 'limite_fila_envios' => 2];
$falha = null;
try {
    run(static function () use ($config, $dir, &$falha): void {
        $clientes = $transportes = $chamadas = $situacoes = [];
        $gerente = new GerenciadorSessoes(
            static function (string $uuid) use ($dir, &$clientes, &$transportes): WaClient {
                $peer = $transportes[$uuid] = new TransporteLocal();
                return $clientes[$uuid] = new WaClient(
                    sessionId: $uuid,
                    authDirectory: $dir,
                    sessionFactory: static fn() => $peer,
                    autoReconnect: false
                );
            },
            60,
            static function (WaClient $cliente) use (&$clientes, &$chamadas, &$situacoes): CanalMensagens {
                $uuid = array_search($cliente, $clientes, true);
                return new CanalMensagens(
                    static function (string $destino, array $conteudo) use (&$chamadas, $uuid): array {
                        $id = $conteudo['messageId'];
                        if (isset($conteudo['media'])) {
                            $conteudo = MidiasLocais::preparar($conteudo);
                        }
                        $bytes = ContentBuilder::build($conteudo, $destino)['bytes'];
                        $chamadas[] = [$uuid, Coroutine::getCid(), $destino, SchemaCodec::decode('Message', $bytes), $id];
                        if (($conteudo['text'] ?? '') === 'falha simulada') {
                            throw new RuntimeException('sem resposta');
                        }
                        return ['id' => $id, 'status' => 'server_ack'];
                    },
                    static function (string $id) use (&$situacoes): ?array {
                        return $situacoes[$id] ?? null;
                    }
                );
            }
        );
        try {
            $app = Application::criar($config, $gerente);
            $token = trim(file_get_contents($config['sessoes'] . '/api.token'));
            $api = static function (
                string $metodo, string $rota, int $codigo, array|string $corpo = [], string $chave = '',
                bool $autorizado = true, string $mime = 'application/json'
            ) use ($app, $token): array {
                $req = (new ServerRequestFactory())->createServerRequest($metodo, 'http://127.0.0.1' . $rota);
                if ($autorizado) {
                    $req = $req->withHeader('Authorization', 'Bearer ' . $token);
                }
                if ($chave !== '') {
                    $req = $req->withHeader('Idempotency-Key', $chave);
                }
                if ($metodo === 'POST') {
                    $req = $req->withHeader('Content-Type', $mime);
                    $req->getBody()->write(is_string($corpo) ? $corpo : json_encode($corpo, JSON_THROW_ON_ERROR));
                }
                $resp = $app->handle($req);
                exigir($resp->getStatusCode() === $codigo, "$metodo $rota esperava $codigo, recebeu " . $resp->getStatusCode());
                $dados = json_decode((string) $resp->getBody(), true, flags: JSON_THROW_ON_ERROR);
                if (isset($dados['url_mensagem'])) {
                    exigir(str_contains($resp->getHeaderLine('Cache-Control'), 'no-store'), 'cache privado');
                    exigir(!isset($dados['texto']) && !isset($dados['destino']) && !isset($dados['assinatura']), 'resposta mínima');
                    if ($metodo === 'POST') {
                        exigir($resp->getHeaderLine('Location') === $dados['url_mensagem'], 'URL de consulta');
                    }
                }
                return $dados;
            };

            $api('GET', '/sessoes', 401, autorizado: false);
            $a = $api('POST', '/sessoes', 201, ['nome' => 'A'])['uuid'];
            $b = $api('POST', '/sessoes', 201, ['nome' => 'B'])['uuid'];
            $ra = "/sessoes/$a/mensagens";
            $rb = "/sessoes/$b/mensagens";
            $texto = ['tipo' => 'texto', 'destino' => '+12025550123', 'texto' => 'Olá, mundo 🌎'];
            $local = ['tipo' => 'localizacao', 'destino' => '12025550123', 'latitude' => 0, 'longitude' => -35.2, 'nome' => 'Teste'];
            $api('POST', $ra, 401, $texto, 'teste', false);
            $api('POST', $ra, 409, $texto);
            $api('POST', $ra, 409, $texto, 'teste');
            $api('POST', $ra, 415, $texto, 'teste', true, 'text/plain');
            $api('POST', $ra, 400, '{', 'teste');
            $api('POST', $ra, 413, str_repeat('x', 524289), 'teste');
            foreach ([
                ['texto' => '   '], ['destino' => '123'], ['texto' => str_repeat('x', 65537)],
                ['destino' => 'status@broadcast'], ['tipo' => 'raw'], ['messageId' => 'injeção'],
            ] as $alteracoes) {
                $api('POST', $ra, 422, $alteracoes + $texto, 'teste');
            }
            $api('POST', $ra, 422, ['latitude' => 91] + $local, 'teste');
            $api('POST', $ra, 422, ['longitude' => '0'] + $local, 'teste');
            esperar(static function () use (&$transportes, $a, $b): bool {
                return isset($transportes[$a]->cid, $transportes[$b]->cid);
            }, 'transporte local');
            foreach ($clientes as $cliente) {
                $cliente->emitEvent('connection', ['state' => 'connected']);
            }
            $lista = $api('GET', '/sessoes', 200)['sessoes'];
            exigir(array_column($lista, 'estado') === ['conectada', 'conectada'], 'listagem');

            $uma = $api('POST', $ra, 202, $texto, 'op-1');
            exigir($uma['estado'] === 'na_fila', 'aceitação ainda sem confirmação');
            $repetida = $api('POST', $ra, 200, array_reverse($texto, true), 'op-1');
            exigir($uma['id'] === $repetida['id'], 'chave repetida');
            $api('POST', $ra, 409, $local, 'op-1');
            $duas = $api('POST', $ra, 202, $local, 'op-2');
            $api('POST', $ra, 429, $texto, 'op-3');
            $outra = $api('POST', $rb, 202, $texto, 'op-1');
            exigir($uma['id'] !== $outra['id'], 'chaves independentes por sessão');
            $api('GET', $rb . '/' . $uma['id'], 404);
            $api('GET', $uma['url_mensagem'], 401, autorizado: false);
            $estado = static fn(array $e) => $api('GET', $e['url_mensagem'], 200)['estado'];
            esperar(static fn() => $estado($duas) === 'confirmada' && $estado($outra) === 'confirmada', 'confirmação');
            exigir(count($chamadas) === 3, 'um envio por intenção');
            $porId = [];
            foreach ($chamadas as [$uuid, $cid, $destino, $proto, $id]) {
                exigir($cid === $transportes[$uuid]->cid && $cid !== Coroutine::getCid(), 'dono da conexão');
                exigir($destino === '12025550123@s.whatsapp.net', 'normalização');
                $porId[$id] = $proto;
            }
            exigir(array_search($uma['id'], array_keys($porId)) < array_search($duas['id'], array_keys($porId)), 'ordem FIFO');
            exigir($porId[$uma['id']]['extendedTextMessage']['text'] === $texto['texto'], 'texto preservado');
            exigir($porId[$duas['id']]['locationMessage']['degreesLongitude'] === -35.2, 'localização preservada');
            $situacoes[$uma['id']] = ['status' => 'delivered'];
            $clientes[$a]->emitEvent('message_receipt', ['id' => $uma['id'], 'type' => 'read']);
            esperar(static fn() => $estado($uma) === 'entregue', 'status validado pelo cliente');
            $situacoes[$uma['id']] = ['status' => 'read'];
            $clientes[$a]->emitEvent('message_receipt', ['id' => $uma['id']]);
            esperar(static fn() => $estado($uma) === 'lida', 'leitura');
            $situacoes[$uma['id']] = ['status' => 'server_ack'];
            $clientes[$a]->emitEvent('message_ack', ['id' => $uma['id']]);
            MidiasLocais::testar($api, $rb, $estado, $chamadas);
            $quantidade = count($chamadas);
            $incerto = $api('POST', $ra, 202, ['texto' => 'falha simulada'] + $texto, 'op-3');
            esperar(static fn() => $estado($incerto) === 'incerto', 'falha sem confirmação');
            exigir($estado($uma) === 'lida', 'ACK atrasado preserva leitura');
            $api('POST', $ra, 200, ['texto' => 'falha simulada'] + $texto, 'op-3');
            $pendente = $api('POST', $ra, 202, $texto, 'op-4');
            $api('POST', "/sessoes/$a/parar", 202);
            esperar(static fn() => !$gerente->obter($a), 'pausa');
            exigir($estado($pendente) === 'nao_enviada' && count($chamadas) === $quantidade + 1, 'sem reenvio nem envio depois da pausa');
            $api('POST', $ra, 409, $texto, 'op-5');
            $gerente->encerrarTodas();
            esperar(static fn() => !$gerente->obter($b), 'fim das duas corrotinas');

            $db = Storage::open($config['database']);
            $tabela = new EnviosTable(['connection' => $db]);
            $antes = $tabela->reservar($a, 'texto');
            $durante = $tabela->reservar($a, 'texto');
            $tabela->iniciar($a, $durante->id);
            $gerente->restaurar(static fn() => false);
            exigir($tabela->buscar($a, $antes->id)->estado === 'nao_enviada', 'cancelamento no reinício');
            exigir($tabela->buscar($a, $durante->id)->estado === 'incerto', 'interrupção em voo');
            $db->getDriver()->disconnect();
            $novo = new GerenciadorSessoes(static fn() => throw new LogicException('Conexão indevida.'));
            $app2 = Application::criar($config, $novo);
            $req = (new ServerRequestFactory())->createServerRequest('POST', 'http://127.0.0.1' . $ra)
                ->withHeader('Authorization', 'Bearer ' . $token)
                ->withHeader('Content-Type', 'application/json')
                ->withHeader('Idempotency-Key', 'op-3');
            $req->getBody()->write(json_encode(['texto' => 'falha simulada'] + $texto, JSON_THROW_ON_ERROR));
            $resp = $app2->handle($req);
            exigir($resp->getStatusCode() === 409, 'idempotência não sobrevive ao reinício');
            $consulta = (new ServerRequestFactory())->createServerRequest('GET', 'http://127.0.0.1' . $incerto['url_mensagem'])
                ->withHeader('Authorization', 'Bearer ' . $token);
            $salva = $app2->handle($consulta);
            exigir($salva->getStatusCode() === 200 && json_decode((string) $salva->getBody(), true)['estado'] === 'incerto', 'status persiste após reinício');
        } catch (Throwable $erro) {
            $falha = $erro;
        } finally {
            $gerente->encerrarTodas();
        }
    });
    if ($falha !== null) {
        throw $falha;
    }
    echo "OK: listagem, texto, localização, duas filas, idempotência, recibos, falha e reinício.\n";
} finally {
    gc_collect_cycles();
    if (is_dir($dir)) {
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($dir);
    }
}
