<?php
declare(strict_types=1);

use App\Application;
use App\Service\GerenciadorSessoes;
use MVO\WaClient;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Swoole\Coroutine;
use function Swoole\Coroutine\run;

require dirname(__DIR__) . '/vendor/autoload.php';
require __DIR__ . '/Suporte/TransporteLocal.php';

function verificar(bool $ok, string $caso): void
{
    if (!$ok) {
        throw new RuntimeException('Falha em ' . $caso);
    }
}

function aguardar(Closure $pronto, string $caso): void
{
    $limite = microtime(true) + 4;
    while (!$pronto()) {
        verificar(microtime(true) < $limite, $caso);
        Coroutine::sleep(0.01);
    }
}

umask(0077);
$dir = sys_get_temp_dir() . '/teste-sessoes-' . bin2hex(random_bytes(10));
$config = ['database' => $dir . '/api.sqlite', 'sessoes' => $dir . '/sessoes'];
$transportes = [];
$clientes = [];
$gerenciador = new GerenciadorSessoes(static function (string $uuid) use (&$transportes, &$clientes, $config): WaClient {
    $peer = new TransporteLocal();
    $transportes[$uuid][] = $peer;
    $cliente = new WaClient(
        sessionId: $uuid,
        authDirectory: dirname($config['database']),
        sessionFactory: static fn() => $peer,
        wallClock: static fn() => $peer->agora,
        autoReconnect: false
    );
    $clientes[$uuid] = WeakReference::create($cliente);
    return $cliente;
}, 15);
$app = Application::criar($config, $gerenciador);
$token = file_get_contents($config['sessoes'] . '/api.token');
$api = static function (
    string $metodo, string $url, int $codigo, string $json = '', bool $autorizar = true, string $aceitar = '*/*'
) use ($app, $token): ResponseInterface {
    $req = (new ServerRequestFactory())->createServerRequest($metodo, 'http://127.0.0.1' . $url);
    $req = $req->withHeader('Accept', $aceitar);
    if ($autorizar) {
        $req = $req->withHeader('Authorization', 'Bearer ' . $token);
    }
    if ($json !== '') {
        $req = $req->withHeader('Content-Type', 'application/json');
        $req->getBody()->write($json);
    }
    $resp = $app->handle($req);
    verificar($resp->getStatusCode() === $codigo, "$metodo $url esperava $codigo, recebeu " . $resp->getStatusCode());
    return $resp;
};

