<?php
declare(strict_types=1);

use App\Controller\Component\MensagemComponent;
use App\Controller\Component\QrCodeComponent;
use App\Controller\Component\SessaoComponent;
use App\Controller\ConsultarMensagemController;
use App\Controller\ConsultarDetalhesSessaoController;
use App\Controller\ConsultarSessaoController;
use App\Controller\EnviarMensagemController;
use App\Controller\ListarSessoesController;
use App\Controller\CriarSessaoController;
use App\Controller\GerarQrCodeController;
use App\Controller\HealthController;
use App\Controller\IniciarSessaoController;
use App\Controller\PararSessaoController;
use App\Middleware\AutenticacaoLocal;
use App\Controller\{EntrarController, SairController, PainelController, ArquivoPainelController, ConsultarMetricasController};
use App\Service\{AcessoPainel, DiagnosticoSessao, Telemetria};
use Slim\App;
use Slim\Routing\RouteCollectorProxy;

return static function (
    App $app,
    SessaoComponent $sessoes,
    QrCodeComponent $qr,
    AutenticacaoLocal $auth,
    MensagemComponent $mensagens,
    ?AcessoPainel $painel,
    ?Telemetria $telemetria,
    DiagnosticoSessao $diagnostico
): void {
    $app->get('/health', new HealthController());
    $app->group('/sessoes', static function (RouteCollectorProxy $grupo) use ($sessoes, $qr, $mensagens): void {
        $grupo->get('', new ListarSessoesController($sessoes));
        $grupo->post('/{uuid}/mensagens', new EnviarMensagemController($sessoes, $mensagens));
        $grupo->get('/{uuid}/mensagens/{id}', new ConsultarMensagemController($sessoes, $mensagens));
        $grupo->post('', new CriarSessaoController($sessoes));
        $grupo->get('/{uuid}', new ConsultarSessaoController($sessoes));
        $grupo->get('/{uuid}/qrcode', new GerarQrCodeController($sessoes, $qr));
        $grupo->post('/{uuid}/iniciar', new IniciarSessaoController($sessoes));
        $grupo->post('/{uuid}/parar', new PararSessaoController($sessoes));
    })->add($auth);
    $app->get('/api/v1/health', new HealthController());
    $app->group('/api/v1/sessions', static function (RouteCollectorProxy $grupo) use ($sessoes, $qr, $mensagens, $diagnostico): void {
        $grupo->get('', new ListarSessoesController($sessoes));
        $grupo->post('', new CriarSessaoController($sessoes));
        $grupo->get('/{uuid}', new ConsultarSessaoController($sessoes));
        $grupo->get('/{uuid}/details', new ConsultarDetalhesSessaoController($sessoes, $diagnostico));
        $grupo->get('/{uuid}/qr', new GerarQrCodeController($sessoes, $qr));
        $grupo->post('/{uuid}/start', new IniciarSessaoController($sessoes));
        $grupo->post('/{uuid}/stop', new PararSessaoController($sessoes));
        $grupo->post('/{uuid}/send', new EnviarMensagemController($sessoes, $mensagens));
        $grupo->get('/{uuid}/messages/{id}', new ConsultarMensagemController($sessoes, $mensagens));
    })->add($auth);
    if ($telemetria !== null) {
        $app->get('/api/v1/metrics', new ConsultarMetricasController($telemetria))->add($auth);
    }
    if ($painel !== null) {
        $app->get('/', new PainelController($painel));
        $app->get('/assets/{arquivo}', new ArquivoPainelController());
        $app->post('/api/v1/auth/login', new EntrarController($painel));
        $app->post('/api/v1/auth/logout', new SairController($painel));
    }
};
