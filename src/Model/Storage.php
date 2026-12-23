<?php
declare(strict_types=1);

namespace App\Model;

use Cake\Database\Connection;
use Cake\Database\Driver\Sqlite;
use RuntimeException;

final class Storage
{
    public static function prepararDiretorio(string $directory): void
    {
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('Falha ao preparar o diretório de armazenamento.');
        }
    }

    /** @return resource Mantém a reserva enquanto o recurso estiver aberto. */
    public static function reservar(string $directory)
    {
        self::prepararDiretorio($directory);
        $trava = @fopen($directory . '/api.lock', 'c+b');
        if ($trava === false) {
            throw new RuntimeException('Não foi possível abrir a trava do armazenamento. Verifique as permissões.');
        }
        if (!flock($trava, LOCK_EX | LOCK_NB)) {
            fclose($trava);
            throw new RuntimeException('O armazenamento já está em uso por outro processo.');
        }
        return $trava;
    }

    /** O MVO usa o mesmo caminho por UUID para sua identidade e o estado do Signal. */
    public static function destinoMvo(string $path, string $uuid): string
    {
        if (basename($path) !== 'state.sqlite' || basename(dirname($path)) !== $uuid) {
            return $path;
        }
        if (is_file($path)) {
            throw new RuntimeException('Há uma base individual pendente de migração.');
        }
        return dirname($path, 2) . '/api.sqlite';
    }

    public static function open(string $path): Connection
    {
        self::prepararDiretorio(dirname($path));
        $db = new Connection([
            'driver' => Sqlite::class,
            'database' => $path,
            'mask' => 0600,
            'init' => ['PRAGMA busy_timeout = 5000', 'PRAGMA foreign_keys = ON'],
        ]);
        if ($db->execute('PRAGMA journal_mode = WAL')->fetch('num')[0] !== 'wal') {
            throw new RuntimeException('O SQLite não ativou WAL.');
        }
        $db->execute('CREATE TABLE IF NOT EXISTS sessoes (
            uuid VARCHAR(36) NOT NULL PRIMARY KEY,
            nome VARCHAR(100) NOT NULL,
            criada_em VARCHAR(25) NOT NULL
        )');

        $colunas = $db->execute('PRAGMA table_info(sessoes)')->fetchAll('assoc');
        if (!in_array('restaurar', array_column($colunas, 'name'), true)) {
            $db->execute('ALTER TABLE sessoes ADD COLUMN restaurar INTEGER NOT NULL DEFAULT 0');
        }

        $esquemaEnvios = '(
            id VARCHAR(22) NOT NULL PRIMARY KEY,
            sessao_uuid VARCHAR(36) NOT NULL REFERENCES sessoes(uuid),
            tipo VARCHAR(32) NOT NULL,
            estado VARCHAR(24) NOT NULL,
            criado_em VARCHAR(25) NOT NULL,
            atualizado_em VARCHAR(25) NOT NULL
        )';
        $db->execute('CREATE TABLE IF NOT EXISTS envios ' . $esquemaEnvios);
        $camposEnvios = array_column($db->execute('PRAGMA table_info(envios)')->fetchAll('assoc'), 'name');
        if (in_array('chave', $camposEnvios, true) || in_array('assinatura', $camposEnvios, true)) {
            $db->transactional(static function (Connection $db) use ($esquemaEnvios): void {
                $db->execute('CREATE TABLE envios_sem_idempotencia ' . $esquemaEnvios);
                $campos = 'id, sessao_uuid, tipo, estado, criado_em, atualizado_em';
                $db->execute("INSERT INTO envios_sem_idempotencia ($campos) SELECT $campos FROM envios");
                $db->execute('DROP TABLE envios');
                $db->execute('ALTER TABLE envios_sem_idempotencia RENAME TO envios');
            });
        }
        $db->execute('CREATE INDEX IF NOT EXISTS idx_envios_estado ON envios (estado, sessao_uuid)');

        return $db;
    }
}
