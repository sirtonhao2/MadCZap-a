<?php
declare(strict_types=1);

namespace App\Service;

use MVO\Auth\CredentialStore;
use MVO\Protocol\Jid;
use Throwable;

/** Somente metadados operacionais. Nunca devolve o objeto de credenciais. */
final class DiagnosticoSessao
{
    public function __construct(private readonly string $diretorio) {}

    public function ler(string $uuid, ?array $contaAtiva): array
    {
        $dados = null;
        $estado = 'ausentes';
        if (is_dir($this->diretorio . '/' . $uuid)) {
            try {
                $store = new CredentialStore($this->diretorio, $uuid);
                try {
                    $dados = $store->load();
                } finally {
                    $store->close();
                }
                $estado = match (true) {
                    $dados === null => 'ausentes',
                    ($dados['revoked'] ?? false) === true => 'revogadas',
                    ($dados['registered'] ?? false) === true => 'vinculadas',
                    default => 'nao_vinculadas',
                };
            } catch (Throwable) {
                $dados = null;
                $estado = 'indisponiveis';
            }
        }
        $jid = self::endereco($dados['meJid'] ?? null);
        $lid = self::endereco($dados['meLid'] ?? null);
        $telefone = $jid !== null && in_array($jid->server, ['s.whatsapp.net', 'hosted'], true)
            && preg_match('/^[1-9][0-9]{7,14}$/D', $jid->user) ? '+' . $jid->user : null;

        return [
            'conta' => [
                'telefone' => $contaAtiva['phoneE164'] ?? $telefone,
                'nome_exibicao' => $contaAtiva['displayName'] ?? self::texto($dados['meDisplayName'] ?? null),
                'usuario' => $contaAtiva['username'] ?? self::texto($dados['meUsername'] ?? null),
                'jid' => $contaAtiva['jid'] ?? $jid?->canonical()->bare(),
                'jid_dispositivo' => $contaAtiva['deviceJid'] ?? self::texto($dados['meJid'] ?? null),
                'lid' => $contaAtiva['lid'] ?? ($lid?->canonical()->server === 'lid' ? $lid->canonical()->bare() : null),
                'dispositivo_id' => $contaAtiva['deviceId'] ?? $jid?->device,
                'plataforma' => $contaAtiva['platform'] ?? self::texto($dados['platform'] ?? null),
                'versao_web' => $contaAtiva['webVersion'] ?? self::texto($dados['webVersion'] ?? null),
                'origem_versao' => isset($contaAtiva['webVersion']) ? 'cliente' : (isset($dados['webVersion']) ? 'armazenamento' : null),
                'versao_mobile' => $contaAtiva['mobileVersion'] ?? null,
                'transporte' => $contaAtiva['transport'] ?? null,
                'papel' => $contaAtiva['role'] ?? ($estado === 'vinculadas' ? 'companion' : null),
            ],
            'chaves' => [
                'estado' => $estado,
                'registro_id' => $dados['registrationId'] ?? null,
                'pre_chave_id' => $dados['signedPreKey']['id'] ?? null,
                'servidor_tem_pre_chaves' => is_bool($dados['serverHasPreKeys'] ?? null) ? $dados['serverHasPreKeys'] : null,
                'impressao_identidade' => self::impressao($dados['identityKeyPair']['public'] ?? null),
                'impressao_noise' => self::impressao($dados['noiseKeyPair']['public'] ?? null),
                'impressao_pre_chave' => self::impressao($dados['signedPreKey']['public'] ?? null),
            ],
        ];
    }

    private static function endereco(mixed $valor): ?Jid
    {
        if (!is_string($valor)) { return null; }
        try { return Jid::parse($valor); } catch (\InvalidArgumentException) { return null; }
    }

    private static function texto(mixed $valor): ?string
    {
        return is_string($valor) && trim($valor) !== '' && preg_match('//u', $valor) ? trim($valor) : null;
    }

    private static function impressao(mixed $chavePublica): ?string
    {
        return is_string($chavePublica) && strlen($chavePublica) === 32 ? hash('sha256', $chavePublica) : null;
    }
}
