<?php
declare(strict_types=1);

namespace App\Service;

use MVO\Protocol\BinaryNode;
use stdClass;

/** Representação de diagnóstico. Nunca recebe eventos de autenticação ou o estado do SDK. */
final class ProjetorEventos
{
    public static function dados(mixed $valor): mixed
    {
        $disponiveis = 1500;
        return self::projetar($valor, 0, $disponiveis);
    }

    private static function projetar(mixed $valor, int $nivel, int &$disponiveis): mixed
    {
        if ($disponiveis-- <= 0) {
            return ['limite_de_campos' => true];
        }
        if ($nivel >= 12) {
            return ['limite_de_profundidade' => true];
        }
        if ($valor instanceof BinaryNode) {
            if (!in_array($valor->tag, ['message', 'receipt', 'notification', 'presence', 'ack'], true)) {
                return ['tag' => $valor->tag, 'atributos' => array_keys($valor->attrs), 'tipo_conteudo' => get_debug_type($valor->content),
                    'tamanho' => is_string($valor->content) ? strlen($valor->content) : null];
            }
            return self::projetar(['tag' => $valor->tag, 'atributos' => $valor->attrs,
                'conteudo' => is_string($valor->content) ? ['dados_binarios_bytes' => strlen($valor->content)] : $valor->content], $nivel + 1, $disponiveis);
        }
        if (is_array($valor) || $valor instanceof stdClass) {
            $resultado = [];
            foreach (array_slice((array) $valor, 0, 100, true) as $chave => $item) {
                if ($disponiveis <= 0) {
                    $resultado['_limite_de_campos'] = true;
                    break;
                }
                if (is_string($chave) && preg_match('/^(?:authorization|cookie|set-cookie|password|senha|token|access[_]?token|refresh[_]?token|credentials?|qr|qrCode|private[_]?key|media[_]?key|secret|noise[_]?key|identity[_]?key)$/iD', $chave)) {
                    continue;
                }
                $resultado[$chave] = self::projetar($item, $nivel + 1, $disponiveis);
            }
            if (count((array) $valor) > 100) {
                $resultado['_campos_omitidos'] = count((array) $valor) - 100;
            }
            return $resultado;
        }
        if (is_string($valor)) {
            if (!preg_match('//u', $valor) || str_contains($valor, "\0")) {
                return ['dados_binarios_bytes' => strlen($valor)];
            }
            return strlen($valor) > 262144 ? ['texto_parcial' => substr($valor, 0, 65536), 'bytes' => strlen($valor)] : $valor;
        }
        if (is_resource($valor)) {
            return ['arquivo_bytes' => fstat($valor)['size'] ?? null];
        }
        return is_object($valor) ? ['tipo' => $valor::class] : $valor;
    }
}
