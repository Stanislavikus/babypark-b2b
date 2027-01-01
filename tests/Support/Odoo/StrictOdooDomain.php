<?php

namespace Tests\Support\Odoo;

use InvalidArgumentException;

final class StrictOdooDomain
{
    /** @var list<string> */
    private const OPERATORS = ['=', '!=', '>', '>=', '<', '<=', 'in', 'not in'];

    /**
     * @param  array<int, mixed>  $domain
     */
    public static function assertValid(array $domain): void
    {
        if ($domain === []) {
            return;
        }

        if (self::isBareLeafAtRoot($domain)) {
            throw new InvalidArgumentException('Odoo domain must not be a bare leaf at the root; wrap it in a list.');
        }

        $remaining = self::parseExpression($domain, 0, count($domain));

        if ($remaining !== count($domain)) {
            throw new InvalidArgumentException('Odoo domain has unconsumed tokens.');
        }
    }

    /**
     * @param  array<int, mixed>  $domain
     * @param  array<string, mixed>  $row
     * @param  array<int, array<string, mixed>>  $templatesById
     */
    public static function evaluate(array $domain, array $row, array $templatesById = []): bool
    {
        if ($domain === []) {
            return true;
        }

        [$value, $index] = self::evalExpression($domain, 0, count($domain), $row, $templatesById);

        if ($index !== count($domain)) {
            return false;
        }

        return $value;
    }

    /**
     * @param  array<int, mixed>  $domain
     */
    private static function isBareLeafAtRoot(array $domain): bool
    {
        return count($domain) === 3
            && is_string($domain[0])
            && is_string($domain[1])
            && ! in_array($domain[0], ['&', '|', '!'], true);
    }

    /**
     * @param  array<int, mixed>  $tokens
     */
    private static function parseExpression(array $tokens, int $start, int $end): int
    {
        if ($start >= $end) {
            throw new InvalidArgumentException('Odoo domain expression is incomplete.');
        }

        $index = $start;

        if ($tokens[$index] === '&' || $tokens[$index] === '|') {
            $operator = $tokens[$index];
            $index++;
            $index = self::parseOperand($tokens, $index, $end);
            $index = self::parseOperand($tokens, $index, $end);

            return $index;
        }

        if ($tokens[$index] === '!') {
            $index++;
            $index = self::parseOperand($tokens, $index, $end);

            return $index;
        }

        $firstIndex = $index;
        $index = self::parseOperand($tokens, $index, $end);

        while ($index < $end) {
            if (in_array($tokens[$index], ['&', '|', '!'], true)) {
                break;
            }

            $index = self::parseOperand($tokens, $index, $end);
        }

        if ($index === $firstIndex) {
            throw new InvalidArgumentException('Odoo domain operand is missing.');
        }

        return $index;
    }

    /**
     * @param  array<int, mixed>  $tokens
     */
    private static function parseOperand(array $tokens, int $start, int $end): int
    {
        if ($start >= $end) {
            throw new InvalidArgumentException('Odoo domain operand is missing.');
        }

        if (in_array($tokens[$start], ['&', '|', '!'], true)) {
            return self::parseExpression($tokens, $start, $end);
        }

        if (! self::isLeaf($tokens[$start])) {
            throw new InvalidArgumentException('Odoo domain operand is invalid.');
        }

        return $start + 1;
    }

    private static function isLeaf(mixed $token): bool
    {
        if (! is_array($token) || array_is_list($token) === false) {
            return false;
        }

        if (count($token) !== 3) {
            return false;
        }

        if (! is_string($token[0]) || ! is_string($token[1])) {
            return false;
        }

        if ($token[0] === '' || ! in_array($token[1], self::OPERATORS, true)) {
            return false;
        }

        if (is_array($token[0])) {
            return false;
        }

        return true;
    }

