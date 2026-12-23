<!doctype html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= $autenticado ? 'Operação' : 'Entrar' ?> · Central WhatsApp</title>
    <link rel="stylesheet" href="/assets/painel.css">
    <script src="/assets/painel.js" defer></script>
    <script src="/assets/alpine.min.js" defer></script>
</head>
<body x-data="central" data-auth="<?= $autenticado ? '1' : '0' ?>">
<svg class="symbols" xmlns="http://www.w3.org/2000/svg" aria-hidden="true">
    <symbol id="i-chat" viewBox="0 0 24 24"><path d="M20 11.5a8 8 0 0 1-8 8H4l1.6-4A8 8 0 1 1 20 11.5Z"/><path d="M9 12h6"/></symbol>
    <symbol id="i-grid" viewBox="0 0 24 24"><rect x="4" y="4" width="6" height="6" rx="1"/><rect x="14" y="4" width="6" height="6" rx="1"/><rect x="4" y="14" width="6" height="6" rx="1"/><rect x="14" y="14" width="6" height="6" rx="1"/></symbol>
    <symbol id="i-terminal" viewBox="0 0 24 24"><rect x="3" y="5" width="18" height="14" rx="2"/><path d="m7 9 3 3-3 3m6 0h4"/></symbol>
    <symbol id="i-moon" viewBox="0 0 24 24"><path d="M20 15a8 8 0 0 1-11-11 8 8 0 1 0 11 11Z"/></symbol>
    <symbol id="i-plus" viewBox="0 0 24 24"><path d="M12 5v14M5 12h14"/></symbol>
    <symbol id="i-logout" viewBox="0 0 24 24"><path d="M11 5H5v14h6m-1-7h10m-4-4 4 4-4 4"/></symbol>
</svg>
<?php if (!$autenticado): ?>
<main class="entrada">
    <section class="entrada-marca">
        <div class="marca"><svg><use href="#i-chat"/></svg><span>Central WhatsApp<small>Console local</small></span></div>
        <div><h1>Suas sessões, em um só lugar.</h1><p>Pareie dispositivos, acompanhe conexões e veja a atividade da API em tempo real.</p></div>
        <p class="nota-marca">Ambiente local · API v1</p>
    </section>
    <section class="entrada-form">
        <button class="botao tema" type="button" @click="alternarTema" aria-label="Alternar modo escuro"><svg><use href="#i-moon"/></svg> Tema</button>
        <form method="post" action="/api/v1/auth/login" @submit.prevent="entrar">
            <h2>Entrar no painel</h2><p>Use as credenciais do administrador local.</p>
            <label for="usuario">Usuário</label><input id="usuario" name="usuario" autocomplete="username" x-model="usuario" required maxlength="128">
            <label for="senha">Senha</label><input id="senha" name="senha" type="password" autocomplete="current-password" x-model="senha" required maxlength="72">
            <p class="erro" role="alert" x-show="erro" x-text="erro" x-cloak></p>
            <button class="botao primaria" type="submit" :disabled="ocupado">Entrar</button>
            <noscript>Ative o JavaScript para usar o painel.</noscript>
        </form>
    </section>
