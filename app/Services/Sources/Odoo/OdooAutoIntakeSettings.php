<?php

namespace App\Services\Sources\Odoo;

use InvalidArgumentException;

final readonly class OdooAutoIntakeSettings
{
    public function __construct(
        public bool $enabled,
        public int $maxPerRun,
        public int $createdTotal,
        public int $lastRunCreated,
        public int $lastRunErrors,
        public ?string $lastRunAt,
    ) {}

    /**
     * @param  array<string, mixed>  $settings
     */
    public static function fromDataSourceSettings(array $settings): self
    {
        $raw = $settings['auto_intake'] ?? null;

        if ($raw === null) {
            return self::defaults();
        }

        if (! is_array($raw)) {
            throw new InvalidArgumentException('auto_intake must be an object.');
        }

        $enabled = (bool) ($raw['enabled'] ?? false);
        $maxPerRun = self::requireBoundedInt($raw['max_per_run'] ?? 50, 'max_per_run', 50, 1, 200);

        $createdTotal = self::boundedInt($raw['created_total'] ?? 0, 0, 0, PHP_INT_MAX);
        $lastRunCreated = self::boundedInt($raw['last_run_created'] ?? 0, 0, 0, PHP_INT_MAX);
        $lastRunErrors = self::boundedInt($raw['last_run_errors'] ?? 0, 0, 0, PHP_INT_MAX);

        $lastRunAt = $raw['last_run_at'] ?? null;
        if ($lastRunAt !== null && ! is_string($lastRunAt)) {
            $lastRunAt = null;
        }

        return new self(
            enabled: $enabled,
            maxPerRun: $maxPerRun,
            createdTotal: $createdTotal,
            lastRunCreated: $lastRunCreated,
            lastRunErrors: $lastRunErrors,
            lastRunAt: $lastRunAt,
        );
    }

    public static function defaults(): self
    {
        return new self(
            enabled: false,
            maxPerRun: 50,
            createdTotal: 0,
            lastRunCreated: 0,
            lastRunErrors: 0,
            lastRunAt: null,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function mergeIntoSettingsArray(array $settings): array
    {
        $settings['auto_intake'] = [
            'enabled' => $this->enabled,
            'max_per_run' => $this->maxPerRun,
            'created_total' => $this->createdTotal,
            'last_run_created' => $this->lastRunCreated,
            'last_run_errors' => $this->lastRunErrors,
            'last_run_at' => $this->lastRunAt,
        ];

        return $settings;
    }

    /**
     * @return array<string, mixed>
     */
    public function toPersistArray(): array
    {
        return [
            'enabled' => $this->enabled,
            'max_per_run' => $this->maxPerRun,
            'created_total' => $this->createdTotal,
            'last_run_created' => $this->lastRunCreated,
            'last_run_errors' => $this->lastRunErrors,
            'last_run_at' => $this->lastRunAt,
        ];
    }

    private static function boundedInt(mixed $value, int $default, int $min, int $max): int
    {
        if (! is_int($value)) {
            return $default;
        }

        return max($min, min($max, $value));
    }

    private static function requireBoundedInt(mixed $value, string $key, int $default, int $min, int $max): int
    {
        if ($value === null) {
            return $default;
        }

        if (! is_int($value)) {
            throw new InvalidArgumentException(sprintf('auto_intake.%s must be an integer.', $key));
        }

        if ($value < $min || $value > $max) {
            throw new InvalidArgumentException(sprintf('auto_intake.%s must be between %d and %d.', $key, $min, $max));
        }

        return $value;
    }
}
