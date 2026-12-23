<?php
declare(strict_types=1);

use MVO\Message\ContentBuilder;
use MVO\Protocol\BinaryCodec;
use MVO\Protocol\BinaryNode;
use MVO\Protocol\Protobuf;
use MVO\Protocol\SchemaCodec;

require dirname(__DIR__) . '/vendor/autoload.php';

function conferir(bool $ok, string $caso): void
{
    if (!$ok) {
        throw new RuntimeException('Falha em ' . $caso);
    }
}

$raiz = dirname(__DIR__);
foreach ([BinaryCodec::class, SchemaCodec::class, Protobuf::class] as $nome) {
    $classe = new ReflectionClass($nome);
    conferir(dirname($classe->getFileName()) === realpath($raiz . '/src/Protocolo'), 'codec local');
}
$base = $raiz . '/resources/';
$meta = json_decode(file_get_contents($base . 'WAProto.metadata.json'), true, flags: JSON_THROW_ON_ERROR);
foreach (['source' => 'proto', 'descriptor' => 'schema.json', 'compatibility' => 'compatibility.json'] as $campo => $arquivo) {
    conferir(hash_file('sha256', $base . 'WAProto.' . $arquivo) === $meta[$campo . 'Sha256'], $arquivo);
}
$descritor = json_decode(file_get_contents($base . 'WAProto.schema.json'), true, flags: JSON_THROW_ON_ERROR);
conferir($descritor['sourceSha256'] === $meta['sourceSha256'], 'descritor gerado com o proto local');
conferir($descritor['compatibilitySha256'] === $meta['compatibilitySha256'], 'regras de compatibilidade');
conferir(count(SchemaCodec::messageTypes()) === $meta['counts']['messages'], 'tipos WAProto');
$binario = new BinaryCodec();
$no = new BinaryNode('iq', ['type' => 'get']);
conferir(bin2hex($binario->encode($no)) === 'f803190429', 'vetor WAP do MVO');
conferir($binario->decode(hex2bin('f803190429')) == $no, 'decodificação WAP');
$dicionario = json_decode(file_get_contents($base . 'tokens.json'), true, flags: JSON_THROW_ON_ERROR);
foreach ($dicionario['single'] as $i => $valor) {
    conferir($binario->decode("\xf8\x01" . chr($i + 1))->tag === $valor, 'token simples');
}
foreach ($dicionario['dictionaries'] as $d => $lista) {
    foreach ($lista as $i => $valor) {
        conferir($binario->decode("\xf8\x01" . chr(236 + $d) . chr($i))->tag === $valor, 'token composto');
    }
}
$campos = [['number' => 1, 'wire' => 2, 'value' => "A\0B"]];
conferir(Protobuf::decode(Protobuf::encode($campos)) === $campos, 'bytes em protobuf');
foreach ([['type' => 'text', 'text' => 'Olá 🌎'], ['type' => 'location', 'latitude' => -5.8, 'longitude' => -35.2]] as $entrada) {
    $proto = ContentBuilder::build($entrada, '12025550123@s.whatsapp.net')['proto'];
    conferir(SchemaCodec::decode('Message', SchemaCodec::encode('Message', $proto)) === $proto, 'compatibilidade MVO');
}
echo "OK: WAProto, hashes, aliases, WAP, dicionários e mensagens em memória.\n";
