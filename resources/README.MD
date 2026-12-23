# Recursos de protocolo

A origem é [mvo-whats-php na revisão `6a9bdbe0fd1ebb65644dbe0b451e26ab20400f7c`](https://github.com/mmhospedagem/mvo-whats-php/tree/6a9bdbe0fd1ebb65644dbe0b451e26ab20400f7c), instalado pelo Composer em `vendor/mmhospedagem/mvo-whats-php`. Consulte [os avisos de terceiros](THIRD_PARTY_NOTICES.md), [a licença MIT do MVO](licenses/mvo-MIT.txt) e [a licença do WAProto](licenses/wa-proto-Apache-2.0.txt).

| Arquivo | Uso |
| --- | --- |
| `WAProto.proto` | Fonte das definições Protobuf, sem alterações locais. |
| `WAProto.compatibility.json` | Tipos históricos aceitos pelo gerador. |
| `WAProto.schema.json` | Descritor lido pelo SchemaCodec em tempo de execução. |
| `WAProto.metadata.json` | Proveniência e hashes da cópia local. |
| `tokens.json` | Vocabulário binário WAP por índice. A ordem faz parte do protocolo. |

Em 23/12/2026, a fonte nessa revisão tinha SHA-256 `fd004cd57cbf8a3357dd90ac539ead4c9448d823e0dec9e136a0bb196f865159`. O descritor original indicava outra origem. Gerar o esquema novamente com o compilador MVO preservou as mensagens, enums, campos e regras de compatibilidade. A única diferença foi o hash de origem. O descritor local corresponde byte a byte ao resultado regenerado, com SHA-256 `84ebe09f50ce1ad1b8ce874b2d5844b70e5baa1dadd295df78f9c057605d35ca`. Os dois hashes foram atualizados nos metadados locais.

Para atualizar, compare a revisão, as licenças, a fonte, as regras de compatibilidade e o dicionário. Use o gerador da mesma revisão em um arquivo temporário e revise as diferenças antes de atualizar o descritor e seus hashes. Exemplo a partir da raiz com Python 3.10 ou superior em PowerShell.

```powershell
python .\vendor\mmhospedagem\mvo-whats-php\tools\generate_schema.py --source .\resources\WAProto.proto --compatibility .\resources\WAProto.compatibility.json --output "$env:TEMP\WAProto.candidato.json"
```

Os codecs de `src/Protocolo` usam o namespace `App\Protocolo`. O Composer carrega os aliases dos nomes antigos em `plugins/MvoProtocolo/bootstrap.php`. Execute `composer test` com o PHP da API antes de atualizar a instalação. O carregamento usa caminhos relativos ao projeto e dispensa Python durante a operação normal.
