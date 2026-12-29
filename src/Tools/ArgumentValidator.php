<?php

declare(strict_types=1);

namespace GouveaTech\DevToolsMcp\Tools;

use GouveaTech\DevToolsMcp\Protocol\ToolInputException;

/** Validação estrita de argumentos das ferramentas MCP da P1. */
final class ArgumentValidator
{
    /**
     * @param array<string, mixed> $arguments
     * @param list<string> $allowedKeys
     */
    public static function rejectUnknownKeys(array $arguments, array $allowedKeys): void
    {
        foreach (array_keys($arguments) as $key) {
            if (!in_array($key, $allowedKeys, true)) {
                throw new ToolInputException(sprintf('Parâmetro não suportado: %s', $key));
            }
        }
    }

    /**
     * @param array<string, mixed> $arguments
     */
    public static function optionalString(array $arguments, string $key): ?string
    {
        if (!array_key_exists($key, $arguments) || $arguments[$key] === null) {
            return null;
        }
        $value = $arguments[$key];
        if (!is_string($value)) {
            throw new ToolInputException(sprintf('O parâmetro "%s" deve ser string.', $key));
        }
        $trimmed = trim($value);
        if ($trimmed === '') {
            throw new ToolInputException(sprintf('O parâmetro "%s" não pode ser vazio.', $key));
        }

        return $trimmed;
    }

    /**
     * @param array<string, mixed> $arguments
     */
    public static function optionalBool(array $arguments, string $key, bool $default): bool
    {
        if (!array_key_exists($key, $arguments) || $arguments[$key] === null) {
            return $default;
        }
        $value = $arguments[$key];
        if (!is_bool($value)) {
            throw new ToolInputException(sprintf('O parâmetro "%s" deve ser booleano.', $key));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $arguments
     */
    public static function optionalInt(array $arguments, string $key, int $default, int $min, int $max): int
    {
        if (!array_key_exists($key, $arguments) || $arguments[$key] === null) {
            return $default;
        }
        $value = $arguments[$key];
        if (!is_int($value)) {
            throw new ToolInputException(sprintf('O parâmetro "%s" deve ser inteiro.', $key));
        }
        if ($value < $min || $value > $max) {
            throw new ToolInputException(sprintf('O parâmetro "%s" deve estar entre %d e %d.', $key, $min, $max));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $arguments
     * @param list<string> $allowedValues
     */
    public static function optionalEnum(array $arguments, string $key, array $allowedValues, string $default): string
    {
        $value = self::optionalString($arguments, $key);
        if ($value === null) {
            return $default;
        }
        if (!in_array($value, $allowedValues, true)) {
            throw new ToolInputException(
                sprintf('Valor inválido para "%s". Permitidos: %s.', $key, implode(', ', $allowedValues)),
            );
        }

        return $value;
    }
}
