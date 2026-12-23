<?php
declare(strict_types=1);

namespace SwooleSlim;

use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\UploadedFile;
use Swoole\Http\Request;
use Swoole\Http\Response;
use Throwable;

final class HttpBridge
{
    public function __construct(
        private readonly RequestHandlerInterface $application,
        private readonly string $origin
    ) {
    }

    public function __invoke(Request $input, Response $output): void
    {
        try {
            $request = $this->toPsr7($input);
            $response = $this->application->handle($request);
            $output->status($response->getStatusCode());
            foreach ($response->getHeaders() as $name => $values) {
                $output->header($name, count($values) === 1 ? $values[0] : $values);
            }
            $output->end($request->getMethod() === 'HEAD' ? '' : (string) $response->getBody());
        } catch (Throwable $error) {
            error_log('SwooleSlim: ' . $error::class);
            if ($output->isWritable()) {
                $output->status(500);
                $output->header('Content-Type', 'application/json');
                $output->end('{"error":"internal_error"}');
            }
        }
    }

    private function toPsr7(Request $input): ServerRequestInterface
    {
        $server = $input->server;
        $query = $server['query_string'] ?? '';
        $uri = $this->origin . $server['request_uri'] . ($query === '' ? '' : '?' . $query);
        $request = (new ServerRequestFactory())->createServerRequest(
            $server['request_method'],
            $uri,
            array_change_key_case($server, CASE_UPPER)
        );
        foreach ($input->header ?? [] as $name => $value) {
            $request = $request->withHeader($name, $value);
        }

        // Só o caminho temporário criado pelo Swoole é aceito como origem.
        $uploads = [];
        foreach ($input->files ?? [] as $campo => $arquivo) {
            if (!is_array($arquivo) || !is_string($arquivo['tmp_name'] ?? null)) {
                $uploads[$campo] = new UploadedFile('', error: UPLOAD_ERR_PARTIAL);
                continue;
            }
            $uploads[$campo] = new UploadedFile(
                $arquivo['tmp_name'], $arquivo['name'] ?? null, $arquivo['type'] ?? null,
                $arquivo['size'] ?? null, $arquivo['error'] ?? UPLOAD_ERR_OK
            );
        }
        $multipart = str_starts_with(strtolower($request->getHeaderLine('Content-Type')), 'multipart/form-data');
        return $request
            ->withUploadedFiles($uploads)
            ->withCookieParams($input->cookie ?? [])
            ->withQueryParams($input->get ?? [])
            ->withParsedBody($input->post ?? null)
            ->withBody((new StreamFactory())->createStream($multipart ? '' : (string) $input->rawContent()));
    }
}