</main>
<?php else: ?>
<a href="#conteudo" class="pular">Pular para o conteúdo</a>
<div class="app">
    <aside class="sidebar">
        <div class="marca"><svg><use href="#i-chat"/></svg><span>Central WhatsApp<small>Console local</small></span></div>
        <nav aria-label="Navegação principal">
            <a href="#sessoes" @click="fecharSessao"><svg><use href="#i-grid"/></svg> Sessões</a>
            <a href="#atividade" @click="fecharSessao"><svg><use href="#i-terminal"/></svg> Atividade</a>
        </nav>
        <div class="rodape-nav"><span>API v1 · Local</span><button class="botao" @click="sair"><svg><use href="#i-logout"/></svg> Sair</button></div>
    </aside>
    <main id="conteudo" class="principal">
        <div x-show="!sessaoAberta">
        <header class="cabecalho">
            <div><h1>Visão geral</h1><p>Monitore e opere as conexões com o WhatsApp.</p></div>
            <div class="acoes"><button class="botao" @click="alternarTema" aria-label="Alternar modo escuro"><svg><use href="#i-moon"/></svg> Tema</button><button class="botao primaria" @click="abrirCriacao"><svg><use href="#i-plus"/></svg> Nova sessão</button></div>
        </header>
        <div class="erro aviso" role="alert" x-show="erro" x-text="erro" x-cloak></div>
        <dl class="metricas" aria-label="Indicadores de operação">
            <div><dt>Sessões conectadas</dt><dd x-text="conectadas">—</dd><small x-text="totalSessoes">Aguardando API</small></div>
            <div><dt>RAM do processo</dt><dd x-text="ram">—</dd><small x-text="tipoRam">Memória PHP</small></div>
            <div><dt>CPU do processo</dt><dd x-text="cpu">—</dd><small x-text="io">I/O indisponível</small></div>
            <div><dt>Mensagens recebidas</dt><dd x-text="recebidas">—</dd><small x-text="enviadas">Tentativas de envio</small></div>
            <div><dt>Rede WhatsApp</dt><dd x-text="rede">—</dd><small>Tráfego WebSocket</small></div>
        </dl>
        <section id="sessoes" class="placa" aria-labelledby="titulo-sessoes">
            <header class="sec-cab"><div><h2 id="titulo-sessoes">Sessões</h2><p>Abra uma sessão para consultar o vínculo e acompanhar seus logs.</p></div><span class="pill" x-text="atualizacao">Atualizando</span></header>
            <form class="criar" x-show="criando" @submit.prevent="criar" x-cloak>
                <label for="nova-sessao">Nome da sessão</label><div class="acoes"><input id="nova-sessao" x-ref="nome" x-model="nome" maxlength="100" placeholder="Ex.: Atendimento"><button class="botao primaria" :disabled="ocupado">Criar e parear</button><button type="button" class="botao" @click="fecharCriacao">Cancelar</button></div>
            </form>
            <p class="vazio" x-show="vazio" x-cloak>Nenhuma sessão cadastrada. Use <strong>Nova sessão</strong> para iniciar o pareamento.</p>
            <div class="tabela-scroll" x-show="temSessoes" x-cloak>
                <table class="tabela-sessoes"><thead><tr><th scope="col">Sessão</th><th scope="col">Estado</th><th scope="col">Mensagens</th><th scope="col">Dados na fila</th><th scope="col" title="Estimativa dos dados da fila em memória; não é o RSS da sessão">RAM da fila</th><th scope="col" title="Operações lógicas da fila no SQLite por segundo; não é IOPS físico">I/O da fila</th><th scope="col" title="Payload WebSocket recebido e enviado por segundo">Rede WS</th><th scope="col">Operação</th></tr></thead>
                <tbody><template x-for="item in linhas" :key="item.uuid"><tr :class="item.classe">
                    <th scope="row"><button class="link-sessao" :id="item.botaoId" @click="abrirSessao(item.uuid)" x-text="item.nome"></button><small class="mono" x-text="item.curto" :title="item.uuid"></small></th>
                    <td><span class="pill" :class="item.estadoClasse" x-text="item.rotulo"></span></td><td x-text="item.trafego"></td><td x-text="item.fila"></td><td x-text="item.ramFila"></td><td x-text="item.ioFila"></td><td x-text="item.redeSessao"></td>
                    <td><div class="acoes"><button class="botao mini" @click="operar(item.uuid, item.operacao)" :disabled="item.bloqueada" x-text="item.acao"></button><button class="botao mini" x-show="item.qr_disponivel" @click="parear(item.uuid)">Ver QR</button><button class="botao mini" x-show="item.conectada" @click="abrirEnvio(item.uuid)">Enviar</button></div></td>
                </tr></template></tbody></table>
            </div>
            <p class="nota-sessoes" x-show="temSessoes">RAM estimada e I/O lógico referem-se à fila. Rede mostra o tráfego WebSocket da sessão.</p>
        </section>
        <section id="atividade" class="placa console" aria-labelledby="titulo-atividade">
            <header class="sec-cab"><div><h2 id="titulo-atividade">Atividade em tempo real</h2><p>Acompanhe eventos do WhatsApp por sessão.</p></div><span class="pill" :class="classeConexao" x-text="conexao"></span></header>
            <div class="filtro"><label for="sessao-filtro">Sessão</label><select id="sessao-filtro" :value="selecionada" @change="filtrar"><option value="">Todas as sessões</option><template x-for="item in sessoes" :key="item.uuid"><option :value="item.uuid" x-text="item.nome"></option></template></select><label class="log-toggle"><input type="checkbox" :checked="detalhes" @change="alternarDetalhes"> Logs completos</label></div>
            <p class="lacuna" x-show="detalhes" x-cloak>Captura ativa. O JSON pode mostrar mensagens, números e identificadores. Abra um evento para inspecionar.</p>
            <p class="lacuna" x-show="lacuna" x-cloak>Parte dos eventos anteriores saiu do histórico em memória.</p>
            <div class="log" role="region" aria-label="Eventos recentes" tabindex="0" x-ref="log"><p class="sem-eventos" x-show="semEventos">Os eventos desta seleção aparecerão aqui.</p>
                <ol><template x-for="linha in eventos" :key="linha.id"><li><time x-text="linha.relogio"></time><span x-text="linha.curto"></span><div><span x-show="!linha.json" x-text="linha.evento"></span><details x-show="linha.json" @toggle="mostrarJson"><summary x-text="linha.evento"></summary><button type="button" class="copiar" @click="copiarJson(linha.json)">Copiar JSON</button><pre x-text="linha.json"></pre></details></div></li></template></ol>
            </div>
            <footer><span class="status-copia" role="status" x-text="copiaStatus"></span>Até 400 eventos recentes. RAM por sessão não é isolável neste processo; a tabela mostra os dados atribuíveis à fila, não RAM.</footer>
        </section>
        </div>
        <section class="sessao-detalhe" x-show="sessaoAberta" x-cloak aria-labelledby="titulo-detalhe">
            <button class="botao voltar-sessoes" @click="voltarSessoes">Voltar para sessões</button>
            <header class="cabecalho">
                <div><div class="detalhe-titulo"><h1 id="titulo-detalhe" x-ref="tituloSessao" tabindex="-1" x-text="nomeSessao"></h1><span class="pill" :class="classeEstadoSessao" x-text="estadoSessao"></span></div><p class="mono" x-text="sessaoAberta"></p></div>
                <div class="acoes">
                    <button class="botao" @click="alternarTema"><svg><use href="#i-moon"/></svg> Tema</button>
                    <button class="botao" x-show="acaoSessao" :disabled="operacaoBloqueada" @click="operarSessao" x-text="acaoSessao"></button>
                    <button class="botao" x-show="qrSessao" @click="parear(sessaoAberta)">Ver QR</button>
                    <button class="botao primaria" x-show="sessaoConectada" @click="abrirEnvio(sessaoAberta)">Enviar mensagem</button>
                </div>
            </header>
            <p class="aviso erro" role="alert" x-show="erroDetalhe" x-text="erroDetalhe"></p>
            <p class="aviso erro" role="alert" x-show="erro" x-text="erro"></p>
            <div class="abas-sessao" role="tablist" aria-label="Detalhes da sessão" @keydown="tecladoAbas">
                <button id="aba-info" x-ref="abaInfo" role="tab" aria-controls="painel-info" :aria-selected="abaInfo" :tabindex="tabInfo" @click="irInfo">Informações</button>
                <button id="aba-chaves" x-ref="abaChaves" role="tab" aria-controls="painel-chaves" :aria-selected="abaChaves" :tabindex="tabChaves" @click="irChaves">Chaves</button>
                <button id="aba-logs" x-ref="abaLogs" role="tab" aria-controls="painel-logs" :aria-selected="abaLogs" :tabindex="tabLogs" @click="irLogs">Terminal de logs</button>
            </div>
            <div id="painel-info" role="tabpanel" aria-labelledby="aba-info" x-show="abaInfo" tabindex="0">
                <section class="placa detalhe-dados"><header class="sec-cab"><div><h2>Conta e conexão</h2><p>Identidade do dispositivo e versão do cliente WhatsApp Web.</p></div></header>
                <p class="vazio" role="status" x-show="carregandoDetalhe">Consultando os dados da sessão…</p>
                <dl class="lista-detalhe"><template x-for="linha in dadosConta" :key="linha.rotulo"><div><dt x-text="linha.rotulo"></dt><dd :class="linha.classe" x-text="linha.valor"></dd></div></template></dl></section>
            </div>
            <div id="painel-chaves" role="tabpanel" aria-labelledby="aba-chaves" x-show="abaChaves" tabindex="0">
                <section class="placa detalhe-dados"><header class="sec-cab"><div><h2>Identidade e vínculo</h2><p>Impressões SHA-256 das chaves públicas. Chaves privadas e segredos não são exibidos.</p></div></header>
                <dl class="lista-detalhe"><template x-for="linha in dadosChaves" :key="linha.rotulo"><div><dt x-text="linha.rotulo"></dt><dd :class="linha.classe" x-text="linha.valor"></dd></div></template></dl></section>
            </div>
            <section id="painel-logs" class="placa console terminal-sessao" role="tabpanel" aria-labelledby="aba-logs" x-show="abaLogs" tabindex="0">
                <header class="sec-cab"><div><h2>Terminal da sessão</h2><p>Eventos desta sessão em ordem de chegada.</p></div><span class="pill" :class="classeConexao" x-text="conexao"></span></header>
                <div class="terminal-barra"><label class="opcao-terminal"><input type="checkbox" :checked="detalhes" @change="alternarDetalhes"> Logs completos</label><button class="botao mini" @click="alternarRolagem" :aria-pressed="acompanhar" x-text="rotuloRolagem"></button><span role="status" x-text="copiaStatus"></span></div>
                <p class="lacuna" x-show="detalhes">JSON expandido automaticamente. Os eventos podem mostrar conteúdo e números reais.</p>
                <p class="lacuna" x-show="lacuna">O buffer girou durante a conexão. Parte dos eventos anteriores não está disponível.</p>
                <div class="log log-dedicado" role="region" aria-label="Log ao vivo da sessão" tabindex="0" x-ref="logSessao">
                    <p class="sem-eventos" x-show="semEventos">Aguardando eventos desta sessão…</p>
                    <ol><template x-for="linha in eventos" :key="linha.id"><li><time x-text="linha.relogio"></time><div><div class="linha-terminal"><span x-text="linha.evento"></span><button type="button" class="copiar" x-show="linha.json" @click="copiarJson(linha.json)">Copiar JSON</button></div><pre x-show="linha.json" x-text="linha.json"></pre></div></li></template></ol>
                </div>
                <footer>Até 400 eventos em memória. O conteúdo detalhado é capturado enquanto houver um observador com logs completos.</footer>
            </section>
        </section>
    </main>
