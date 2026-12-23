<?php
declare(strict_types=1);

namespace App\Service;

use SplQueue;

final class Telemetria
{
    private const CAPACIDADE = 400;
    private const LIMITE_JSON = 524288;
    private const LIMITE_DETALHES = 4194304;
    private SplQueue $eventos;
    private int $sequencia = 0;
    private int $observadoresDetalhes = 0;
    private int $bytesDetalhes = 0;
    private array $totais = ['recebidas' => 0, 'envios_tentados' => 0, 'ws_rx_bytes' => 0, 'ws_tx_bytes' => 0, 'io_fila_operacoes' => 0];
    private array $ativas = [];
    private array $amostra = [];
    private ?array $anterior = null;
    private array $amostraSessoes = [];
    private readonly ?MetricasWindows $windows;

    public function __construct()
    {
        $this->eventos = new SplQueue();
        $this->windows = MetricasWindows::carregar();
    }

    public function abrirDetalhes(): void { ++$this->observadoresDetalhes; }

    public function fecharDetalhes(): void
    {
        if (--$this->observadoresDetalhes === 0) {
            foreach ($this->eventos as $indice => $linha) {
                if (isset($linha['json'])) {
                    unset($linha['json']);
                    $this->eventos->offsetSet($indice, $linha);
                }
            }
            $this->bytesDetalhes = 0;
        }
    }

    public function detalhesAtivos(): bool { return $this->observadoresDetalhes > 0; }

