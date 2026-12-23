<?php
declare(strict_types=1);

use App\Application;
use App\Model\Storage;
use App\Service\GerenciadorSessoes;
use Swoole\Coroutine\Http\Client;
use Swoole\Coroutine\Http\Server;
use SwooleSlim\HttpBridge;
use function Swoole\Coroutine\go;
use function Swoole\Coroutine\run;

require dirname(__DIR__) . '/vendor/autoload.php';

function check(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

$path = tempnam(sys_get_temp_dir(), 'api-wal-');
check($path !== false, 'Falha na criação do arquivo de teste.');
try {
    $db = Storage::open($path);
    check((int) $db->execute('PRAGMA foreign_keys')->fetchColumn(0) === 1, 'Chaves estrangeiras');
    $db->execute('CREATE TABLE probe (id INTEGER PRIMARY KEY)');
    $db->execute('INSERT INTO probe DEFAULT VALUES');
    // Exercita a abertura de um banco da versão que persistia as chaves.
    $db->execute("INSERT INTO sessoes (uuid,nome,criada_em) VALUES ('local','Amostra','2026-01-01')");
    $db->execute('DROP TABLE envios');
    $db->execute('CREATE TABLE envios (id TEXT PRIMARY KEY, sessao_uuid TEXT NOT NULL REFERENCES sessoes(uuid), chave TEXT NOT NULL, assinatura TEXT NOT NULL, tipo TEXT NOT NULL, estado TEXT NOT NULL, criado_em TEXT NOT NULL, atualizado_em TEXT NOT NULL, UNIQUE(sessao_uuid,chave))');
    $db->execute("INSERT INTO envios VALUES ('envio-local','local','chave-antiga','assinatura-antiga','texto','entregue','2026-01-01','2026-01-02')");
    $db->getDriver()->disconnect();
    $db = Storage::open($path);
    $colunas = array_column($db->execute('PRAGMA table_info(envios)')->fetchAll('assoc'), 'name');
    check($colunas === ['id', 'sessao_uuid', 'tipo', 'estado', 'criado_em', 'atualizado_em'], 'Deduplicação removida do SQLite');
    check($db->execute('SELECT * FROM envios')->fetch('num') === ['envio-local', 'local', 'texto', 'entregue', '2026-01-01', '2026-01-02'], 'Migração preserva o histórico');
    $db->getDriver()->disconnect();
    $db = null;
    $db = new PDO('sqlite:' . $path);
    check($db->query('PRAGMA journal_mode')->fetchColumn() === 'wal', 'WAL persistente');
    check((int) $db->query('SELECT count(*) FROM probe')->fetchColumn() === 1, 'Persistência');
} finally {
    $db = null;
    unlink($path);
}

$socket = stream_socket_server('tcp://127.0.0.1:0');
check($socket !== false, 'Porta de teste indisponível.');
$port = (int) explode(':', stream_socket_get_name($socket, false))[1];
fclose($socket);

$failure = null;
$completed = false;
run(static function () use ($port, &$failure, &$completed): void {
    $dir = sys_get_temp_dir() . '/smoke-' . bin2hex(random_bytes(8));
    $app = Application::criar(['database' => $dir . '/api.sqlite', 'sessoes' => $dir], new GerenciadorSessoes(
        static fn() => throw new LogicException('O teste de saúde não deve conectar ao WhatsApp.')
    ));
    $server = new Server('127.0.0.1', $port);
    $server->set(['package_max_length' => App\Controller\Component\MidiaComponent::LIMITE_HTTP + 65536, 'upload_tmp_dir' => $dir]);
    $server->handle('/', new HttpBridge($app, "http://127.0.0.1:$port"));
    go(static function () use ($port, $server, $dir, &$failure, &$completed): void {
        Swoole\Coroutine::sleep(0.05);
        $client = new Client('127.0.0.1', $port);
        $client->set(['timeout' => 3]);
        try {
            foreach ([
                ['GET', '/health?test=1', 200],
                ['GET', '/inexistente', 404],
                ['POST', '/health', 405],
                ['GET', '/health', 200],
            ] as [$method, $url, $expected]) {
                $client->setMethod($method);
                check($client->execute($url), "Conexão HTTP em $url");
                check($client->statusCode === $expected, "$method $url esperava $expected, recebeu $client->statusCode");
                check(str_starts_with($client->headers['content-type'] ?? '', 'application/json'), 'Tipo da resposta');
                $data = json_decode($client->body, true, 16, JSON_THROW_ON_ERROR);
                if ($expected === 200) {
                    check($data === ['status' => 'ok'], 'JSON de /health');
                }
            }
            check($client->get('/sessoes') && $client->statusCode === 401, 'listagem sem token');
            $token = trim(file_get_contents($dir . '/api.token'));
            $client->setHeaders(['Authorization' => 'Bearer ' . $token, 'Content-Type' => 'application/json', 'Idempotency-Key' => 'local-1']);
            check($client->get('/sessoes') && $client->statusCode === 200, 'listagem autenticada');
            check(json_decode($client->body, true) === ['sessoes' => []], 'lista vazia');
            $db = Storage::open($dir . '/api.sqlite');
            $tabela = new App\Model\Table\SessoesTable(['connection' => $db]);
            $uuid = $tabela->criar('Inativa')->uuid;
            $db->getDriver()->disconnect();
            $rota = "/sessoes/$uuid/mensagens";
            $json = '{"tipo":"texto","destino":"12025550123","texto":"teste isolado"}';
            check($client->post($rota, $json) && $client->statusCode === 409, 'recusa de envio para sessão inativa');
            check(str_contains($client->headers['cache-control'] ?? '', 'no-store'), 'resposta privada');
            check($client->get($rota . '/inexistente') && $client->statusCode === 404, 'consulta de envio inexistente');
            // A validação da mídia antecede a recusa 409 da sessão inativa.
            $client->setHeaders(['Authorization' => 'Bearer ' . $token, 'Idempotency-Key' => 'upload-1']);
            $client->addData('abc', 'arquivo', 'text/plain', 'indevido.txt');
            check($client->post('/sessoes', ['nome' => 'indevida']) && $client->statusCode === 415,
                'multipart não cria sessão por engano');
            $client->addData(str_repeat('M', 3 * 1024 * 1024), 'arquivo', 'text/plain', 'exemplo.txt');
            check($client->post($rota, ['tipo' => 'documento', 'destino' => '12025550123'])
                && $client->statusCode === 409, 'multipart HTTP de 3 MiB, status ' . $client->statusCode);
            foreach ([8388608 => 409, 8388609 => 413] as $tamanho => $esperado) {
                $client->addData(str_repeat('T', $tamanho), 'arquivo', 'text/plain', 'limite.txt');
                check($client->post($rota, ['tipo' => 'documento', 'destino' => '12025550123'])
                    && $client->statusCode === $esperado, "multipart $tamanho bytes, status $client->statusCode");
            }
            $client->setHeaders(['Authorization' => 'Bearer ' . $token, 'Content-Type' => 'application/json', 'Idempotency-Key' => 'json-1']);
            $json = json_encode([
                'tipo' => 'documento', 'destino' => '12025550123', 'nome_arquivo' => 'limite.txt',
                'base64' => base64_encode(str_repeat('T', 8388608)),
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            check($client->post($rota, $json) && $client->statusCode === 409, 'JSON de mídia de 8 MiB, status ' . $client->statusCode);
            $completed = true;
        } catch (Throwable $error) {
            $failure = $error;
        } finally {
            $client->close();
            $server->shutdown();
        }
    });
    try {
        $server->start();
    } finally {
        unset($app, $server);
        gc_collect_cycles();
        foreach (['api.token', 'api.sqlite-wal', 'api.sqlite-shm', 'api.sqlite'] as $file) {
            if (is_file($dir . '/' . $file)) {
                unlink($dir . '/' . $file);
            }
        }
        rmdir($dir);
    }
});
if ($failure !== null) {
    throw $failure;
}
check($completed, 'O servidor encerrou antes de concluir as verificações.');
echo "OK: SQLite WAL, Swoole, Slim, JSON, multipart, limites de mídia, HTTP 200/401/404/405/409/413/415 e reuso da conexão.\n";