    /**
     * @param  array<int, mixed>  $tokens
     * @param  array<string, mixed>  $row
     * @param  array<int, array<string, mixed>>  $templatesById
     * @return array{0: bool, 1: int}
     */
    private static function evalExpression(array $tokens, int $start, int $end, array $row, array $templatesById): array
    {
        if ($start >= $end) {
            throw new InvalidArgumentException('Odoo domain expression is incomplete.');
        }

        if ($tokens[$start] === '&' || $tokens[$start] === '|' || $tokens[$start] === '!') {
            if ($tokens[$start] === '!') {
                [$inner, $index] = self::evalOperand($tokens, $start + 1, $end, $row, $templatesById);

                return [! $inner, $index];
            }

            [$left, $i1] = self::evalOperand($tokens, $start + 1, $end, $row, $templatesById);
            [$right, $i2] = self::evalOperand($tokens, $i1, $end, $row, $templatesById);

            if ($tokens[$start] === '&') {
                return [$left && $right, $i2];
            }

            return [$left || $right, $i2];
        }

        $result = true;
        $index = $start;
        while ($index < $end) {
            if (in_array($tokens[$index], ['&', '|', '!'], true)) {
                break;
            }

            [$value, $index] = self::evalOperand($tokens, $index, $end, $row, $templatesById);
            $result = $result && $value;
        }

        return [$result, $index];
    }

    /**
     * @param  array<int, mixed>  $tokens
     * @param  array<string, mixed>  $row
     * @param  array<int, array<string, mixed>>  $templatesById
     * @return array{0: bool, 1: int}
     */
    private static function evalOperand(array $tokens, int $start, int $end, array $row, array $templatesById): array
    {
        if ($start >= $end) {
            throw new InvalidArgumentException('Odoo domain operand is missing.');
        }

        if (in_array($tokens[$start], ['&', '|', '!'], true)) {
            return self::evalExpression($tokens, $start, $end, $row, $templatesById);
        }

        if (! self::isLeaf($tokens[$start])) {
            throw new InvalidArgumentException('Odoo domain leaf is invalid.');
        }

        /** @var array{0: string, 1: string, 2: mixed} $leaf */
        $leaf = $tokens[$start];
        $actual = self::fieldValue($leaf[0], $row, $templatesById);

        return [self::compare($actual, $leaf[1], $leaf[2]), $start + 1];
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<int, array<string, mixed>>  $templatesById
     */
    private static function fieldValue(string $field, array $row, array $templatesById): mixed
    {
        if (str_contains($field, '.')) {
            [$relation, $subField] = explode('.', $field, 2);

            if ($relation === 'product_tmpl_id') {
                $template = self::templateRowForVariant($row, $templatesById);

                return $template[$subField] ?? null;
            }
        }

        if ($field === 'product_tmpl_id') {
            return self::templateIdFromVariant($row);
        }

        return $row[$field] ?? null;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<int, array<string, mixed>>  $templatesById
     * @return array<string, mixed>
     */
    private static function templateRowForVariant(array $row, array $templatesById): array
    {
        $id = self::templateIdFromVariant($row);

        return $id !== null ? ($templatesById[$id] ?? []) : [];
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private static function templateIdFromVariant(array $row): ?int
    {
        $template = $row['product_tmpl_id'] ?? null;

        if (is_int($template)) {
            return $template;
        }

        if (is_array($template) && isset($template[0]) && is_int($template[0])) {
            return $template[0];
        }

        return null;
    }

    private static function compare(mixed $actual, string $operator, mixed $expected): bool
    {
        return match ($operator) {
            '=' => self::equals($actual, $expected),
            '!=' => ! self::equals($actual, $expected),
            '>' => self::orderCompare($actual, $expected) > 0,
            '>=' => self::orderCompare($actual, $expected) >= 0,
            '<' => self::orderCompare($actual, $expected) < 0,
            '<=' => self::orderCompare($actual, $expected) <= 0,
            'in' => is_array($expected) && in_array($actual, $expected, false),
            'not in' => is_array($expected) && ! in_array($actual, $expected, false),
            default => false,
        };
    }

    private static function equals(mixed $actual, mixed $expected): bool
    {
        if ($actual === false && ($expected === false || $expected === null)) {
            return true;
        }

        if ($expected === false && $actual === null) {
            return true;
        }

        return $actual === $expected;
    }

    private static function orderCompare(mixed $actual, mixed $expected): int
    {
        if (is_int($actual) && is_int($expected)) {
            return $actual <=> $expected;
        }

        return strcmp((string) $actual, (string) $expected);
    }
}
