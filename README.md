# MadCZap-a — API para WhatsApp

API para operar múltiplas sessões do WhatsApp, com pareamento por QR, envio de mensagens e recebimento ao vivo. Inclui painel administrativo, HTTP versionado e WebSocket por sessão. Usa PHP, Slim 4, Swoole e SQLite e escuta apenas localmente por padrão.

> **Projeto não oficial.** O MadCZap-a não faz parte da Meta nem do WhatsApp e não é afiliado, endossado, patrocinado ou mantido por nenhuma dessas empresas. As marcas pertencem aos respectivos titulares. Use por sua conta e risco. Mudanças no WhatsApp podem interromper o funcionamento da integração, e o uso pode levar a restrições ou suspensão da conta. Você é responsável por respeitar os termos do serviço, obter as autorizações necessárias e proteger os dados pessoais e as credenciais.

## Instalação

Requer Git e Composer 2. O projeto contém o PHP com Swoole para Windows x64 e Swoole CLI para Linux x64 e ARM64. Se preferir usar outro PHP CLI compatível, defina `PHP_BIN`. Em Linux, a primeira execução de `iniciar.sh` prepara e verifica o binário local; requer `tar`, `xz`, `sha256sum` e `mktemp`.

**Windows (PowerShell)**

```powershell
if (!(Test-Path .env)) { Copy-Item .env.example .env }
$env:PHP_API_HOME = (Resolve-Path .\resources\php).Path
$env:PHPRC = $env:PHP_API_HOME
$php = Join-Path $env:PHP_API_HOME php.exe
& $php C:\ProgramData\ComposerSetup\bin\composer.phar install
.\iniciar.bat --check
.\iniciar.bat
```

Use o caminho do seu `composer.phar` se for diferente.

**Linux**

```sh
cp -n .env.example .env
# Numa cópia sem vendor, este primeiro check prepara o PHP
# e informa que ainda falta instalar as dependências.
sh iniciar.sh --check
case $(uname -m) in
  x86_64|amd64) arch=x64 ;;
  aarch64|arm64) arch=arm64 ;;
  *) exit 1 ;;
esac
export PHP_API_HOME="$PWD/resources/php"
export PHPRC="$PHP_API_HOME/linux/php-cli.ini"
PHP_INI_SCAN_DIR= "$PHP_API_HOME/linux/swoole-cli-v6.3.2-linux-$arch" /caminho/composer.phar install
sh iniciar.sh --check
sh iniciar.sh
```

Edite `.env` antes de iniciar. Abra o painel em [http://127.0.0.1:9501/](http://127.0.0.1:9501/) e verifique a saúde em `/api/v1/health`. O diretório `storage/` é criado no primeiro início. Sessões, tokens e logs locais não fazem parte do repositório.

## Autenticação

`APP_ADMIN_USER` e `APP_ADMIN_PASSWORD` configuram o painel. `APP_API_AUTH` e `APP_WEBSOCKET_AUTH` configuram HTTP e WebSocket de integração de forma independente:

| Modo | Como conectar |
| --- | --- |
| `bearer` | `Authorization: Bearer <token>`. Use `APP_API_BEARER_TOKEN`; se vazio, o serviço cria e reutiliza `storage/sessoes/api.token`. |
| `jwt` | `Authorization: Bearer <JWT>`. Informe 64 caracteres hexadecimais aleatórios em `APP_JWT_SECRET`. Emita um token de uma hora com `.\iniciar.bat --emitir-jwt` ou `sh iniciar.sh --emitir-jwt`. |
| `none` | Sem cabeçalho de autenticação, somente para uso local. No WebSocket, o UUID da sessão continua obrigatório. |

O WebSocket protegido requer um cliente que possa enviar `Authorization` no handshake; `new WebSocket()` no navegador não permite esse cabeçalho. O terminal do painel usa o próprio login, independentemente desses modos. Guarde tokens e segredos fora de logs e do Git.
Para gerar o segredo JWT, use `openssl rand -hex 32` ou rode o PHP da API com `-r 'echo bin2hex(random_bytes(32)), PHP_EOL;'` e coloque o resultado no `.env` local.

### IP e porta de escuta

Por padrão, `APP_HOST=127.0.0.1` e `APP_PORT=9501` aceitam conexões só na máquina local. `APP_HOST=0.0.0.0` escuta em todas as interfaces IPv4; também é possível indicar o IP de uma interface específica. `0.0.0.0` é um endereço de escuta: use o IP real da máquina para acessar o painel.

Exemplo para uma rede privada (ajuste o IP e configure sua própria senha):

```dotenv
APP_HOST=0.0.0.0
APP_PORT=9501
APP_ORIGIN=http://192.168.1.20:9501
APP_API_AUTH=bearer
APP_WEBSOCKET_AUTH=bearer
```

`APP_ORIGIN` é a URL de origem que o navegador realmente acessa; ela não muda a interface de escuta. Fora do endereço local, o servidor exige uma senha própria de pelo menos 12 bytes e rejeita `none` no HTTP e no WebSocket de integração habilitado. O Swoole desta aplicação serve HTTP/WS sem TLS por padrão. Não exponha a porta diretamente à internet; restrinja-a no firewall ou a uma VPN. Para tráfego fora de uma rede confiável, use uma camada TLS confiável e `APP_ORIGIN=https://…`; trocar só a variável não ativa TLS.

## Sessões e mensagens

- `POST /api/v1/sessions` cadastra uma sessão; `GET /api/v1/sessions` lista os UUIDs.
- `GET /api/v1/sessions/{uuid}/qr` devolve o QR; `POST .../{uuid}/start` e `POST .../{uuid}/stop` retomam ou param a sessão.
- `POST /api/v1/sessions/{uuid}/send` envia mensagens; `GET /api/v1/sessions/{uuid}/messages/{id}` consulta o resultado.
- `ws://127.0.0.1:9501/api/websocket/{uuid}` aceita comandos como `{"action":"start"}` e entrega eventos como `qr`, `status` e `message`. Use um UUID já cadastrado.

O mesmo JSON funciona no HTTP e no WebSocket (número reservado para exemplo):

```json
{"tipo":"texto","destino":"12025550123","texto":"Olá!"}
```

O servidor gera o ID. Repetições idênticas na mesma sessão são deduplicadas em memória por 5 segundos. O WebSocket não mantém histórico de mensagens recebidas. Faça envios apenas para destinatários autorizados.

## Testes e licença

Execute `composer test` com o PHP da API. Os testes usam bancos descartáveis e transporte WhatsApp simulado, sem contas reais.

O código próprio é público sob a [licença proprietária do MadCZap-a](LICENSE.MD). A licença permite forks públicos gratuitos com os créditos preservados e permite cobrar pelo serviço hospedado, mas não permite revender o software nem se passar pelo projeto original. Não é uma licença de código aberto. Os componentes de terceiros mantêm suas próprias licenças.
