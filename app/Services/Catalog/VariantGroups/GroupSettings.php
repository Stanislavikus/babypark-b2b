<?php

namespace App\Services\Catalog\VariantGroups;

use App\Enums\VariantGroupRole;
use App\Enums\VariantGroupTrust;
use App\Services\Ai\Process\ProcessSettings;

/**
 * Rules by which separate products are proposed as variants of one product. The built-in standard names no trade: which
 * characteristics make a model and which ones a buyer chooses by is decided by the shop, for all products or for one type.
 */
final readonly class GroupSettings implements ProcessSettings
{
    public const PROCESS = 'variant_groups';

    /** Characteristics every shop has; any other one is a field of the matrix, written as "field:code". */
    public const STANDARD = ['type', 'brand', 'model', 'words', 'color', 'size'];

    public const FIELD = 'field:';

    /** Prefix of a type that is a product type of the card, for a shop that has no dictionary of types. */
    public const CARD_TYPE = 'card:';

    private const MAX_ROWS = 100;

    /** Fields of the platform that belong to one package, so they differ between variants in any trade. */
    private const PACKAGE_FIELDS = [
        'net_weight', 'gross_weight', 'volume_m3', 'depth_mm', 'width_mm', 'height_mm', 'barcode_box',
        'package_quantity', 'units_per_box', 'boxes_per_pallet',
    ];

    public static function process(): string
    {
        return self::PROCESS;
    }

    public static function platformOnly(): array
    {
        return [];
    }

    public static function defaults(): array
    {
        $rows = static fn (array $codes, VariantGroupRole $role): array => array_map(
            static fn (string $code): array => ['code' => $code, 'role' => $role->value],
            $codes,
        );

        return [
            'roles' => [
                ...$rows(['type', 'brand', 'model', 'words'], VariantGroupRole::Match),
                ...$rows(['color', 'size'], VariantGroupRole::Choose),
                ...$rows(array_map(static fn (string $code): string => self::FIELD.$code, self::PACKAGE_FIELDS), VariantGroupRole::Differ),
            ],
            'type_roles' => [],
            'card_types' => [],
            'group_field' => '',
            'trust' => VariantGroupTrust::Card->value,
        ];
    }

    public static function normalize(array $input): array
    {
        $defaults = self::defaults();
        $input = [...$defaults, ...array_intersect_key($input, $defaults)];
        $typeRoles = array_map(self::rows(...), self::byType($input['type_roles']));
        $cardTypes = array_filter(self::byType($input['card_types']), static fn (mixed $id): bool => is_string($id) && $id !== '');

        return [
            'roles' => self::rows($input['roles']),
            'type_roles' => $typeRoles,
            'card_types' => array_map(static fn (string $id): string => mb_substr($id, 0, 36), $cardTypes),
            'group_field' => is_string($input['group_field']) && preg_match('/^[a-z0-9_]{1,100}$/', $input['group_field']) === 1 ? $input['group_field'] : '',
            'trust' => (VariantGroupTrust::tryFrom((string) $input['trust']) ?? VariantGroupTrust::Card)->value,
        ];
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return list<array{code: string, role: string}> in the order the buyer sees the choices
     */
    public static function rolesFor(array $settings, ?string $typeId): array
    {
        return $settings['type_roles'][$typeId ?? ''] ?? $settings['roles'];
    }

    /**
     * @param  list<array{code: string, role: string}>  $roles
     * @return list<string>
     */
    public static function codes(array $roles, VariantGroupRole $role): array
    {
        return array_column(array_filter($roles, static fn (array $row): bool => $row['role'] === $role->value), 'code');
    }

    /**
     * Puts a characteristic at the end of a role. Without a role it leaves the rule and is treated as the platform thinks best.
     *
     * @param  list<array{code: string, role: string}>  $roles
     * @return list<array{code: string, role: string}>
     */
    public static function withRole(array $roles, string $code, ?VariantGroupRole $role): array
    {
        $rest = array_filter($roles, static fn (array $row): bool => $row['code'] !== $code);

        return self::rows($role === null ? $rest : [...$rest, ['code' => $code, 'role' => $role->value]]);
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return list<string> matrix fields any rule names
     */
    public static function fields(array $settings): array
    {
        $codes = array_column(array_merge($settings['roles'], ...array_values($settings['type_roles'])), 'code');
        $fields = array_map(self::fieldCode(...), $codes);

        return array_values(array_unique(array_filter([...$fields, $settings['group_field']], filled(...))));
    }

    public static function fieldCode(string $code): ?string
    {
        return str_starts_with($code, self::FIELD) ? substr($code, strlen(self::FIELD)) : null;
    }

    /** A brand or a kind of product alone would put the whole assortment of a brand into one product. */
    public static function isTooWide(array $roles): bool
    {
        return array_diff(self::codes($roles, VariantGroupRole::Match), ['type', 'brand', 'words']) === [];
    }

    /**
     * One role for a characteristic, grouped by role, so equal rules are always stored the same way.
     *
     * @return list<array{code: string, role: string}>
     */
    private static function rows(mixed $rows): array
    {
        $known = [];
        foreach (array_slice((array) $rows, 0, self::MAX_ROWS) as $row) {
            $code = $row['code'] ?? null;
            $role = VariantGroupRole::tryFrom((string) ($row['role'] ?? ''));
            if (is_string($code) && $role !== null && (in_array($code, self::STANDARD, true) || preg_match('/^field:[a-z0-9_]{1,100}$/', $code) === 1)) {
                $known[$role->value][$code] = true;
            }
        }
        $result = [];
        foreach (VariantGroupRole::cases() as $role) {
            foreach (array_keys($known[$role->value] ?? []) as $code) {
                $result[$code] ??= ['code' => $code, 'role' => $role->value];
            }
        }

        return array_values($result);
    }

    /** @return array<string, mixed> in one order, because the database does not keep the order of keys */
    private static function byType(mixed $rows): array
    {
        $rows = array_filter((array) $rows, static fn (int|string $id): bool => preg_match('/^(?:card:)?[a-z0-9_-]{1,40}$/', (string) $id) === 1, ARRAY_FILTER_USE_KEY);
        ksort($rows, SORT_STRING);

        return $rows;
    }
}
