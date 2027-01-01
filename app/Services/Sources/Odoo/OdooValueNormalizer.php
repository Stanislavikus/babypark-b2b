<?php

namespace App\Services\Sources\Odoo;

use App\Services\Sources\Odoo\Exceptions\OdooProtocolException;
use Carbon\CarbonImmutable;

final class OdooValueNormalizer
{
    public function odooScalar(mixed $value): mixed
    {
        if ($value === false) {
            return null;
        }

        return $value;
    }

    public function odooString(mixed $value): ?string
    {
        $scalar = $this->odooScalar($value);

        if ($scalar === null) {
            return null;
        }

        if (! is_string($scalar) && ! is_numeric($scalar)) {
            throw new OdooProtocolException('Expected string-like Odoo scalar.');
        }

        $trimmed = trim((string) $scalar);

        return $trimmed === '' ? null : $trimmed;
    }

    public function parseWriteDateUtc(mixed $value): CarbonImmutable
    {
        $string = $this->odooString($value);

        if ($string === null) {
            throw new OdooProtocolException('write_date is required.');
        }

        try {
            $parsed = CarbonImmutable::createFromFormat('Y-m-d H:i:s', $string, 'UTC');
        } catch (\Throwable) {
            throw new OdooProtocolException('write_date format is invalid.');
        }

        if ($parsed === false) {
            throw new OdooProtocolException('write_date format is invalid.');
        }

        return $parsed;
    }

    /**
     * @return array{id: string, name: ?string}|null
     */
    public function many2one(mixed $value): ?array
    {
        $scalar = $this->odooScalar($value);

        if ($scalar === null) {
            return null;
        }

        if (! is_array($scalar) || count($scalar) < 1) {
            throw new OdooProtocolException('many2one value is invalid.');
        }

        $id = $scalar[0] ?? null;
        $name = $scalar[1] ?? null;

        if (! is_int($id) && ! is_string($id)) {
            throw new OdooProtocolException('many2one id is invalid.');
        }

        return [
            'id' => (string) $id,
            'name' => is_string($name) ? $name : null,
        ];
    }
}
