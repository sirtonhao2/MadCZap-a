<?php
declare(strict_types=1);

use App\Application;
use App\Model\Storage;
use App\Service\GerenciadorSessoes;

require dirname(__DIR__) . '/vendor/autoload.php';

function conferir(bool $resultado, string $caso): void
{
    if (!$resultado) { throw new RuntimeException($caso); }
}

$dir = sys_get_temp_dir() . '/wa-storage-' . bin2hex(random_bytes(10));
$config = ['database' => $dir . '/api.sqlite', 'sessoes' => $dir . '/sessoes'];
$gerente = new GerenciadorSessoes(static fn() => throw new LogicException('Sem conexão com WhatsApp.'));
$trava = null;
try {
    conferir(!file_exists($dir), 'O armazenamento começa ausente.');
    $trava = Storage::reservar($dir);
    $primeira = Application::criar($config, $gerente);
    $tokenPath = $config['sessoes'] . '/api.token';
    $token = file_get_contents($tokenPath);
    conferir(is_file($config['database']) && is_file($dir . '/api.lock') && preg_match('/^[a-f0-9]{64}$/D', (string) $token) === 1, 'Bootstrap criou o banco, a trava e o token.');
    $db = Storage::open($config['database']);
    $db->execute("INSERT INTO sessoes (uuid,nome,criada_em) VALUES ('local','Amostra','2026-01-01')");
    $db->getDriver()->disconnect();
    fclose($trava);
    $trava = Storage::reservar($dir);
    $segunda = Application::criar($config, $gerente);
    $db = Storage::open($config['database']);
    conferir(file_get_contents($tokenPath) === $token, 'O token existente foi preservado.');
    conferir($db->execute("SELECT nome FROM sessoes WHERE uuid='local'")->fetch('num') === ['Amostra'], 'O banco existente foi preservado.');
    $db->getDriver()->disconnect();
    echo "OK: armazenamento ausente é criado e banco e token existentes são preservados.\n";
} finally {
    if (is_resource($trava)) { fclose($trava); }
    unset($primeira, $segunda, $gerente, $db);
    gc_collect_cycles();
    foreach (['sessoes/api.token', 'api.sqlite-wal', 'api.sqlite-shm', 'api.sqlite', 'api.lock'] as $arquivo) {
        if (is_file($dir . '/' . $arquivo)) { unlink($dir . '/' . $arquivo); }
    }
    if (is_dir($dir . '/sessoes')) { rmdir($dir . '/sessoes'); }
    if (is_dir($dir)) { rmdir($dir); }
}
