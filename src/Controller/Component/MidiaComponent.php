<?php
declare(strict_types=1);

namespace App\Controller\Component;

use DomainException;
use finfo;
use Psr\Http\Message\UploadedFileInterface;
use RuntimeException;

/** Converte a entrada HTTP em fonte binária aceita por MVO\Media\MediaSource. */
abstract class MidiaComponent
{
    public const LIMITE = 8 * 1024 * 1024;
    public const LIMITE_HTTP = 11 * 1024 * 1024;
    protected const CAMPOS = ['legenda'];

    final public function preparar(array $dados): array
    {
        $extras = array_diff(array_keys($dados), ['base64', 'arquivo', 'nome_arquivo'], static::CAMPOS);
        if ($extras || array_key_exists('base64', $dados) === array_key_exists('arquivo', $dados)) {
            throw new DomainException('Use uma única mídia e somente os campos permitidos para o formato.');
        }

        $arquivo = $dados['arquivo'] ?? null;
        if ($arquivo instanceof UploadedFileInterface) {
            if (in_array($arquivo->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
                || $arquivo->getSize() > self::LIMITE) {
                throw new DomainException('O arquivo excede 8 MiB.', 413);
            }
            if ($arquivo->getError() !== UPLOAD_ERR_OK) {
                throw new DomainException('O upload não foi concluído.');
            }
            $fluxo = $arquivo->getStream();
            $bytes = '';
            while (!$fluxo->eof() && strlen($bytes) <= self::LIMITE) {
                $parte = $fluxo->read(min(65536, self::LIMITE + 1 - strlen($bytes)));
                if ($parte === '' && !$fluxo->eof()) {
                    throw new DomainException('Upload incompleto.');
                }
                $bytes .= $parte;
            }
            if ($arquivo->getSize() !== null && strlen($bytes) !== $arquivo->getSize()) {
                throw new DomainException('Tamanho do upload divergente.');
            }
        } else {
            $base64 = $dados['base64'] ?? null;
            if (!is_string($base64) || $base64 === '') {
                throw new DomainException('Informe base64 no JSON ou o arquivo no multipart.');
            }
            if (strlen($base64) > 4 * intdiv(self::LIMITE + 2, 3)) {
                throw new DomainException('O arquivo excede 8 MiB.', 413);
            }
            $bytes = base64_decode($base64, true);
            if ($bytes === false || base64_encode($bytes) !== $base64) {
                throw new DomainException('Use Base64 padrão sem prefixo ou quebras de linha.');
            }
        }

        if ($bytes === '') {
            throw new DomainException('Arquivo vazio.');
        }
        if (strlen($bytes) > self::LIMITE) {
            throw new DomainException('O arquivo excede 8 MiB.', 413);
        }
        $nome = $dados['nome_arquivo'] ?? $arquivo?->getClientFilename();
        if ($nome !== null && (!is_string($nome) || trim($nome) === '' || strlen($nome) > 240
            || in_array($nome, ['.', '..'], true) || !preg_match('~^[^/\\\\:\p{Cc}\p{Cf}]+$~uD', $nome))) {
            throw new DomainException('Use um nome de arquivo válido sem diretórios.');
        }
        $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer(substr($bytes, 0, 262144)) ?: 'application/octet-stream';
        $conteudo = $this->formatar($bytes, $mime, $nome, $dados);
        if (array_key_exists('legenda', $dados)) {
            $legenda = $dados['legenda'];
            if (!is_string($legenda) || strlen($legenda) > 4096 || !preg_match('//u', $legenda)) {
                throw new DomainException('A legenda deve ser texto UTF-8 com até 4.096 bytes.');
            }
            $conteudo['caption'] = $legenda;
        }

        // O arquivo do Swoole só existe durante a requisição. O fluxo acompanha a fila
        // até o envio e seu temporário é liberado ao perder a última referência.
        $fonte = fopen('php://temp/maxmemory:131072', 'w+b');
        if (!$fonte || fwrite($fonte, $bytes) !== strlen($bytes) || !rewind($fonte)) {
            throw new RuntimeException('Falha ao preparar o fluxo da mídia.');
        }
        $conteudo['media'] = $fonte;
        return $conteudo;
    }

    abstract protected function formatar(string $bytes, string $mime, ?string $nome, array $dados): array;
}
