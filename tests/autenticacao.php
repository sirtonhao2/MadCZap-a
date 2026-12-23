<?php
declare(strict_types=1);

use App\Middleware\AutenticacaoLocal;
use App\Service\PoliticaAcesso;
use Firebase\JWT\JWT;
use Psr\Http\Message\{ResponseInterface, ServerRequestInterface};
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

require dirname(__DIR__) . '/vendor/autoload.php';

function conferir(bool $resultado, string $caso): void
{
    if (!$resultado) { throw new RuntimeException($caso); }
}

$dir = sys_get_temp_dir() . '/wa-auth-' . bin2hex(random_bytes(8));
$segredo = bin2hex(random_bytes(32));
$token = bin2hex(random_bytes(32));
$bearer = PoliticaAcesso::criar($dir, 'bearer', bearer: $token);
$jwt = PoliticaAcesso::criar($dir, 'jwt', jwt: $segredo);
$none = PoliticaAcesso::criar($dir, 'none');
$emitido = $jwt->emitir();
conferir(!file_exists($dir), 'Modos configurados não precisam gravar credenciais.');
conferir($bearer->aceita('Bearer ' . $token) && !$bearer->aceita('Bearer outro'), 'Bearer configurado');
conferir($jwt->aceita('Bearer ' . $emitido) && !$jwt->aceita('Bearer ' . $token), 'JWT emitido pelo serviço');
$passado = JWT::encode(['iss' => 'whatsapp-api', 'aud' => 'whatsapp-api', 'exp' => time() - 10], $segredo, 'HS256');
conferir(!$jwt->aceita('Bearer ' . $passado), 'JWT vencido');
$handler = new class implements RequestHandlerInterface {
    public function handle(ServerRequestInterface $request): ResponseInterface { return new Response(204); }
};
$factory = new ServerRequestFactory();
$url = 'http://127.0.0.1:9501/api/v1/sessions';
$local = $factory->createServerRequest('GET', $url, ['REMOTE_ADDR' => '127.0.0.1'])->withHeader('Host', '127.0.0.1:9501');
$remoto = $factory->createServerRequest('GET', $url, ['REMOTE_ADDR' => '192.0.2.10'])->withHeader('Host', '127.0.0.1:9501');
$http = new AutenticacaoLocal($jwt, null);
conferir($http->process($local, $handler)->getStatusCode() === 401, 'API JWT exige credencial');
conferir($http->process($local->withHeader('Authorization', 'Bearer ' . $emitido), $handler)->getStatusCode() === 204, 'API JWT aceita credencial');
$http = new AutenticacaoLocal($none, null);
conferir($http->process($local, $handler)->getStatusCode() === 204, 'API local sem token');
conferir($http->process($remoto, $handler)->getStatusCode() === 403, 'Modo sem token bloqueia endereço remoto');
conferir($http->process($local->withHeader('Host', 'outro.invalid'), $handler)->getStatusCode() === 403, 'Modo sem token bloqueia host alheio');
conferir($http->process($local->withHeader('Origin', 'http://outro.invalid'), $handler)->getStatusCode() === 403, 'Modo sem token bloqueia outra origem');
echo "OK: autenticação Bearer, JWT e modo sem token restrito ao loopback.\n";
