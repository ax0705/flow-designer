<?php

declare(strict_types=1);

namespace FlowDesigner;

use FlowDesigner\Support\Texts;

/**
 * "Condition" nodes: rules [{if: [path, operator, value], then: outcome}], the first rule that holds gives the outcome,
 * otherwise "else". Paths: data.*, vars.*, last.*, subject.
 */
final class Conditions
{
    public const OPERATORS = ['=', '!=', 'in', 'not_in', '>', '>=', '<', '<=', 'empty', 'not_empty', 'contains'];

    public const PATH = '/^(data|vars|last)\.[a-z0-9_.]{1,60}$|^subject$/i';

    /** @param list<array<string, mixed>> $rules @param array<string, mixed> $context */
    public static function evaluate(array $rules, array $context, string $else = 'else'): string
    {
        foreach ($rules as $rule) {
            $if = $rule['if'] ?? null;
            if (!is_array($if) || count($if) < 2 || !is_string($rule['then'] ?? null)) {
                continue;
            }
            if (self::check(Texts::path($context, (string) $if[0]), (string) $if[1], $if[2] ?? null)) {
                return $rule['then'];
            }
        }

        return $else;
    }

    public static function check(mixed $value, string $op, mixed $expected): bool
    {
        return match ($op) {
            '=' => self::str($value) === self::str($expected),
            '!=' => self::str($value) !== self::str($expected),
            'in' => in_array(self::str($value), array_map(static fn ($v) => self::str($v), (array) $expected), true),
            'not_in' => !in_array(self::str($value), array_map(static fn ($v) => self::str($v), (array) $expected), true),
            '>' => is_numeric($value) && is_numeric($expected) && $value > $expected,
            '>=' => is_numeric($value) && is_numeric($expected) && $value >= $expected,
            '<' => is_numeric($value) && is_numeric($expected) && $value < $expected,
            '<=' => is_numeric($value) && is_numeric($expected) && $value <= $expected,
            'empty' => $value === null || $value === '' || $value === [],
            'not_empty' => !($value === null || $value === '' || $value === []),
            'contains' => is_string($value) && is_scalar($expected) && $expected !== '' && mb_stripos($value, (string) $expected) !== false,
            default => false,
        };
    }

    private static function str(mixed $value): string
    {
        return is_scalar($value) || $value === null ? (string) $value : json_encode($value, JSON_UNESCAPED_UNICODE);
    }
}
