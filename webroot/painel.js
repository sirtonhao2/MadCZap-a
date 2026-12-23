'use strict';

const api = '/api/v1';
const estados = { conectada: 'Conectada', inativa: 'Inativa', aguardando_pareamento: 'Aguardando pareamento', reconectando: 'Reconectando', iniciando: 'Iniciando', conectando: 'Conectando', autenticando: 'Autenticando', pareada: 'Pareada', encerrando: 'Encerrando', desconectada: 'Desconectada', desvinculada: 'Desvinculada', renovando_qr: 'Renovando QR', confirmacao_necessaria: 'Confirmação necessária' };
const num = new Intl.NumberFormat('pt-BR', { maximumFractionDigits: 1 });
const bytes = (n) => n == null ? '—' : n >= 1048576 ? `${num.format(n / 1048576)} MiB` : n >= 1024 ? `${num.format(n / 1024)} KiB` : `${num.format(n)} B`;
const hora = (iso) => new Date(iso).toLocaleTimeString('pt-BR');
const simNao = (valor) => valor == null ? '—' : valor ? 'Sim' : 'Não';
const campo = (rotulo, valor, classe = '') => ({ rotulo, valor: valor ?? '—', classe });
const sessaoUrl = (uuid) => `${api}/sessions/${encodeURIComponent(uuid)}`;

