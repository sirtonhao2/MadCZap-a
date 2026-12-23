# PHP portátil para Linux

Os arquivos `.tar.xz` são os pacotes oficiais [Swoole CLI v6.3.2.0](https://github.com/swoole/swoole-cli/releases/tag/v6.3.2.0), com PHP 8.4.27 e Swoole 6.3.2 integrado. Cada pacote conserva o `LICENSE` publicado pelo fornecedor.

| Arquivo | SHA-256 da publicação |
| --- | --- |
| `swoole-cli-v6.3.2-linux-x64.tar.xz` | `ebf69e6d980c87e54d83224049383ac2186ea18b3d519d011120d794abe36919` |
| `swoole-cli-v6.3.2-linux-arm64.tar.xz` | `638c5d45fe14c2fd65ae0daad8f3d22a5350fa05db15d33c880c38862beb2527` |

Na primeira execução, `sh iniciar.sh --check` verifica o SHA-256 do pacote da arquitetura atual e extrai apenas o binário para esta pasta, sem baixar nada. São necessários `tar`, `xz`, `sha256sum`, `mktemp` e permissão de escrita nesta pasta na primeira vez. O binário extraído é reutilizado nos próximos inícios. Para uma implantação com a árvore de código somente leitura, prepare o binário durante a implantação ou forneça `PHP_BIN` explicitamente. Não aponte para o `php.exe` do Windows no Linux.
