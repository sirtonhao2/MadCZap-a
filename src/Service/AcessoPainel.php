<?php
declare(strict_types=1);

namespace App\Service;

final class AcessoPainel
{
    public const COOKIE = 'wa_painel';
    private const DURACAO = 28800;
    private array $sessoes = [];
    private int $falhas = 0;
    private int $janela = 0;
    private readonly string $hash;

    public function __construct(public readonly string $origin, private readonly string $usuario, string $senha)
    {
        $this->hash = password_hash($senha, PASSWORD_DEFAULT);
    }

    public function autenticar(string $usuario, string $senha): string|false|null
    {
        $agora = time();
        if ($agora >= $this->janela) {
            $this->falhas = 0;
            $this->janela = $agora + 60;
        }
        if ($this->falhas >= 8) {
            return null;
        }
        if (!password_verify($senha, $this->hash) || !hash_equals($this->usuario, $usuario)) {
            ++$this->falhas;
            return false;
        }
        $this->sessoes = array_filter($this->sessoes, static fn(int $ate): bool => $ate > $agora);
        if (count($this->sessoes) >= 64) {
            array_shift($this->sessoes);
        }
        $token = bin2hex(random_bytes(32));
        $this->sessoes[$token] = $agora + self::DURACAO;
        return $token;
    }

    public function valido(mixed $token): bool
    {
        return is_string($token) && ($this->sessoes[$token] ?? 0) > time();
    }

    public function sair(mixed $token): void
    {
        if (is_string($token)) {
            unset($this->sessoes[$token]);
        }
    }

    public function cookie(string $token): string
    {
        return self::COOKIE . '=' . $token . '; Path=/; HttpOnly; SameSite=Strict; Max-Age=' . ($token === '' ? 0 : self::DURACAO)
            . (str_starts_with($this->origin, 'https://') ? '; Secure' : '');
    }
}
