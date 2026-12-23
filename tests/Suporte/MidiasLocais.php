<?php
declare(strict_types=1);

use MVO\Media\MediaProcessor;
use MVO\Media\MediaTransfer;
use MVO\Protocol\BinaryNode;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\UploadedFile;

/** Exercita os componentes e o preparador original do MVO, sem contato externo. */
final class MidiasLocais
{
    public static function preparar(array $conteudo): array
    {
        $transferencia = new MediaTransfer(
            static fn() => new BinaryNode('iq', ['type' => 'result'], [
                new BinaryNode('media_conn', ['auth' => 'local', 'ttl' => '120'], [
                    new BinaryNode('host', ['hostname' => 'mmg.whatsapp.net']),
                ]),
            ]),
            static function (array $req) use ($conteudo): array {
                exigir($req['method'] === 'POST' && str_contains($req['url'], '/mms/' . $conteudo['type'] . '/'), 'rota MVO');
                return ['status' => 200, 'body' => '{"url":"https://mmg.whatsapp.net/teste","direct_path":"/teste"}'];
            },
            processor: new MediaProcessor()
        );
        return ['type' => 'raw', 'message' => $transferencia->prepare($conteudo)];
    }

    public static function testar(Closure $api, string $rota, Closure $estado, array &$chamadas): void
    {
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');
        // Cabeçalhos de contêiner para testar identificação e serialização, sem faixas reproduzíveis.
        $wav = 'RIFF' . pack('V', 36) . 'WAVEfmt ' . pack('VvvVVvv', 16, 1, 1, 8000, 16000, 2, 16) . 'data' . pack('V', 0);
        $mp4 = pack('N', 16) . 'ftypisom' . pack('N', 0) . pack('N', 8) . 'mdat';
        $pdf = "%PDF-1.4\n" . str_repeat(' ', 450000) . "\n%%EOF";
        $destino = '12025550123';
        $inicial = count($chamadas);
        foreach ([
            ['imagem', $png, 'imageMessage', ['legenda' => 'Imagem 🌎']],
            ['audio', $wav, 'audioMessage', []],
            ['video', $mp4, 'videoMessage', ['legenda' => 'Teste']],
            ['documento', $pdf, 'documentMessage', ['nome_arquivo' => 'Resumo.pdf', 'legenda' => 'Arquivo']],
        ] as [$tipo, $bytes, $campo, $extras]) {
            $dados = ['tipo' => $tipo, 'destino' => $destino, 'base64' => base64_encode($bytes)] + $extras;
            $envio = $api('POST', $rota, 202, $dados, 'teste-' . $tipo);
            $repetido = $api('POST', $rota, 200, $dados, 'teste-' . $tipo);
            exigir($repetido['id'] === $envio['id'], 'idempotência da mídia');
            esperar(static fn() => $estado($envio) === 'confirmada', 'processamento de ' . $tipo);
            $ultima = end($chamadas);
            $midia = $ultima[3][$campo];
            exigir($ultima[4] === $envio['id'] && $midia['fileSha256'] === hash('sha256', $bytes, true), 'binário e ID ' . $tipo);
            exigir(($midia['caption'] ?? null) === ($extras['legenda'] ?? null), 'legenda ' . $tipo);
            if ($tipo === 'documento') {
                exigir($midia['fileName'] === 'Resumo.pdf', 'nome do documento');
                $api('POST', $rota, 409, ['base64' => base64_encode($pdf . "\n")] + $dados, 'teste-documento');
            }
        }
        exigir(count($chamadas) === $inicial + 4, 'uma transmissão por mídia');
        $imagem = ['tipo' => 'imagem', 'destino' => $destino, 'base64' => base64_encode($png)];
        foreach ([
            ['base64' => '***'], ['base64' => ''], ['base64' => base64_encode($wav)],
            ['tipo' => 'video'], ['tipo' => 'audio'], ['tipo' => 'documento'],
            ['url' => 'https://example.invalid'], ['arquivo' => 'arquivo-local'], ['nome_arquivo' => '../exemplo.png'],
            ['tipo' => 'audio', 'voz' => true, 'base64' => base64_encode($wav)],
            ['tipo' => 'audio', 'voz' => null, 'base64' => base64_encode($wav)],
            ['tipo' => 'audio', 'legenda' => 'texto', 'base64' => base64_encode($wav)],
        ] as $invalido) {
            $api('POST', $rota, 422, $invalido + $imagem, 'invalido');
        }
        // Identificação de contêiner e cabeçalho Opus, sem amostras.
        $cabecalho = 'OggS' . str_repeat("\0", 22) . "\x01\x13OpusHead\x01\x01" . pack('vVvC', 0, 48000, 0, 0);
        $voz = (new App\Controller\Component\AudioComponent())->preparar([
            'base64' => base64_encode($cabecalho), 'voz' => true,
        ]);
        $ptt = self::preparar($voz)['message']['audioMessage'];
        exigir($ptt['ptt'] === true && $ptt['mimetype'] === 'audio/ogg; codecs=opus', 'nota de voz Opus');
        $obj = new App\Controller\Component\DocumentoComponent();
        $stream = (new StreamFactory())->createStream('texto');
        $arquivo = new UploadedFile($stream, 'arquivo.txt', 'image/png', 5);
        $preparado = $obj->preparar(['arquivo' => $arquivo]);
        $stream->close();
        exigir($preparado['mimetype'] === 'text/plain' && stream_get_contents($preparado['media']) === 'texto', 'fluxo independente');
        try {
            $obj->preparar(['arquivo' => new UploadedFile('', 'grande.txt', null, 8388609)]);
            throw new RuntimeException('Esperava limite de upload.');
        } catch (DomainException $erro) {
            exigir($erro->getCode() === 413, 'limite de arquivo');
        }
        echo "OK: imagem, áudio, vídeo e documento com transporte local, validação e idempotência.\n";
    }
}