</div>
<dialog x-ref="qrDialog" @close="limparQr" aria-labelledby="titulo-qr">
    <h2 id="titulo-qr">Parear dispositivo</h2><p>No celular, abra Aparelhos conectados e escaneie o QR.</p>
    <div class="qr"><img x-show="qrUrl" :src="qrUrl" alt="QR para conectar este dispositivo" width="240" height="240"><p x-show="qrEstado" x-text="qrEstado" role="status"></p></div>
    <form method="dialog"><button class="botao">Fechar</button></form>
</dialog>
<dialog x-ref="envioDialog" aria-labelledby="titulo-envio">
    <h2 id="titulo-envio">Enviar mensagem</h2><p>Informe um destinatário autorizado com DDI.</p>
    <form method="post" @submit.prevent="enviar" enctype="multipart/form-data">
        <label for="destino">Número</label><input id="destino" name="destino" inputmode="tel" pattern="\+?[0-9]{7,15}" required placeholder="5511999999999">
        <label for="tipo">Formato</label><select id="tipo" name="tipo" x-model="tipo"><option value="texto">Texto</option><option value="localizacao">Localização fixa</option><option value="imagem">Imagem</option><option value="audio">Áudio</option><option value="video">Vídeo</option><option value="documento">Documento</option></select>
        <div x-show="envioTexto"><label for="texto">Mensagem</label><textarea id="texto" name="texto" rows="4" :required="envioTexto"></textarea></div>
        <div x-show="envioLocal"><label for="latitude">Latitude</label><input id="latitude" name="latitude" type="number" min="-90" max="90" step="any" :required="envioLocal"><label for="longitude">Longitude</label><input id="longitude" name="longitude" type="number" min="-180" max="180" step="any" :required="envioLocal"></div>
        <div x-show="envioMidia"><label for="arquivo">Arquivo (até 8 MiB)</label><input id="arquivo" name="arquivo" type="file" :required="envioMidia"></div>
        <div x-show="envioLegenda"><label for="legenda">Legenda (opcional)</label><input id="legenda" name="legenda" maxlength="4096"></div>
        <div class="checkbox" x-show="envioAudio"><input id="voz" name="voz" type="checkbox"><label for="voz">Nota de voz (OGG Opus)</label></div>
        <p role="status" x-text="resultadoEnvio"></p><p class="erro" role="alert" x-show="erroEnvio" x-text="erroEnvio"></p>
        <div class="acoes"><button class="botao primaria" :disabled="envioBloqueado">Enviar</button><button type="button" class="botao" @click="fecharEnvio">Fechar</button></div>
    </form>
</dialog>
<?php endif ?>
</body>
</html>
