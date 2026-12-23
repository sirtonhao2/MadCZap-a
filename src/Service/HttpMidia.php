<?php
declare(strict_types=1);

namespace App\Service;

use LengthException;
use MVO\Media\StreamMediaCrypto;
use RuntimeException;

/** Callback do MediaTransfer. O MVO valida o host, o esquema e a porta antes de chamá-lo. */
final class HttpMidia
{
    public function __construct(private readonly string $uuid, private readonly ?Telemetria $telemetria = null)
    {
    }

    /** @return array{status:int, body:string} */
    public function __invoke(array $pedido): array
    {
        $url = $pedido['url'];
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        if (!str_starts_with($url, 'https://') || !preg_match('/^(?:[a-z0-9-]+\.)*(?:whatsapp\.net|whatsapp\.com|fbcdn\.net)$/D', $host)) {
            throw new RuntimeException('Destino de mídia inválido.');
        }
        $metodo = $pedido['method'];
        $headers = $pedido['headers'] ?? [
            'Origin' => 'https://web.whatsapp.com', 'User-Agent' => 'Mozilla/5.0', 'Accept' => '*/*',
        ];
        $corpo = $pedido['body'] ?? null;
        if (is_resource($corpo)) {
            $headers['Content-Type'] = 'application/octet-stream';
            $headers['Content-Length'] = (string) $pedido['bodyLength'];
            $headers['Expect'] = '';
        }
        $linhas = [];
        foreach ($headers as $nome => $valor) {
            $linhas[] = $nome . ': ' . $valor;
        }

        $bytes = 0;
        $recebido = '';
        $limite = $pedido['maxBytes'];
        $destino = $pedido['destination'] ?? null;
        $opcoes = [
            CURLOPT_CUSTOMREQUEST => $metodo,
            CURLOPT_HTTPHEADER => $linhas,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => $pedido['timeoutSeconds'],
            CURLOPT_WRITEFUNCTION => static function ($handle, string $parte) use (&$bytes, &$recebido, $limite, $destino): int {
                $bytes += strlen($parte);
                if ($bytes > $limite) {
                    return 0;
                }
                if ($destino === null) {
                    $recebido .= $parte;
                } else {
                    StreamMediaCrypto::write($destino, $parte);
                }
                return strlen($parte);
            },
        ];
        // O hook de cURL do Swoole no Windows não herdou curl.cainfo do php-cli.ini.
        $ca = ini_get('curl.cainfo') ?: ini_get('openssl.cafile');
        if ($ca) {
            if (!is_readable($ca)) {
                throw new RuntimeException('Arquivo de autoridades certificadoras indisponível.');
            }
            $opcoes[CURLOPT_CAINFO] = $ca;
        }
        if (is_resource($corpo)) {
            $opcoes[CURLOPT_UPLOAD] = true;
            $opcoes[CURLOPT_INFILE] = $corpo;
            $opcoes[CURLOPT_INFILESIZE] = $pedido['bodyLength'];
        } elseif ($metodo === 'POST') {
            $opcoes[CURLOPT_POSTFIELDS] = $corpo;
        }
        $curl = curl_init($url);
        if (!$curl || !curl_setopt_array($curl, $opcoes)) {
            throw new RuntimeException('Falha na configuração HTTPS.');
        }
        $ok = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $resultado = $ok === false ? 'cURL ' . curl_errno($curl) : 'HTTP ' . $status;
        Terminal::evento($this->uuid, "Saída HTTPS | $metodo $host | $resultado");
        $this->telemetria?->evento($this->uuid, "Saída HTTPS | $metodo $host | $resultado", [
            'evento' => 'media_http', 'metodo' => $metodo, 'host' => $host, 'resultado' => $resultado,
            'bytes_recebidos' => $bytes, 'bytes_enviados' => is_string($corpo) ? strlen($corpo) : ($pedido['bodyLength'] ?? 0),
        ]);
        if ($bytes > $limite) {
            throw new LengthException('Resposta de mídia excede o limite.');
        }
        if ($ok === false || $status < 100) {
            throw new RuntimeException('Falha HTTPS na transferência de mídia.');
        }
        return ['status' => $status, 'body' => $recebido];
    }
}