document.documentElement.dataset.theme = localStorage.getItem('wa.theme') ?? (matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light');

document.addEventListener('alpine:init', () => {
    Alpine.data('central', () => {
        let ws, intervalo, qrTimer, timerReconexao, retry = 500, cursor = 0, qrGeracao = 0, monitorando = false, envio = null, detalhePedido;
        return {
            usuario: '', senha: '', ocupado: false, erro: '', criando: false, nome: '',
            sessoes: [], metricas: null, carregado: false, ultima: '', selecionada: '',
            sessaoAberta: '', detalhe: null, aba: 'info', erroDetalhe: '', carregandoDetalhe: false, acompanhar: true,
            conexao: 'Conectando', classeConexao: 'atencao', eventos: [], lacuna: false, detalhes: false, copiaStatus: '',
            qrUrl: null, qrEstado: '', tipo: 'texto', resultadoEnvio: '', erroEnvio: '', enviando: false,
            get conectadas() { return this.carregado ? this.sessoes.filter((s) => s.estado === 'conectada').length : '—'; },
            get totalSessoes() { return this.carregado ? `${this.sessoes.length} cadastradas` : 'Aguardando API'; },
            get ram() { return bytes(this.metricas?.processo.rss_bytes ?? this.metricas?.processo.php_bytes); },
            get tipoRam() { return this.metricas?.processo.rss_bytes == null ? 'Alocação do PHP' : 'Memória residente (RSS)'; },
            get cpu() { const n = this.metricas?.processo.cpu_percentual; return n == null ? '—' : `${num.format(n)}%`; },
            get io() { const n = this.metricas?.processo.io_chamadas_por_s; return n == null ? 'I/O indisponível' : `${num.format(n)} chamadas de I/O/s`; },
            get rede() { const n = this.metricas?.processo.ws_bytes_por_s; return n == null ? '—' : `${bytes(n)}/s`; },
            get recebidas() { return this.metricas?.totais.recebidas ?? '—'; },
            get enviadas() { return this.metricas ? `${this.metricas.totais.envios_tentados} tentativas de envio` : 'Tentativas de envio'; },
            get atualizacao() { return this.ultima ? `Atualizado às ${this.ultima}` : 'Aguardando API'; },
            get vazio() { return this.carregado && this.sessoes.length === 0; },
            get temSessoes() { return this.sessoes.length > 0; },
            get semEventos() { return this.eventos.length === 0; },
            get abaInfo() { return this.aba === 'info'; },
            get abaChaves() { return this.aba === 'chaves'; },
            get abaLogs() { return this.aba === 'logs'; },
            get tabInfo() { return this.abaInfo ? '0' : '-1'; },
            get tabChaves() { return this.abaChaves ? '0' : '-1'; },
            get tabLogs() { return this.abaLogs ? '0' : '-1'; },
            get linhaSessao() { return this.linhas.find((s) => s.uuid === this.sessaoAberta); },
            get nomeSessao() { return this.detalhe?.nome ?? this.linhaSessao?.nome ?? 'Sessão'; },
            get estadoSessao() { return this.linhaSessao?.rotulo ?? 'Consultando'; },
            get classeEstadoSessao() { return this.linhaSessao?.estadoClasse ?? ''; },
            get acaoSessao() { return this.linhaSessao?.acao ?? ''; },
            get qrSessao() { return this.linhaSessao?.qr_disponivel ?? false; },
            get sessaoConectada() { return this.linhaSessao?.conectada ?? false; },
            get operacaoBloqueada() { return this.linhaSessao?.bloqueada ?? true; },
            get rotuloRolagem() { return this.acompanhar ? 'Pausar rolagem' : 'Seguir ao vivo'; },
            get dadosConta() {
                if (!this.detalhe) return [];
                const c = this.detalhe.conta;
                const d = this.detalhe.criada_em ? new Date(this.detalhe.criada_em).toLocaleString('pt-BR') : null;
                const versao = c.versao_web ? `${c.versao_web}${c.origem_versao === 'armazenamento' ? ' (salva)' : ''}` : null;
                return [campo('Telefone', c.telefone, 'mono'), campo('Nome de exibição', c.nome_exibicao), campo('Usuário', c.usuario),
                    campo('Versão WhatsApp Web', versao, 'mono'), campo('Versão mobile', c.versao_mobile, 'mono'),
                    campo('Plataforma', c.plataforma), campo('Transporte', c.transporte), campo('Papel', ({ companion: 'Dispositivo vinculado', primary: 'Principal' })[c.papel] ?? c.papel),
                    campo('JID da conta', c.jid, 'mono'), campo('JID do dispositivo', c.jid_dispositivo, 'mono'), campo('LID', c.lid, 'mono'),
                    campo('ID do dispositivo', c.dispositivo_id), campo('Cadastrada em', d), campo('Retomada automática', simNao(this.detalhe.retomada_automatica))];
            },
            get dadosChaves() {
                if (!this.detalhe) return [];
                const c = this.detalhe.chaves;
                const rotulos = { ausentes: 'Não armazenadas', vinculadas: 'Vinculadas', revogadas: 'Revogadas', nao_vinculadas: 'Não vinculadas', indisponiveis: 'Não foi possível ler' };
                return [campo('Estado', rotulos[c.estado] ?? c.estado), campo('ID de registro', c.registro_id, 'mono'),
                    campo('ID da pré-chave assinada', c.pre_chave_id, 'mono'), campo('Servidor tem pré-chaves', simNao(c.servidor_tem_pre_chaves)),
                    campo('Identidade pública · SHA-256', c.impressao_identidade, 'mono'), campo('Noise pública · SHA-256', c.impressao_noise, 'mono'),
                    campo('Pré-chave pública · SHA-256', c.impressao_pre_chave, 'mono')];
            },
            get envioTexto() { return this.tipo === 'texto'; },
            get envioLocal() { return this.tipo === 'localizacao'; },
            get envioMidia() { return !this.envioTexto && !this.envioLocal; },
            get envioAudio() { return this.tipo === 'audio'; },
            get envioLegenda() { return this.envioMidia && !this.envioAudio; },
            get envioBloqueado() { return this.enviando || Boolean(envio?.id); },
            get linhas() {
                return this.sessoes.map((s) => {
                    const m = this.metricas?.sessoes[s.uuid];
                    const selecionada = s.uuid === this.selecionada;
                    return { ...s, selecionada, classe: selecionada ? 'selecionada' : '', curto: s.uuid.slice(0, 8), botaoId: `sessao-${s.uuid}`,
                        rotulo: estados[s.estado] ?? s.estado, estadoClasse: s.estado === 'conectada' ? 'ok' : (s.estado === 'inativa' ? '' : 'atencao'),
                        conectada: s.estado === 'conectada', operacao: s.estado === 'inativa' ? 'start' : 'stop',
                        bloqueada: this.ocupado || s.estado === 'encerrando', acao: s.estado === 'inativa' ? 'Iniciar' : 'Parar',
                        trafego: m ? `${m.recebidas} receb. / ${m.envios_tentados} tent.` : '—',
                        fila: m ? `${m.fila_itens} · ${bytes(m.fila_bytes_logicos)}` : '—',
                        ramFila: bytes(m?.fila_ram_bytes_estimados),
                        ioFila: m?.io_fila_por_s == null ? '—' : `${num.format(m.io_fila_por_s)} op/s`,
                        redeSessao: m?.ws_bytes_por_s == null ? '—' : `${bytes(m.ws_bytes_por_s)}/s` };
                });
            },
            init() {
                if (document.body.dataset.auth !== '1') return;
                this.atualizar();
                this.conectar();
                intervalo = setInterval(() => this.atualizar(), 5000);
            },
            destroy() { clearInterval(intervalo); clearTimeout(timerReconexao); clearTimeout(qrTimer); detalhePedido?.abort(); const antiga = ws; ws = null; antiga?.close(); },
            alternarTema() {
                const tema = document.documentElement.dataset.theme === 'dark' ? 'light' : 'dark';
                document.documentElement.dataset.theme = tema;
                localStorage.setItem('wa.theme', tema);
            },
            async requisitar(path, options = {}) {
                const res = await fetch(path, { cache: 'no-store', ...options });
                if (res.status === 401 && document.body.dataset.auth === '1') { location.assign('/'); throw new Error('Sessão do painel expirada.'); }
                if (!res.ok) {
                    const dados = await res.json().catch(() => ({}));
                    throw new Error(dados.erro ?? `A API respondeu HTTP ${res.status}.`);
                }
                return res;
            },
            async json(path, body) {
                return this.requisitar(path, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) });
            },
            async entrar() {
                if (this.ocupado) return;
                this.ocupado = true; this.erro = '';
                try { await this.json(`${api}/auth/login`, { usuario: this.usuario, senha: this.senha }); location.assign('/'); }
                catch (e) { this.erro = e.message; } finally { this.ocupado = false; }
            },
            async sair() {
                try { await this.json(`${api}/auth/logout`, {}); location.assign('/'); }
                catch (e) { this.erro = e.message; }
            },
            async atualizar() {
                if (monitorando) return;
                monitorando = true;
                try {
                    const [s, m] = await Promise.all([this.requisitar(`${api}/sessions`), this.requisitar(`${api}/metrics`)]);
                    this.sessoes = (await s.json()).sessoes;
                    this.metricas = await m.json();
                    this.carregado = true; this.ultima = hora(Date.now());
                    if (this.erro.startsWith('Falha ao atualizar:')) this.erro = '';
                    if (this.sessaoAberta && !this.abaLogs) this.carregarDetalhe();
                    const corrente = envio;
                    if (corrente?.id && this.$refs.envioDialog.open) {
                        const consulta = await this.requisitar(`${sessaoUrl(corrente.uuid)}/messages/${encodeURIComponent(corrente.id)}`);
                        const dados = await consulta.json();
                        if (envio === corrente) this.resultadoEnvio = `Estado: ${dados.estado.replaceAll('_', ' ')}.`;
                    }
                } catch (e) { this.erro = `Falha ao atualizar: ${e.message}`; }
                finally { monitorando = false; }
            },
            abrirCriacao() { this.criando = true; this.$nextTick(() => this.$refs.nome.focus()); },
            fecharCriacao() { this.criando = false; },
            async criar() {
                if (this.ocupado) return;
                this.ocupado = true; this.erro = '';
                try {
                    const res = await this.json(`${api}/sessions`, this.nome.trim() ? { nome: this.nome.trim() } : {});
                    const dados = await res.json(); this.nome = ''; this.criando = false;
                    await this.atualizar(); this.parear(dados.uuid);
                } catch (e) { this.erro = e.message; } finally { this.ocupado = false; }
            },
            async operar(uuid, acao) {
                if (this.ocupado) return;
                this.ocupado = true; this.erro = '';
                try { await this.json(`${sessaoUrl(uuid)}/${acao}`, {}); await this.atualizar(); }
                catch (e) { this.erro = e.message; } finally { this.ocupado = false; }
            },
            operarSessao() { if (this.linhaSessao) this.operar(this.sessaoAberta, this.linhaSessao.operacao); },
            abrirSessao(uuid) {
                detalhePedido?.abort(); detalhePedido = null;
                this.sessaoAberta = uuid; this.detalhe = null; this.aba = 'info'; this.erroDetalhe = '';
                this.selecionada = uuid; this.detalhes = false; this.reiniciarEventos(); this.carregarDetalhe();
                this.$nextTick(() => this.$refs.tituloSessao.focus());
            },
            fecharSessao() {
                if (!this.sessaoAberta) return;
                detalhePedido?.abort(); detalhePedido = null;
                this.sessaoAberta = ''; this.detalhe = null; this.aba = 'info'; this.detalhes = false; this.selecionada = '';
                this.reiniciarEventos();
            },
            voltarSessoes() {
                const uuid = this.sessaoAberta;
                this.fecharSessao();
                this.$nextTick(() => document.getElementById(`sessao-${uuid}`)?.focus());
            },
            async carregarDetalhe() {
                const uuid = this.sessaoAberta;
                if (!uuid || detalhePedido) return;
                const pedido = detalhePedido = new AbortController();
                this.carregandoDetalhe = !this.detalhe;
                try {
                    const res = await this.requisitar(`${sessaoUrl(uuid)}/details`, { signal: pedido.signal });
                    const dados = await res.json();
                    if (detalhePedido === pedido) { this.detalhe = dados; this.erroDetalhe = ''; }
                } catch (e) {
                    if (detalhePedido === pedido && e.name !== 'AbortError') this.erroDetalhe = `Falha ao consultar a sessão: ${e.message}`;
                } finally {
                    if (detalhePedido === pedido) { detalhePedido = null; this.carregandoDetalhe = false; }
                }
            },
            irInfo() { this.mudarAba('info'); },
            irChaves() { this.mudarAba('chaves'); },
            irLogs() { this.mudarAba('logs'); },
            mudarAba(aba) {
                if (this.aba === aba) return;
                const anterior = this.aba; this.aba = aba;
                if (aba === 'logs' || anterior === 'logs') {
                    this.detalhes = aba === 'logs'; this.acompanhar = true; this.reiniciarEventos();
                }
                if (aba !== 'logs') this.carregarDetalhe();
            },
            tecladoAbas(e) {
                const abas = ['info', 'chaves', 'logs'];
                const i = abas.indexOf(this.aba);
                const proxima = ({ ArrowRight: (i + 1) % 3, ArrowLeft: (i + 2) % 3, Home: 0, End: 2 })[e.key];
                if (proxima == null) return;
                e.preventDefault(); this.mudarAba(abas[proxima]);
                [this.$refs.abaInfo, this.$refs.abaChaves, this.$refs.abaLogs][proxima].focus();
            },
            reiniciarEventos() { this.eventos = []; this.lacuna = false; this.copiaStatus = ''; cursor = 0; retry = 500; this.conectar(); },
            selecionar(uuid) {
                if (uuid === this.selecionada) return;
                this.selecionada = uuid; this.reiniciarEventos();
            },
            filtrar(evento) { this.selecionar(evento.target.value); },
            alternarDetalhes(evento) { this.detalhes = evento.target.checked; this.reiniciarEventos(); },
            alternarRolagem() {
                this.acompanhar = !this.acompanhar;
                const log = this.$refs.logSessao;
                if (this.acompanhar) log.scrollTop = log.scrollHeight;
            },
            mostrarJson(evento) {
                const item = evento.target;
                if (!item.open) return;
                const log = this.$refs.log;
                log.scrollTop += item.getBoundingClientRect().top - log.getBoundingClientRect().top - 12;
            },
            async copiarJson(json) {
                this.copiaStatus = '';
                try { await navigator.clipboard.writeText(json); this.copiaStatus = 'JSON copiado.'; }
                catch { this.erro = 'Não foi possível copiar. Selecione o texto do JSON manualmente.'; }
            },
            conectar() {
                clearTimeout(timerReconexao);
                ws?.close(); this.conexao = 'Conectando'; this.classeConexao = 'atencao';
                const url = new URL(`${api}/events`, location.href); url.protocol = location.protocol === 'https:' ? 'wss:' : 'ws:';
                url.search = new URLSearchParams({ session: this.selecionada, after: String(cursor), details: this.detalhes ? '1' : '0' });
                const atual = ws = new WebSocket(url);
                atual.onopen = () => { if (ws === atual) { retry = 500; this.conexao = 'Ao vivo'; this.classeConexao = 'ok'; } };
                atual.onmessage = (e) => {
                    if (ws !== atual) return;
                    const lote = JSON.parse(e.data);
                    const dedicado = this.sessaoAberta && this.abaLogs;
                    const log = dedicado ? this.$refs.logSessao : this.$refs.log;
                    const rolar = dedicado ? this.acompanhar : !log.querySelector('details[open]') && log.scrollHeight - log.scrollTop - log.clientHeight < 45;
                    if (lote.cursor < cursor) this.eventos = [];
                    cursor = lote.cursor; this.lacuna ||= lote.lacuna;
                    if (lote.eventos.length) {
                        this.eventos = this.eventos.concat(lote.eventos.map((l) => ({ ...l, curto: l.uuid.slice(0, 8), relogio: hora(l.hora) }))).slice(-400);
                        if (rolar) this.$nextTick(() => { log.scrollTop = log.scrollHeight; });
                    }
                };
                atual.onclose = () => {
                    if (ws !== atual) return;
                    this.conexao = 'Reconectando'; this.classeConexao = 'atencao';
                    timerReconexao = setTimeout(() => this.conectar(), retry); retry = Math.min(10000, retry * 2);
                };
            },
            parear(uuid) {
                this.selecionar(uuid); this.limparQr();
                this.qrEstado = 'Aguardando o código de pareamento…'; this.$refs.qrDialog.showModal();
                this.atualizarQr(uuid, qrGeracao);
            },
            async atualizarQr(uuid, geracao) {
                try {
                    const res = await fetch(`${sessaoUrl(uuid)}/qr`, { cache: 'no-store' });
                    if (geracao !== qrGeracao) return;
                    if (res.status === 401) { location.assign('/'); return; }
                    if (res.status === 409) { this.qrEstado = 'QR indisponível. Verifique o estado da sessão.'; this.qrUrl = null; await this.atualizar(); return; }
                    if (res.status === 200) { this.qrEstado = ''; this.qrUrl = `${sessaoUrl(uuid)}/qr?t=${Date.now()}`; }
                    else { this.qrUrl = null; this.qrEstado = 'Aguardando o código de pareamento…'; }
                } catch { this.qrEstado = 'Sem resposta da API. Tentando novamente…'; }
                if (geracao === qrGeracao) qrTimer = setTimeout(() => this.atualizarQr(uuid, geracao), 2500);
            },
            limparQr() { ++qrGeracao; clearTimeout(qrTimer); this.qrUrl = null; },
            abrirEnvio(uuid) {
                const dialog = this.$refs.envioDialog;
                dialog.querySelector('form').reset(); this.tipo = 'texto'; this.resultadoEnvio = ''; this.erroEnvio = '';
                envio = { uuid }; this.selecionar(uuid); dialog.showModal();
            },
            fecharEnvio() { if (!this.enviando) this.$refs.envioDialog.close(); },
            async enviar(evento) {
                if (!envio || this.envioBloqueado) return;
                const dados = new FormData(evento.target);
                const corrente = envio;
                const corpo = { tipo: this.tipo, destino: dados.get('destino') };
                const headers = {};
                let body;
                if (this.envioMidia) {
                    body = new FormData(); body.set('tipo', corpo.tipo); body.set('destino', corpo.destino); body.set('arquivo', dados.get('arquivo'));
                    if (this.envioLegenda && dados.get('legenda')) body.set('legenda', dados.get('legenda'));
                    if (this.envioAudio && dados.has('voz')) body.set('voz', 'true');
                } else {
                    if (this.envioTexto) corpo.texto = dados.get('texto');
                    if (this.envioLocal) { corpo.latitude = Number(dados.get('latitude')); corpo.longitude = Number(dados.get('longitude')); }
                    headers['Content-Type'] = 'application/json'; body = JSON.stringify(corpo);
                }
                this.enviando = true; this.erroEnvio = ''; this.resultadoEnvio = 'Consultando a API…';
                try {
                    const res = await this.requisitar(`${sessaoUrl(corrente.uuid)}/send`, { method: 'POST', headers, body });
                    const r = await res.json(); corrente.id = r.id; this.resultadoEnvio = `Estado: ${r.estado.replaceAll('_', ' ')}.`;
                } catch (e) { this.erroEnvio = `${e.message} Se a resposta não chegou, confira antes de enviar outra vez.`; this.resultadoEnvio = ''; }
                finally { this.enviando = false; }
            }
        };
    });
});