    public function evento(string $uuid, string $descricao, ?array $dados = null): void
    {
        $linha = ['id' => ++$this->sequencia, 'uuid' => $uuid, 'hora' => gmdate('c'), 'evento' => $descricao];
        if ($dados !== null && $this->detalhesAtivos()) {
            $json = json_encode(ProjetorEventos::dados($dados), JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_PARTIAL_OUTPUT_ON_ERROR);
            if (is_string($json)) {
                $linha['json'] = strlen($json) <= self::LIMITE_JSON ? $json : json_encode([
                    'truncado' => true, 'bytes_json' => strlen($json), 'inicio' => substr($json, 0, 65536),
                ], JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
                $this->bytesDetalhes += strlen($linha['json']);
            }
        }
        $this->eventos->enqueue($linha);
        if ($this->eventos->count() > self::CAPACIDADE) {
            $removido = $this->eventos->dequeue();
            $this->bytesDetalhes -= strlen($removido['json'] ?? '');
        }
        if ($this->bytesDetalhes > self::LIMITE_DETALHES) {
            foreach ($this->eventos as $indice => $anterior) {
                if (isset($anterior['json'])) {
                    $this->bytesDetalhes -= strlen($anterior['json']);
                    $anterior['json'] = '{"expirado":true,"motivo":"Limite de detalhes em memória"}';
                    $this->bytesDetalhes += strlen($anterior['json']);
                    $this->eventos->offsetSet($indice, $anterior);
                }
                if ($this->bytesDetalhes <= self::LIMITE_DETALHES) {
                    break;
                }
            }
        }
    }

    public function lote(string $uuid, int $apos, bool $detalhes = false): array
    {
        $eventos = [];
        $bytes = 0;
        foreach ($this->eventos as $evento) {
            if ($evento['id'] > $apos && ($uuid === '' || $evento['uuid'] === $uuid)) {
                if (!$detalhes) {
                    unset($evento['json']);
                }
                $eventos[] = $evento;
                $bytes += strlen($evento['json'] ?? '');
                if (count($eventos) >= 20 || $bytes >= self::LIMITE_JSON) {
                    return ['cursor' => $evento['id'], 'eventos' => $eventos,
                        'lacuna' => $apos > 0 && ($apos < $this->sequencia - self::CAPACIDADE || $apos > $this->sequencia)];
                }
            }
        }
        return ['cursor' => $this->sequencia, 'eventos' => $eventos,
            'lacuna' => $apos > 0 && ($apos < $this->sequencia - self::CAPACIDADE || $apos > $this->sequencia)];
    }

    public function ativar(string $uuid): void
    {
        $this->ativas[$uuid] = array_fill_keys(array_keys($this->totais), 0);
        $this->amostraSessoes[$uuid] = ['tempo' => hrtime(true) / 1e9, 'rede' => 0, 'io' => 0];
        $this->ativas[$uuid]['ws_bytes_por_s'] = null;
        $this->ativas[$uuid]['io_fila_por_s'] = null;
        $this->fila($uuid, 0, 0);
    }

    public function fila(string $uuid, int $itens, int $bytes, int $ram = 0): void
    {
        if (isset($this->ativas[$uuid])) {
            $this->ativas[$uuid]['fila_itens'] = $itens;
            $this->ativas[$uuid]['fila_bytes_logicos'] = $bytes;
            $this->ativas[$uuid]['fila_ram_bytes_estimados'] = $ram;
            $this->ativas[$uuid]['ram_bytes'] = null; // O allocator é compartilhado entre corrotinas.
        }
    }

    public function desativar(string $uuid): void
    {
        unset($this->ativas[$uuid], $this->amostraSessoes[$uuid]);
    }

    public function contar(string $uuid, string $campo, int $quantidade = 1): void
    {
        $this->totais[$campo] += $quantidade;
        if (isset($this->ativas[$uuid])) {
            $this->ativas[$uuid][$campo] += $quantidade;
        }
    }

    public function amostrar(): void
    {
        $uso = function_exists('getrusage') ? getrusage() : [];
        $cpu = isset($uso['ru_utime.tv_sec'], $uso['ru_stime.tv_sec'])
            ? $uso['ru_utime.tv_sec'] + $uso['ru_stime.tv_sec'] + ($uso['ru_utime.tv_usec'] + $uso['ru_stime.tv_usec']) / 1e6 : null;
        [$rss, $io] = $this->windows?->ler() ?? [null, null];
        if (PHP_OS_FAMILY === 'Linux') {
            $status = @file_get_contents('/proc/self/status');
            if (is_string($status) && preg_match('/^VmRSS:\s+(\d+) kB/m', $status, $m)) {
                $rss = (int) $m[1] * 1024;
            }
            $dados = @file_get_contents('/proc/self/io');
            if (is_string($dados) && preg_match('/^syscr:\s+(\d+)/m', $dados, $r) && preg_match('/^syscw:\s+(\d+)/m', $dados, $w)) {
                $io = (int) $r[1] + (int) $w[1];
            }
        }
        $agora = hrtime(true) / 1e9;
        foreach ($this->ativas as $uuid => $dados) {
            $base = $this->amostraSessoes[$uuid];
            $janela = $agora - $base['tempo'];
            $trafego = $dados['ws_rx_bytes'] + $dados['ws_tx_bytes'];
            if ($janela > 0) {
                $this->ativas[$uuid]['ws_bytes_por_s'] = round(($trafego - $base['rede']) / $janela, 2);
                $this->ativas[$uuid]['io_fila_por_s'] = round(($dados['io_fila_operacoes'] - $base['io']) / $janela, 2);
            }
            $this->amostraSessoes[$uuid] = ['tempo' => $agora, 'rede' => $trafego, 'io' => $dados['io_fila_operacoes']];
        }
        $anterior = $this->anterior;
        $intervalo = $agora - ($anterior['tempo'] ?? $agora);
        $rede = $this->totais['ws_rx_bytes'] + $this->totais['ws_tx_bytes'];
        $this->amostra = [
            'hora' => gmdate('c'), 'php_bytes' => memory_get_usage(true), 'rss_bytes' => $rss,
            'cpu_percentual' => $intervalo > 0 && $cpu !== null && isset($anterior['cpu']) ? round(100 * ($cpu - $anterior['cpu']) / $intervalo, 2) : null,
            'io_chamadas_por_s' => $intervalo > 0 && $io !== null && isset($anterior['io']) ? round(($io - $anterior['io']) / $intervalo, 2) : null,
            'ws_bytes_por_s' => $intervalo > 0 ? round(($rede - $anterior['rede']) / $intervalo, 2) : null,
        ];
        $this->anterior = ['tempo' => $agora, 'cpu' => $cpu, 'io' => $io, 'rede' => $rede];
    }

    public function resumo(): array
    {
        return ['processo' => $this->amostra, 'totais' => $this->totais, 'sessoes' => (object) $this->ativas];
    }
}