$falha = null;
try {
    run(static function () use ($api, &$transportes, &$clientes, $config, $gerenciador, &$falha): void {
        try {
            $api('POST', '/sessoes', 401, '{}', false);
            $api('POST', '/sessoes', 422, '{"nome":" "}');
            $api('POST', '/sessoes', 422, '{"uuid":"../fora"}');
            $api('GET', '/sessoes/invalida', 404);
            $criar = static function (string $nome) use ($api): array {
                $resp = $api('POST', '/sessoes', 201, json_encode(['nome' => $nome], JSON_THROW_ON_ERROR));
                $dados = json_decode((string) $resp->getBody(), true, 16, JSON_THROW_ON_ERROR);
                verificar($dados['nome'] === $nome && !$dados['qr_disponivel'], 'criação assíncrona');
                verificar($resp->getHeaderLine('Location') === $dados['url_sessao'], 'Location');
                return $dados;
            };
            $a = $criar('Atendimento A');
            $b = $criar('Atendimento B');
            $idA = $a['uuid'];
            $idB = $b['uuid'];
            verificar($idA !== $idB, 'UUIDs independentes');
            $api('GET', $a['url_qrcode'], 401, '', false);
            $api('GET', $a['url_qrcode'], 202);
            $api('POST', $a['url_sessao'] . '/iniciar', 202);
            aguardar(static function () use (&$transportes, $idA, $idB): bool {
                return isset($transportes[$idA][0]->cid, $transportes[$idB][0]->cid);
            }, 'abertura das corrotinas');
            $primeira = $transportes[$idA][0];
            $segunda = $transportes[$idB][0];
            verificar($primeira->cid > 0 && $segunda->cid > 0 && $primeira->cid !== $segunda->cid, 'corrotinas distintas');
            verificar(count($transportes[$idA]) === 1, 'reutilização por UUID');
            verificar($primeira->identidade !== $segunda->identidade, 'identidades independentes');
            $segunda->liberado = true;
            aguardar(static fn() => $gerenciador->obter($idB)?->qrAtual() !== null, 'B não espera A');
            $api('GET', $a['url_qrcode'], 202);
            $qrB = $api('GET', $b['url_qrcode'], 200);
            verificar($qrB->getHeaderLine('Content-Type') === 'image/svg+xml', 'SVG');
            verificar(str_contains($qrB->getHeaderLine('Cache-Control'), 'no-store'), 'sem cache');
            verificar((int) $qrB->getHeaderLine('X-QR-Expira-Em') > 0, 'validade');
            $terminal = $api('GET', $b['url_qrcode'], 200, aceitar: 'text/plain');
            verificar(str_contains((string) $terminal->getBody(), '█'), 'visualização no terminal');
            $primeira->liberado = true;
            aguardar(static fn() => $gerenciador->obter($idA)?->qrAtual() !== null, 'QR de A');
            $svgA = (string) $api('GET', $a['url_qrcode'], 200)->getBody();
            verificar(str_contains($svgA, '<svg') && $svgA !== (string) $qrB->getBody(), 'QRs diferentes');
            $primeira->agora += 21;
            Coroutine::sleep(0.06);
            verificar($svgA !== (string) $api('GET', $a['url_qrcode'], 200)->getBody(), 'rotação do QR');
            $info = json_decode((string) $api('GET', $a['url_sessao'], 200)->getBody(), true);
            verificar(array_keys($info) === ['uuid','nome','criada_em','estado','qr_disponivel','url_sessao','url_qrcode'], 'campos públicos');
            $api('POST', $a['url_sessao'] . '/parar', 202);
            $api('GET', $a['url_qrcode'], 409);
            aguardar(static fn() => !$primeira->aberto, 'parada de A');
            verificar($segunda->aberto, 'B continua conectada');
            $api('GET', $b['url_qrcode'], 200);
            $api('POST', $a['url_sessao'] . '/iniciar', 202);
            aguardar(static function () use (&$transportes, $idA): bool {
                return isset($transportes[$idA][1]->cid);
            }, 'retomada');
            verificar($primeira->identidade === $transportes[$idA][1]->identidade, 'identidade preservada');
            $pdo = new PDO('sqlite:' . $config['database']);
            verificar($pdo->query('PRAGMA journal_mode')->fetchColumn() === 'wal', 'WAL único');
            verificar((int) $pdo->query("SELECT count(DISTINCT session) FROM mvo_kv WHERE namespace='auth'")->fetchColumn() === 2, 'duas identidades no mesmo banco');
            $raiz = dirname($config['database']);
            $aStore = new MVO\Store\SqliteStore("$raiz/$idA/state.sqlite", $idA);
            $bStore = new MVO\Store\SqliteStore("$raiz/$idB/state.sqlite", $idB);
            $aStore->set('teste', 'mesma', "A\0");
            $bStore->set('teste', 'mesma', "B\0");
            verificar($aStore->get('teste','mesma') === "A\0" && $bStore->get('teste','mesma') === "B\0", 'valores binários isolados');
            $aStore->close();
            $bStore->close();
            verificar(glob($raiz . '/*/*.sqlite') === [], 'nenhum banco individual');
            $retomar = static fn() => $pdo->query('SELECT uuid FROM sessoes WHERE restaurar = 1')->fetchAll(PDO::FETCH_COLUMN);
            verificar($retomar() === [], 'QR pendente não restaura');
            $clientes[$idB]->get()->emitEvent('connection', ['state' => 'connected']);
            verificar($retomar() === [$idB], 'marcar sessão conectada');
            $gerenciador->encerrarTodas();
            aguardar(static fn() => !$gerenciador->obter($idB) && !$gerenciador->obter($idA), 'parada da API');
            verificar($retomar() === [$idB], 'parada preserva preferência');
            $gerenciador->restaurar(static fn(string $uuid) => $uuid === $idB);
            aguardar(static function () use (&$transportes, $idB): bool {
                return isset($transportes[$idB][1]->cid);
            }, 'restauração automática');
            verificar(!$gerenciador->obter($idA) && $segunda->identidade === $transportes[$idB][1]->identidade, 'restaurar somente identidade selecionada');
            $api('POST', $b['url_sessao'] . '/parar', 202);
            verificar($retomar() === [], 'parada manual desativa retomada');
            unset($retomar, $pdo);
        } catch (Throwable $erro) {
            $falha = $erro;
        } finally {
            $gerenciador->encerrarTodas();
        }
    });
    if ($falha !== null) {
        throw $falha;
    }
    echo "OK: acesso, UUIDs, duas corrotinas, QR, rotação, isolamento, retomada e WAL.\n";
} finally {
    unset($api, $app, $gerenciador);
    gc_collect_cycles();
    // Diretório aleatório criado exclusivamente para este teste.
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $item) {
        $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }
    rmdir($dir);
}
