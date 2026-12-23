<?php
declare(strict_types=1);

namespace App\Service;

use App\Model\Storage;
use Firebase\JWT\{JWT, Key};
use InvalidArgumentException;
use RuntimeException;
use Throwable;

final class PoliticaAcesso
{
    private const EMISSOR = 'whatsapp-api';
    private function __construct(public readonly string $modo, private readonly string $segredo = '') {}

    public static function criar(string $diretorio, string $modo = 'bearer', string $bearer = '', string $jwt = ''): self
    {
        return match ($modo) {
            'none' => new self('none'),
            'bearer' => new self('bearer', $bearer === '' ? self::tokenLocal($diretorio) : self::validarBearer($bearer)),
            'jwt' => new self('jwt', self::validarJwt($jwt)),
            default => throw new InvalidArgumentException('Modo de autenticação inválido: use bearer, jwt ou none.'),
        };
    }

    public function aceita(string $authorization): bool
    {
        if ($this->modo === 'none') { return true; }
        if (strlen($authorization) > 8192 || !preg_match('/^Bearer ([^\s]+)$/iD', $authorization, $m)) { return false; }
        if ($this->modo === 'bearer') { return hash_equals($this->segredo, $m[1]); }
        try {
            $claims = JWT::decode($m[1], new Key($this->segredo, 'HS256'));
            return ($claims->iss ?? null) === self::EMISSOR && ($claims->aud ?? null) === self::EMISSOR
                && is_int($claims->exp ?? null) && $claims->exp > time();
        } catch (Throwable) {
            return false;
        }
    }

    public function emitir(): string
    {
        if ($this->modo !== 'jwt') { throw new RuntimeException('Configure APP_JWT_SECRET para emitir um JWT.'); }
        $agora = time();
        return JWT::encode(['iss' => self::EMISSOR, 'aud' => self::EMISSOR, 'iat' => $agora, 'exp' => $agora + 3600], $this->segredo, 'HS256');
    }

    private static function validarJwt(string $segredo): string
    {
        if (!preg_match('/^[a-f0-9]{64}$/iD', $segredo)) {
            throw new InvalidArgumentException('APP_JWT_SECRET deve conter 64 caracteres hexadecimais aleatórios.');
        }
        return $segredo;
    }

    private static function validarBearer(string $segredo): string
    {
        if (!preg_match('/^[A-Za-z0-9._~+\/-]{24,255}={0,2}$/D', $segredo)) {
            throw new InvalidArgumentException('APP_API_BEARER_TOKEN inválido. Use 24 a 255 caracteres de token, sem espaços.');
        }
        return $segredo;
    }

    private static function tokenLocal(string $diretorio): string
    {
        Storage::prepararDiretorio($diretorio);
        $arquivo = $diretorio . '/api.token';
        if (!file_exists($arquivo)) {
            $fp = @fopen($arquivo, 'xb');
            if ($fp === false) { throw new RuntimeException('Não foi possível criar o token local.'); }
            try {
                if (fwrite($fp, bin2hex(random_bytes(32))) !== 64) { throw new RuntimeException('Gravação incompleta do token local.'); }
            } finally { fclose($fp); }
        }
        $valor = @file_get_contents($arquivo);
        if ($valor === false || !preg_match('/^[a-f0-9]{64}$/D', trim($valor))) { throw new RuntimeException('O token local está inválido ou ilegível.'); }
        return trim($valor);
    }
}
