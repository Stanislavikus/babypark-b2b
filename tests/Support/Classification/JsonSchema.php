<?php

namespace Tests\Support\Classification;

/** The part of JSON Schema 2020-12 the agreed file uses. An unknown keyword fails, so nothing is skipped silently. */
final class JsonSchema
{
    /** @param array<string, mixed> $root */
    private function __construct(private readonly array $root) {}

    public static function accepts(string $definition, string $json): bool
    {
        $root = json_decode((string) file_get_contents(__DIR__.'/../../Fixtures/classification/classification-test.schema.json'), true, flags: JSON_THROW_ON_ERROR);

        return (new self($root))->fits(json_decode($json, flags: JSON_THROW_ON_ERROR), ['$ref' => '#/$defs/'.$definition]);
    }

    /** @param array<string, mixed> $schema */
    private function fits(mixed $value, array $schema): bool
    {
        foreach ($schema as $keyword => $rule) {
            $isGood = match ($keyword) {
                '$ref' => $this->fits($value, $this->root['$defs'][substr($rule, strlen('#/$defs/'))]),
                'type' => match ($rule) {
                    'object' => $value instanceof \stdClass,
                    'array' => is_array($value),
                    'string' => is_string($value),
                    'integer' => is_int($value),
                    'boolean' => is_bool($value),
                    'null' => $value === null,
                },
                'const' => $value === $rule,
                'enum' => in_array($value, $rule, true),
                'oneOf' => count(array_filter($rule, fn (array $one): bool => $this->fits($value, $one))) === 1,
                'not' => ! $this->fits($value, $rule),
                'pattern' => ! is_string($value) || preg_match('/'.str_replace('/', '\/', $rule).'/u', $value) === 1,
                'format' => ! is_string($value) || ($rule === 'uuid' ? preg_match('/^[0-9a-f-]{36}$/i', $value) === 1 : strtotime($value) !== false),
                'minLength' => ! is_string($value) || mb_strlen($value) >= $rule,
                'maxLength' => ! is_string($value) || mb_strlen($value) <= $rule,
                'minimum' => ! is_int($value) || $value >= $rule,
                'maximum' => ! is_int($value) || $value <= $rule,
                'minItems' => ! is_array($value) || count($value) >= $rule,
                'maxItems' => ! is_array($value) || count($value) <= $rule,
                'uniqueItems' => ! is_array($value) || count(array_unique(array_map(json_encode(...), $value))) === count($value),
                'items' => ! is_array($value) || array_all($value, fn (mixed $item): bool => $this->fits($item, $rule)),
                'required' => ! $value instanceof \stdClass || array_all($rule, static fn (string $name): bool => property_exists($value, $name)),
                'properties' => ! $value instanceof \stdClass || array_all($rule, fn (array $one, string $name): bool => ! property_exists($value, $name) || $this->fits($value->{$name}, $one)),
                'additionalProperties' => ! $value instanceof \stdClass || array_diff_key(get_object_vars($value), $schema['properties']) === [],
            };
            if (! $isGood) {
                return false;
            }
        }

        return true;
    }
}
