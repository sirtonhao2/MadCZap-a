<?php
declare(strict_types=1);

// Compatibilidade enquanto o cliente MVO ainda referencia os nomes originais.
class_alias(App\Protocolo\BinaryCodec::class, MVO\Protocol\BinaryCodec::class);
class_alias(App\Protocolo\SchemaCodec::class, MVO\Protocol\SchemaCodec::class);
class_alias(App\Protocolo\Protobuf::class, MVO\Protocol\Protobuf::class);
