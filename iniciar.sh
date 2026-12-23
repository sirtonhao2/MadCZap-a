#!/bin/sh
set -eu
cd "$(dirname "$0")"
case "$(uname -s)" in
    Linux)
        if [ -z "${PHP_BIN:-}" ]; then
            case "$(uname -m)" in
                x86_64|amd64)
                    arquitetura=x64
                    checksum=ebf69e6d980c87e54d83224049383ac2186ea18b3d519d011120d794abe36919
                    ;;
                aarch64|arm64)
                    arquitetura=arm64
                    checksum=638c5d45fe14c2fd65ae0daad8f3d22a5350fa05db15d33c880c38862beb2527
                    ;;
                *)
                    printf '%s\n' 'Sem PHP com Swoole local para esta arquitetura. Defina PHP_BIN explicitamente.' >&2
                    exit 1
                    ;;
            esac
            PHP_API_HOME=$(cd ./resources/php && pwd -P)
            runtime="$PHP_API_HOME/linux"
            nome="swoole-cli-v6.3.2-linux-$arquitetura"
            PHP_BIN="$runtime/$nome"
            if [ ! -x "$PHP_BIN" ]; then
                arquivo="$runtime/$nome.tar.xz"
                if [ ! -r "$arquivo" ]; then
                    printf 'Pacote local do PHP com Swoole não encontrado: %s\n' "$arquivo" >&2
                    exit 1
                fi
                for ferramenta in sha256sum mktemp tar xz; do
                    if ! command -v "$ferramenta" >/dev/null 2>&1; then
                        printf 'A preparação do PHP local requer %s.\n' "$ferramenta" >&2
                        exit 1
                    fi
                done
                calculado=$(sha256sum < "$arquivo")
                if [ "${calculado%% *}" != "$checksum" ]; then
                    printf 'SHA-256 inválido no pacote do PHP: %s\n' "$arquivo" >&2
                    exit 1
                fi
                temporario=$(mktemp "$runtime/.$nome.XXXXXX")
                trap 'rm -f -- "$temporario"' EXIT
                trap 'exit 1' HUP INT TERM
                tar -xJOf "$arquivo" swoole-cli > "$temporario"
                chmod 755 "$temporario"
                mv -f -- "$temporario" "$PHP_BIN"
                trap - EXIT HUP INT TERM
            fi
            PHPRC="$runtime/php-cli.ini"
            PHP_INI_SCAN_DIR=
            export PHP_API_HOME PHPRC PHP_INI_SCAN_DIR
            exec "$PHP_BIN" -c "$PHPRC" ./inciar.php "$@"
        fi
        ;;
    MINGW*|MSYS*|CYGWIN*)
        if [ -z "${PHP_BIN:-}" ] && [ -x ./resources/php/php.exe ]; then
            if command -v cygpath >/dev/null 2>&1; then
                PHP_API_HOME=$(cygpath -am ./resources/php)
            else
                PHP_API_HOME=$(cd ./resources/php && pwd -W)
            fi
            PHPRC=$PHP_API_HOME
            export PHP_API_HOME PHPRC
            PHP_BIN=./resources/php/php.exe
        fi
        ;;
esac
exec "${PHP_BIN:-php}" ./inciar.php "$@"
