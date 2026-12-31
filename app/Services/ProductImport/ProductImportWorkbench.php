<?php

namespace App\Services\ProductImport;

use App\Models\FieldBinding;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceImportAlias;
use App\Services\Catalog\Brands\BrandFieldPath;
use App\Support\CanonicalRegistry\CanonicalRegistryReader;
use App\Support\Fields\MeasureUnits;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use League\Csv\CharsetConverter;
use League\Csv\Reader as CsvReader;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use RuntimeException;
use ZipArchive;

final class ProductImportWorkbench
{
    public const MAX_FILE_BYTES = 20_000_000;

    public const MAX_ROWS = 50_000;

    public const MAX_COLUMNS = 1_000;

    public const PRICE_TARGET_ID = 'domain:price';

    public function begin(User $user, Workspace $workspace, string $sourcePath, string $extension, string $originalName): array
    {
        $extension = strtolower($extension);
        $size = @filesize($sourcePath);
        if (! in_array($extension, ['xlsx', 'csv'], true)) {
            throw new RuntimeException(__('product_import.errors.unsupported_file'));
        }
        if (! is_int($size) || $size < 1 || $size > self::MAX_FILE_BYTES) {
            throw new RuntimeException(__('product_import.errors.file_size'));
        }
        if ($extension === 'xlsx') {
            $this->auditWorkbook($sourcePath);
        }

        $id = (string) Str::uuid();
        $directory = $this->directory($workspace, $user, $id);
        $disk = Storage::disk('local');
        $disk->makeDirectory($directory);
        $stream = fopen($sourcePath, 'rb');
        if ($stream === false) {
            throw new RuntimeException(__('product_import.errors.read_file'));
        }
        try {
            $disk->put($directory.'/source.'.$extension, $stream);
        } finally {
            fclose($stream);
        }

        $meta = [
            'id' => $id,
            'user_id' => (string) $user->getAuthIdentifier(),
            'workspace_id' => (string) $workspace->getKey(),
            'extension' => $extension,
            'original_name' => basename($originalName),
            'size_bytes' => $size,
            'created_at' => now()->toIso8601String(),
            'draft_ready' => false,
        ];
        $this->writeJson($directory.'/session.json', $meta);
        $path = $disk->path($directory.'/source.'.$extension);
        $encoding = $extension === 'csv' ? $this->guessCsvEncoding($path) : 'UTF-8';
        $delimiter = $extension === 'csv' ? $this->guessCsvDelimiter($path) : ',';
        $sheets = $this->sheetNames($path, $extension);
        $suggestedSheet = $extension === 'csv' ? null : ($sheets[0] ?? null);

        return [
            'id' => $id,
            'sheets' => $sheets,
            'suggested_header_row' => $this->suggestHeaderRow($path, $extension, $suggestedSheet, $encoding, $delimiter ?? ','),
            'suggested_encoding' => $encoding,
            'suggested_delimiter' => $delimiter,
            'file_name' => basename($originalName),
        ];
    }

    public function preview(User $user, Workspace $workspace, string $id, string $sheet, int $headerRow, string $encoding, string $delimiter): array
    {
        $meta = $this->session($user, $workspace, $id);
        $path = $this->sourcePath($workspace, $user, $meta);
        $headers = [];
        $sample = [];
        foreach ($this->tableRows($user, $workspace, $id, $meta, $path, $sheet, $headerRow, $encoding, $delimiter) as $record) {
            if ($record['line'] === $headerRow) {
                $headers = $this->cleanHeaders($record['values']);
                if (count($headers) > self::MAX_COLUMNS) {
                    throw new RuntimeException(__('product_import.errors.columns'));
                }
            } elseif ($record['line'] > $headerRow && count($sample) < 5) {
                $sample[] = ['source_row' => $record['line'], 'values' => $record['values']];
            }
            if ($record['line'] > $headerRow + 5) {
                break;
            }
        }
        if ($headers === []) {
            throw new RuntimeException(__('product_import.errors.header_row'));
        }

        return ['headers' => $headers, 'sample' => $sample];
    }

    private function eligibleBindings()
    {
        return FieldBinding::query()
            ->whereIn('object_type', ['product', 'product_variant'])
            ->where('status', 'active')
            // Read from the brand, so a file about products cannot fill them.
            ->where(static fn ($query) => $query->whereNull('storage_path')->orWhereNotIn('storage_path', BrandFieldPath::DATA))
            ->with('fieldDefinition')
            ->whereHas('fieldDefinition', fn ($query) => $query
                ->where('code', '!=', 'internal_product_id')
                ->where('status', 'active'))
            ->orderBy('sort_order')
            ->get()
            ->filter(fn (FieldBinding $binding) => $binding->fieldDefinition !== null)
            ->values();
    }

    public function suggestHeaderRowForSheet(User $user, Workspace $workspace, string $id, string $sheet, string $encoding, string $delimiter): int
    {
        $meta = $this->session($user, $workspace, $id);
        $path = $this->sourcePath($workspace, $user, $meta);
        if ($meta['extension'] === 'xlsx' && ! in_array($sheet, $this->sheetNames($path, $meta['extension']), true)) {
            throw new RuntimeException(__('product_import.errors.sheet'));
        }

        return $this->suggestHeaderRow(
            $path,
            $meta['extension'],
            $meta['extension'] === 'csv' ? null : $sheet,
            $encoding,
            $delimiter,
        );
    }

    public function fieldOptions(): array
    {
        $fields = $this->eligibleBindings()
            ->mapWithKeys(function (FieldBinding $binding): array {
                $field = $binding->fieldDefinition;
                $type = $binding->object_type?->value ?? (string) $binding->object_type;

                return [$binding->getKey() => $field->localizedLabel(app()->getLocale()).' · '.($type === 'product_variant' ? __('product_import.variant') : __('product_import.product'))];
            })->all();

        return [self::PRICE_TARGET_ID => __('product_import.price_target').' · '.__('product_import.variant')] + $fields;
    }

    public function suggestMappings(array $headers, array $profileMapping = []): array
    {
        $bindings = $this->eligibleBindings();
        $bindingsById = $bindings->keyBy(fn (FieldBinding $binding): string => (string) $binding->getKey());
        $bindingsByCode = $bindings->groupBy(fn (FieldBinding $binding): string => (string) ($binding->fieldDefinition?->code ?? ''));
        $globalAliases = collect($this->verifiedGlobalAliases());
        $aliases = WorkspaceImportAlias::query()->get()
            ->filter(fn (WorkspaceImportAlias $alias): bool => $bindingsById->has((string) $alias->field_binding_id));
        $result = [];
        foreach ($headers as $index => $header) {
            $needle = $this->normalizeLabel($header);
            if ($needle === $this->normalizeLabel('price')) {
                $result[$index] = self::PRICE_TARGET_ID;

                continue;
            }

            $match = $bindings->first(fn (FieldBinding $binding): bool => $this->normalizeLabel((string) ($binding->fieldDefinition?->code ?? '')) === $needle);
            if ($match === null) {
                $globalCodes = $globalAliases
                    ->filter(fn (array $alias): bool => $this->normalizeLabel((string) $alias['alias']) === $needle)
                    ->pluck('internal_code')
                    ->filter()
                    ->unique()
                    ->values();
                if ($globalCodes->count() === 1) {
                    $globalCode = (string) $globalCodes->first();
                    if ($globalCode === 'price') {
                        $result[$index] = self::PRICE_TARGET_ID;

                        continue;
                    }

                    $globalMatches = $bindingsByCode->get($globalCode, collect());
                    if ($globalMatches->count() === 1) {
                        $match = $globalMatches->first();
                    }
                }
            }
            if ($match === null) {
                $match = $bindings->first(fn (FieldBinding $binding): bool => collect($binding->fieldDefinition?->localized_labels ?? [])
                    ->contains(fn ($label): bool => $this->normalizeLabel((string) $label) === $needle));
            }
            if ($match === null) {
                $alias = $aliases->first(fn (WorkspaceImportAlias $alias): bool => $this->normalizeLabel((string) $alias->alias_name) === $needle);
                $match = $alias ? $bindingsById->get((string) $alias->field_binding_id) : null;
            }
            if ($match === null && isset($profileMapping[$index])) {
                $profileTarget = (string) $profileMapping[$index];
                if ($profileTarget === self::PRICE_TARGET_ID) {
                    $result[$index] = self::PRICE_TARGET_ID;

                    continue;
                }
                $match = $bindingsById->get($profileTarget);
            }
            $result[$index] = $match?->getKey();
        }

        return $result;
    }

    /**
     * Fuzzy candidates are returned separately and are never applied as mappings.
     *
     * @param  array<int|string, mixed>  $currentMappings
     * @return array<int|string, string>
     */
    public function suggestFuzzyMappings(array $headers, array $currentMappings = []): array
    {
        $bindings = $this->eligibleBindings();
        $bindingsByCode = $bindings->groupBy(fn (FieldBinding $binding): string => (string) ($binding->fieldDefinition?->code ?? ''));
        $labelsByTarget = [];
        foreach ($bindings as $binding) {
            $definition = $binding->fieldDefinition;
            if ($definition === null) {
                continue;
            }
            $target = (string) $binding->getKey();
            $labelsByTarget[$target][] = (string) $definition->code;
            foreach ($definition->localized_labels ?? [] as $label) {
                if (is_string($label)) {
                    $labelsByTarget[$target][] = $label;
                }
            }
        }

        foreach ($this->verifiedGlobalAliases() as $alias) {
            $code = (string) $alias['internal_code'];
            if ($code === 'price') {
                $target = self::PRICE_TARGET_ID;
            } else {
                $matchingBindings = $bindingsByCode->get($code, collect());
                if ($matchingBindings->count() !== 1) {
                    continue;
                }
                $target = (string) $matchingBindings->first()->getKey();
            }
            $labelsByTarget[$target][] = (string) $alias['alias'];
        }

        $result = [];
        foreach ($headers as $index => $header) {
            if (isset($currentMappings[$index]) && $currentMappings[$index] !== '') {
                continue;
            }
            $needle = $this->normalizeLabel((string) $header);
            if (mb_strlen($needle) < 3) {
                continue;
            }

            $matches = [];
            foreach ($labelsByTarget as $target => $labels) {
                foreach ($labels as $label) {
                    $candidate = $this->normalizeLabel((string) $label);
                    if (mb_strlen($candidate) < 3 || $candidate === $needle) {
                        continue;
                    }
                    if ($this->isOneUnicodeEditApart($needle, $candidate)) {
                        $matches[(string) $target] = true;

                        break;
                    }
                }
                if (count($matches) > 1) {
                    break;
                }
            }
            if (count($matches) === 1) {
                $result[$index] = (string) array_key_first($matches);
            }
        }

        return $result;
    }

    /**
     * @return list<array<string, string>>
     */
    private function verifiedGlobalAliases(): array
    {
        return array_values(array_filter(
            app(CanonicalRegistryReader::class)->aliases(),
            static fn (array $alias): bool => ($alias['scope'] ?? '') === 'global'
                && ($alias['verification_status'] ?? '') === 'verified'
                && trim((string) ($alias['alias'] ?? '')) !== ''
                && trim((string) ($alias['internal_code'] ?? '')) !== '',
        ));
    }

    private function isOneUnicodeEditApart(string $left, string $right): bool
    {
        $leftCharacters = mb_str_split($left);
        $rightCharacters = mb_str_split($right);
        $leftLength = count($leftCharacters);
        $rightLength = count($rightCharacters);
        if (abs($leftLength - $rightLength) > 1 || min($leftLength, $rightLength) < 3) {
            return false;
        }

        $leftIndex = 0;
        $rightIndex = 0;
        $edits = 0;
        while ($leftIndex < $leftLength && $rightIndex < $rightLength) {
            if ($leftCharacters[$leftIndex] === $rightCharacters[$rightIndex]) {
                $leftIndex++;
                $rightIndex++;

                continue;
            }

            if (++$edits > 1) {
                return false;
            }
            if ($leftLength > $rightLength) {
                $leftIndex++;
            } elseif ($leftLength < $rightLength) {
                $rightIndex++;
            } else {
                $leftIndex++;
                $rightIndex++;
            }
        }
        if ($leftIndex < $leftLength || $rightIndex < $rightLength) {
            $edits++;
        }

        return $edits === 1;
    }

    public function profiles(User $user, Workspace $workspace): array
    {
        return $this->readJson($this->profilePath($workspace, $user), []);
    }

    public function mappingStructureSignature(string $sheet, int $headerRow, string $encoding, string $delimiter, array $headers): string
    {
        $indexedHeaders = [];
        foreach ($headers as $index => $header) {
            $indexedHeaders[] = [(int) $index, (string) $header];
        }
        usort($indexedHeaders, fn (array $left, array $right): int => $left[0] <=> $right[0]);

        return hash('sha256', json_encode([
            'version' => 1,
            'sheet' => $sheet,
            'header_row' => max(1, $headerRow),
            'encoding' => strtoupper(trim($encoding)),
            'delimiter' => $delimiter,
            'headers' => $indexedHeaders,
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    public function profileMatchesStructure(array $profile, string $structureSignature): bool
    {
        $savedSignature = $profile['mapping_structure_signature'] ?? null;

        return is_string($savedSignature)
            && preg_match('/^[a-f0-9]{64}$/i', $savedSignature) === 1
            && hash_equals(strtolower($savedSignature), $structureSignature);
    }

    public function saveProfile(User $user, Workspace $workspace, string $name, array $settings): void
    {
        $name = trim(strip_tags($name));
        if ($name === '' || mb_strlen($name) > 100) {
            throw new RuntimeException(__('product_import.errors.profile_name'));
        }
        $profiles = $this->profiles($user, $workspace);
        $key = Str::slug($name).'-'.substr(hash('sha256', mb_strtolower($name)), 0, 8);
        $profiles[$key] = [
            'name' => $name,
            'sheet' => $settings['sheet'] ?? null,
            'header_row' => max(1, (int) ($settings['header_row'] ?? 1)),
            'encoding' => $settings['encoding'] ?? 'UTF-8',
            'delimiter' => $settings['delimiter'] ?? ',',
            'decimal_separator' => $settings['decimal_separator'] ?? '.',
            'mapping_structure_signature' => is_string($settings['mapping_structure_signature'] ?? null)
                && preg_match('/^[a-f0-9]{64}$/i', $settings['mapping_structure_signature']) === 1
                ? strtolower($settings['mapping_structure_signature'])
                : null,
            'mapping' => $settings['mapping'] ?? [],
            'unit_conversions' => $settings['unit_conversions'] ?? [],
            'updated_at' => now()->toIso8601String(),
        ];
        $this->writeJson($this->profilePath($workspace, $user), $profiles);
    }

    public function buildDraft(User $user, Workspace $workspace, string $id, string $sheet, int $headerRow, string $encoding, string $delimiter, string $decimalSeparator, array $mapping, ?string $mappingStructureSignature = null): array
    {
        $started = hrtime(true);
        $memory = memory_get_usage(true);
        $meta = $this->session($user, $workspace, $id);
        $directory = $this->directory($workspace, $user, $id);
        $path = $this->sourcePath($workspace, $user, $meta);
        $structurePreview = $this->preview($user, $workspace, $id, $sheet, $headerRow, $encoding, $delimiter);
        $meta['packed'] = $this->session($user, $workspace, $id)['packed'] ?? [];
        $structureSignature = $this->mappingStructureSignature($sheet, $headerRow, $encoding, $delimiter, $structurePreview['headers']);
        if ($mappingStructureSignature !== null && ! hash_equals($structureSignature, $mappingStructureSignature)) {
            throw new RuntimeException(__('product_import.errors.source_changed'));
        }

        $preserveCorrections = ($meta['draft_ready'] ?? false)
            && is_string($meta['mapping_structure_signature'] ?? null)
            && hash_equals($meta['mapping_structure_signature'], $structureSignature)
            && ($meta['sheet'] ?? null) === $sheet
            && (int) ($meta['header_row'] ?? 0) === $headerRow
            && strtoupper(trim((string) ($meta['encoding'] ?? ''))) === strtoupper(trim($encoding))
            && ($meta['delimiter'] ?? null) === $delimiter
            && ($meta['decimal_separator'] ?? null) === $decimalSeparator
            && is_array($meta['mapping'] ?? null)
            && $meta['mapping'] === $mapping;

        $file = fopen(Storage::disk('local')->path($directory.'/rows.jsonl'), 'wb');
        if ($file === false) {
            throw new RuntimeException(__('product_import.errors.stage'));
        }
        $headers = [];
        $count = 0;
        try {
            foreach ($this->tableRows($user, $workspace, $id, $meta, $path, $sheet, $headerRow, $encoding, $delimiter) as $record) {
                if ($record['line'] === $headerRow) {
                    $headers = $this->cleanHeaders($record['values']);
                    if (count($headers) > self::MAX_COLUMNS) {
                        throw new RuntimeException(__('product_import.errors.columns'));
                    }

                    continue;
                }
                if ($record['line'] < $headerRow || $this->blankRow($record['values'])) {
                    continue;
                }
                if (count($record['values']) > self::MAX_COLUMNS) {
                    throw new RuntimeException(__('product_import.errors.columns'));
                }
                if ($count >= self::MAX_ROWS) {
                    throw new RuntimeException(__('product_import.errors.rows'));
                }
                $line = json_encode([
                    'row_key' => hash('sha256', $id.'|'.$sheet.'|'.$record['line']),
                    'source_row' => $record['line'],
                    'original' => $record['values'],
                ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
                fwrite($file, $line.PHP_EOL);
                $count++;
            }
        } finally {
            fclose($file);
        }
        if ($headers === []) {
            throw new RuntimeException(__('product_import.errors.header_row'));
        }
        $actualStructureSignature = $this->mappingStructureSignature($sheet, $headerRow, $encoding, $delimiter, $headers);
        if (! hash_equals($structureSignature, $actualStructureSignature)) {
            throw new RuntimeException(__('product_import.errors.source_changed'));
        }
        $meta['mapping_structure_signature'] = $structureSignature;
        $meta['sheet'] = $sheet;
        $meta['header_row'] = $headerRow;
        $meta['headers'] = $headers;
        $meta['encoding'] = $encoding;
        $meta['delimiter'] = $delimiter;
        $meta['decimal_separator'] = $decimalSeparator;
        $meta['mapping'] = $mapping;
        $meta['row_count'] = $count;
        $meta['draft_ready'] = true;
        $meta['parse_metrics'] = [
            'elapsed_ms' => round((hrtime(true) - $started) / 1_000_000, 2),
            'memory_delta_bytes' => max(0, memory_get_usage(true) - $memory),
            'peak_memory_bytes' => memory_get_peak_usage(true),
            'rows' => $count,
            'source_bytes' => $meta['size_bytes'],
        ];
        $this->writeJson($directory.'/session.json', $meta);
        if (! $preserveCorrections) {
            $this->writeJson($directory.'/corrections.json', []);
        }

        return $meta['parse_metrics'];
    }

    public function grid(User $user, Workspace $workspace, string $id, array $params, string $search, bool $errorsOnly): array
    {
        $meta = $this->session($user, $workspace, $id);
        $this->assertDraft($meta);
        $directory = $this->directory($workspace, $user, $id);
        $fixes = $this->readJson($directory.'/corrections.json', []);
        $size = max(1, min(100, (int) ($params['size'] ?? 50)));
        $page = max(1, (int) ($params['page'] ?? 1));
        $sort = $this->allowedSorter($params['sorters'][0] ?? null, $meta['headers']);
        $filters = $this->allowedFilters($params['filter'] ?? [], $meta['headers']);
        $rows = [];
        foreach ($this->readDraftRows($directory) as $record) {
            $row = $this->formatRecord($record, $meta, $fixes[$record['row_key']] ?? []);
            if (($errorsOnly && $row['_error_count'] === 0) || ($search !== '' && ! $this->matchesSearch($row, $search)) || ! $this->matchesFilters($row, $filters)) {
                continue;
            }
            $rows[] = $row;
        }
        if ($sort !== null) {
            [$field, $direction] = $sort;
            usort($rows, function (array $a, array $b) use ($field, $direction): int {
                $cmp = strnatcasecmp((string) ($a[$field] ?? ''), (string) ($b[$field] ?? ''));

                return $direction === 'desc' ? -$cmp : $cmp;
            });
        }
        $total = count($rows);
        $data = array_slice($rows, ($page - 1) * $size, $size);
        foreach ($data as &$row) {
            unset($row['_error_count'], $row['_warning_count']);
        }
        unset($row);
        $response = ['data' => $data, 'last_page' => max(1, (int) ceil($total / $size)), 'total_rows' => $total];
        $meta['last_browser_payload_bytes'] = strlen(json_encode($response, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
        $this->writeJson($directory.'/session.json', $meta);

        return $response;
    }

    public function updateCell(User $user, Workspace $workspace, string $id, string $rowKey, string $field, mixed $value): array
    {
        $meta = $this->session($user, $workspace, $id);
        $this->assertDraft($meta);
        if (! preg_match('/^col_(\d+)$/', $field, $matches) || ! array_key_exists((int) $matches[1], $meta['headers']) || ! is_scalar($value) || mb_strlen((string) $value) > 5000) {
            throw new RuntimeException(__('product_import.errors.edit_field'));
        }
        $directory = $this->directory($workspace, $user, $id);
        $record = $this->findRow($directory, $rowKey);
        if ($record === null) {
            throw new RuntimeException(__('product_import.errors.row'));
        }
        $fixes = $this->readJson($directory.'/corrections.json', []);
        $fixes[$rowKey][(int) $matches[1]] = (string) $value;
        $this->writeJson($directory.'/corrections.json', $fixes);

        return $this->formatRecord($record, $meta, $fixes[$rowKey]);
    }

    public function bulkReplace(User $user, Workspace $workspace, string $id, string $field, string $find, string $replace): int
    {
        $meta = $this->session($user, $workspace, $id);
        $this->assertDraft($meta);
        if (! preg_match('/^col_(\d+)$/', $field, $matches) || trim($find) === '' || mb_strlen($find) > 500 || mb_strlen($replace) > 500) {
            throw new RuntimeException(__('product_import.errors.bulk'));
        }
        $index = (int) $matches[1];
        if (! array_key_exists($index, $meta['headers'])) {
            throw new RuntimeException(__('product_import.errors.bulk'));
        }
        $directory = $this->directory($workspace, $user, $id);
        $fixes = $this->readJson($directory.'/corrections.json', []);
        $count = 0;
        $pattern = '/'.preg_quote($find, '/').'/iu';
        foreach ($this->readDraftRows($directory) as $record) {
            $current = (string) ($fixes[$record['row_key']][$index] ?? $record['original'][$index] ?? '');
            if (mb_stripos($current, $find) !== false) {
                $updated = preg_replace_callback($pattern, fn (): string => $replace, $current);
                if ($updated !== null) {
                    $fixes[$record['row_key']][$index] = $updated;
                    $count++;
                }
            }
        }
        $this->writeJson($directory.'/corrections.json', $fixes);

        return $count;
    }

    public function summary(User $user, Workspace $workspace, string $id): array
    {
        $meta = $this->session($user, $workspace, $id);
        $this->assertDraft($meta);
        $directory = $this->directory($workspace, $user, $id);
        $fixes = $this->readJson($directory.'/corrections.json', []);
        $ready = $errors = $warnings = 0;
        foreach ($this->readDraftRows($directory) as $record) {
            $row = $this->formatRecord($record, $meta, $fixes[$record['row_key']] ?? []);
            $row['_error_count'] ? $errors++ : $ready++;
            if ($row['_warning_count']) {
                $warnings++;
            }
        }

        return [
            'ready' => $ready, 'errors' => $errors, 'warnings' => $warnings, 'total' => $ready + $errors,
            'metrics' => $meta['parse_metrics'] ?? [], 'browser_payload_bytes' => $meta['last_browser_payload_bytes'] ?? 0,
        ];
    }

    public function reportCsv(User $user, Workspace $workspace, string $id): string
    {
        $meta = $this->session($user, $workspace, $id);
        $this->assertDraft($meta);
        $directory = $this->directory($workspace, $user, $id);
        $fixes = $this->readJson($directory.'/corrections.json', []);
        $stream = fopen('php://temp', 'r+');
        fputcsv($stream, array_map(
            fn ($value) => $this->protectCsv((string) $value),
            ['row_key', 'source_row', 'status', 'errors', 'warnings', ...$meta['headers']],
        ));
        foreach ($this->readDraftRows($directory) as $record) {
            $row = $this->formatRecord($record, $meta, $fixes[$record['row_key']] ?? []);
            $values = [
                $row['row_key'], $row['source_row'], $row['_error_count'] ? 'error' : 'ready',
                implode(' | ', $row['_errors']), implode(' | ', $row['_warnings']),
            ];
            foreach (array_keys($meta['headers']) as $index) {
                $values[] = $row['col_'.$index] ?? '';
            }
            fputcsv($stream, array_map(fn ($value) => $this->protectCsv((string) $value), $values));
        }
        rewind($stream);
        $csv = stream_get_contents($stream);
        fclose($stream);

        return (string) $csv;
    }

    public function sessionInfo(User $user, Workspace $workspace, string $id): array
    {
        return $this->session($user, $workspace, $id);
    }

    /**
     * @return \Generator<int, array{source_row: int, row_key: string, error_count: int, fields: array<string, mixed>}>
     */
    public function stagedApplyRows(User $user, Workspace $workspace, string $id): \Generator
    {
        $meta = $this->session($user, $workspace, $id);
        $this->assertDraft($meta);
        $directory = $this->directory($workspace, $user, $id);
        $fixes = $this->readJson($directory.'/corrections.json', []);

        foreach ($this->readDraftRows($directory) as $record) {
            $fixesForRow = $fixes[$record['row_key']] ?? [];
            $formatted = $this->formatRecord($record, $meta, $fixesForRow);

            [$fields, $unitMismatchCodes] = $this->mappedFieldValuesWithMeta($record, $meta, $fixesForRow);

            yield [
                'source_row' => (int) $formatted['source_row'],
                'row_key' => (string) $formatted['row_key'],
                'error_count' => (int) $formatted['_error_count'],
                'fields' => $fields,
                'unit_mismatch_codes' => $unitMismatchCodes,
            ];
        }
    }

    public function writeSessionMeta(User $user, Workspace $workspace, string $id, array $patch): array
    {
        $meta = $this->session($user, $workspace, $id);
        $directory = $this->directory($workspace, $user, $id);
        foreach ($patch as $key => $value) {
            $meta[$key] = $value;
        }
        $this->writeJson($directory.'/session.json', $meta);

        return $meta;
    }

    /**
     * @param  iterable<int, array{source_row:int, sku:?string, result:string, reason:string}>  $outcomes
     */
    public function applyReportCsv(iterable $outcomes): string
    {
        $stream = fopen('php://temp', 'r+');
        fputcsv($stream, array_map(
            fn ($value) => $this->protectCsv((string) $value),
            [
                __('product_import.apply.report.source_row'),
                __('product_import.apply.report.sku'),
                __('product_import.apply.report.result'),
                __('product_import.apply.report.reason'),
            ],
        ));

        foreach ($outcomes as $outcome) {
            fputcsv($stream, array_map(
                fn ($value) => $this->protectCsv((string) $value),
                [
                    (string) ($outcome['source_row'] ?? ''),
                    (string) ($outcome['sku'] ?? ''),
                    (string) ($outcome['result'] ?? ''),
                    (string) ($outcome['reason'] ?? ''),
                ],
            ));
        }

        rewind($stream);
        $csv = stream_get_contents($stream);
        fclose($stream);

        return (string) $csv;
    }

    /**
     * @return array{0: array<string, mixed>, 1: list<string>}
     */
    private function mappedFieldValuesWithMeta(array $record, array $meta, array $fixes): array
    {
        $values = [];
        $unitMismatchCodes = [];

        foreach ($meta['mapping'] as $column => $definition) {
            $raw = trim((string) ($fixes[$column] ?? $record['original'][$column] ?? ''));
            if ($raw === '') {
                continue;
            }

            $code = (string) ($definition['code'] ?? '');
            if ($code === '') {
                continue;
            }

            $unit = (string) ($definition['unit'] ?? 'none');
            if (! ProductImportFieldCoercion::isUnitPresetCompatible($code, $unit)) {
                $unitMismatchCodes[] = $code;

                continue;
            }

            $scalar = $this->applyScalarValue($raw, $definition, (string) ($meta['decimal_separator'] ?? '.'));
            if ($scalar === null) {
                continue;
            }

            $values[$code] = $scalar;
        }

        return [$values, array_values(array_unique($unitMismatchCodes))];
    }

    /**
     * @param  array<string, mixed>  $definition
     */
    private function applyScalarValue(string $value, array $definition, string $decimalSeparator): mixed
    {
        $dataType = (string) ($definition['data_type'] ?? '');
        if ($dataType === 'boolean') {
            [$parsed, $bool] = ProductImportFieldCoercion::parseBoolean($value);
            if (! $parsed) {
                return null;
            }

            return $bool;
        }

        $numeric = $this->decimal($value, $decimalSeparator) ?? $this->measured($value, $definition, $decimalSeparator);
        $unit = (string) ($definition['unit'] ?? 'none');
        $numericType = in_array($dataType, ['decimal', 'integer', 'number', 'float'], true);

        if ($numeric !== null && ($numericType || $unit !== 'none')) {
            if ($unit !== 'none') {
                [$factor] = ProductImportFieldCoercion::conversion($unit);
                $scaled = (float) $numeric * $factor;

                return $dataType === 'integer' || $dataType === 'number' ? (int) round($scaled) : $scaled;
            }

            return $dataType === 'integer' || $dataType === 'number' ? (int) round((float) $numeric) : $numeric;
        }

        return $value;
    }

    private function formatRecord(array $record, array $meta, array $fixes): array
    {
        $row = ['row_key' => $record['row_key'], 'source_row' => $record['source_row']];
        foreach ($meta['headers'] as $index => $_header) {
            $row['col_'.$index] = (string) ($fixes[$index] ?? $record['original'][$index] ?? '');
        }
        $errors = $warnings = $normalized = [];
        $mapped = [];
        foreach ($meta['mapping'] as $column => $definition) {
            $value = trim((string) ($row['col_'.$column] ?? ''));
            $code = (string) ($definition['code'] ?? '');
            if ($code !== '') {
                $mapped[$code] = $value;
            }
            if (($definition['required'] ?? false) && $value === '') {
                $errors[] = __('product_import.validation.required', ['field' => $definition['label'] ?? $code]);
            }

            $unit = (string) ($definition['unit'] ?? 'none');
            if ($unit !== 'none' && $code !== '' && ! ProductImportFieldCoercion::isUnitPresetCompatible($code, $unit)) {
                [, $resultUnit] = ProductImportFieldCoercion::conversion($unit);
                $storageUnit = ProductImportFieldCoercion::storageUnitForCode($code) ?? '';
                $errors[] = __('product_import.validation.unit_mismatch', [
                    'field' => $definition['label'] ?? $code,
                    'result_unit' => $this->storageUnitLabel($resultUnit),
                    'storage_unit' => $this->storageUnitLabel($storageUnit),
                ]);
            }

            $dataType = (string) ($definition['data_type'] ?? '');
            if ($value !== '' && $dataType === 'boolean') {
                [$parsed, $bool] = ProductImportFieldCoercion::parseBoolean($value);
                if (! $parsed) {
                    $errors[] = __('product_import.validation.boolean', ['field' => $definition['label'] ?? $code, 'value' => $value]);
                } else {
                    $normalized[] = ($definition['label'] ?? $code).': '.($bool ? 'true' : 'false');
                }
            }

            $numeric = $value === '' ? null : $this->decimal($value, $meta['decimal_separator'] ?? '.') ?? $this->measured($value, $definition, $meta['decimal_separator'] ?? '.');
            $numericType = in_array($dataType, ['decimal', 'integer', 'number', 'float'], true);
            if ($value !== '' && $dataType !== 'boolean' && ($numericType || $unit !== 'none') && $numeric === null) {
                $errors[] = __('product_import.validation.number', ['field' => $definition['label'] ?? $code, 'value' => $value]);
            } elseif ($value !== '' && $dataType !== 'boolean' && $numeric !== null && $unit !== 'none' && ProductImportFieldCoercion::isUnitPresetCompatible($code, $unit)) {
                [$factor, $unitLabel] = ProductImportFieldCoercion::conversion($unit);
                if ($factor !== 1.0) {
                    $displayUnit = $unitLabel === 'm3' ? 'm³' : $unitLabel;
                    $normalized[] = ($definition['label'] ?? $code).': '.$this->formatNumber((float) $numeric * $factor).' '.$displayUnit;
                }
            } elseif ($value !== '' && $numeric !== null && $numericType) {
                $normalized[] = ($definition['label'] ?? $code).': '.$numeric;
            }
            if ($value !== '' && in_array($code, ['sku', 'gtin'], true) && preg_match('/^\d+(\.0+)?$/', $value)) {
                $warnings[] = __('product_import.validation.identifier_text', ['field' => strtoupper($code)]);
            }
        }
        if (trim((string) ($mapped['name'] ?? '')) === '') {
            $errors[] = __('product_import.validation.name');
        }
        $row['_errors'] = array_values(array_unique($errors));
        $row['_warnings'] = array_values(array_unique($warnings));
        $row['_normalized_text'] = implode("\n", $normalized);
        $row['_errors_text'] = implode("\n", $row['_errors']);
        $row['_warnings_text'] = implode("\n", $row['_warnings']);
        $row['_error_count'] = count($row['_errors']);
        $row['_warning_count'] = count($row['_warnings']);

        return $row;
    }

    /**
     * «5,2 кг» or «600 mm» in the unit of the field; null when the unit is unknown or of another measure.
     *
     * @param  array<string, mixed>  $definition
     */
    private function measured(string $value, array $definition, string $separator): ?string
    {
        $unit = $definition['measure'] ?? null;
        if (! is_string($unit) || ($definition['unit'] ?? 'none') !== 'none' || preg_match('/^(-?\d[\d\s.,\x{00A0}]*?)\s*(\p{L}[^\d]*|["″\'].*)$/u', trim($value), $parts) !== 1) {
            return null;
        }
        $number = $this->decimal($parts[1], $separator);
        $stated = MeasureUnits::after($parts[2], [$unit]) ?? [];
        $converted = $number === null || $stated === [] ? null : MeasureUnits::convert((float) $number, $stated[0], $unit);

        return $converted === null ? null : rtrim(rtrim(number_format($converted, 6, '.', ''), '0'), '.');
    }

    private function decimal(string $value, string $separator): ?string
    {
        $value = preg_replace('/[\x{00A0}\s]+/u', '', trim($value)) ?? '';
        if ($value === '' || preg_match('/[^0-9,.\-]/u', $value) || substr_count($value, '-') > 1 || (str_contains($value, '-') && ! str_starts_with($value, '-'))) {
            return null;
        }
        $negative = str_starts_with($value, '-');
        $unsigned = ltrim($value, '-');
        if ($separator === ',') {
            if (str_contains($unsigned, ',') && str_contains($unsigned, '.')) {
                [$whole, $fraction] = explode(',', $unsigned, 2);
                if (! preg_match('/^\d{1,3}(?:\.\d{3})+$/', $whole) || ! preg_match('/^\d+$/', $fraction)) {
                    return null;
                }
                $unsigned = str_replace('.', '', $whole).'.'.$fraction;
            } elseif (str_contains($unsigned, ',')) {
                if (substr_count($unsigned, ',') !== 1) {
                    return null;
                }
                [$whole, $fraction] = explode(',', $unsigned, 2);
                if (! preg_match('/^\d+$/', $whole) || ! preg_match('/^\d+$/', $fraction)) {
                    return null;
                }
                $unsigned = $whole.'.'.$fraction;
            } elseif (str_contains($unsigned, '.')) {
                if (! preg_match('/^\d{1,3}(?:\.\d{3})+$/', $unsigned)) {
                    return null;
                }
                $unsigned = str_replace('.', '', $unsigned);
            }
        } else {
            if (str_contains($unsigned, '.') && str_contains($unsigned, ',')) {
                [$whole, $fraction] = explode('.', $unsigned, 2);
                if (! preg_match('/^\d{1,3}(?:,\d{3})+$/', $whole) || ! preg_match('/^\d+$/', $fraction)) {
                    return null;
                }
                $unsigned = str_replace(',', '', $whole).'.'.$fraction;
            } elseif (str_contains($unsigned, ',')) {
                if (! preg_match('/^\d{1,3}(?:,\d{3})+$/', $unsigned)) {
                    return null;
                }
                $unsigned = str_replace(',', '', $unsigned);
            } elseif (substr_count($unsigned, '.') > 1) {
                return null;
            }
        }
        $normalized = ($negative ? '-' : '').$unsigned;

        return preg_match('/^-?\d+(?:\.\d+)?$/', $normalized) ? $normalized : null;
    }

    private function formatNumber(float $value): string
    {
        return rtrim(rtrim(number_format($value, 6, '.', ''), '0'), '.');
    }

    private function storageUnitLabel(string $unit): string
    {
        if ($unit === '') {
            return '';
        }

        $key = 'product_import.storage_unit_labels.'.$unit;
        $label = __($key);

        return $label !== $key ? $label : $unit;
    }

    private function matchesSearch(array $row, string $search): bool
    {
        $needle = mb_strtolower($search);
        foreach ($row as $key => $value) {
            if (str_starts_with((string) $key, 'col_') && str_contains(mb_strtolower((string) $value), $needle)) {
                return true;
            }
        }

        return str_contains((string) $row['source_row'], $needle) || str_contains(mb_strtolower($row['_errors_text']), $needle) || str_contains(mb_strtolower($row['_warnings_text']), $needle);
    }

    private function allowedSorter(mixed $sorter, array $headers): ?array
    {
        if (! is_array($sorter)) {
            return null;
        }
        $field = (string) ($sorter['field'] ?? '');
        if ($field !== 'source_row' && (! preg_match('/^col_(\d+)$/', $field, $matches) || ! array_key_exists((int) $matches[1], $headers))) {
            return null;
        }
        $direction = strtolower((string) ($sorter['dir'] ?? 'asc'));

        return in_array($direction, ['asc', 'desc'], true) ? [$field, $direction] : null;
    }

    private function allowedFilters(mixed $filters, array $headers): array
    {
        if (! is_array($filters)) {
            return [];
        }
        $allowed = [];
        foreach (array_slice($filters, 0, 12) as $filter) {
            if (! is_array($filter)) {
                continue;
            }
            $field = (string) ($filter['field'] ?? '');
            $validField = $field === '_errors_text' || $field === 'source_row' || preg_match('/^col_(\d+)$/', $field, $matches) && array_key_exists((int) $matches[1], $headers);
            $value = trim((string) ($filter['value'] ?? ''));
            if ($validField && $value !== '' && mb_strlen($value) <= 100) {
                $allowed[] = [$field, mb_strtolower($value)];
            }
        }

        return $allowed;
    }

    private function matchesFilters(array $row, array $filters): bool
    {
        foreach ($filters as [$field, $needle]) {
            if (! str_contains(mb_strtolower((string) ($row[$field] ?? '')), $needle)) {
                return false;
            }
        }

        return true;
    }

    private function guessCsvDelimiter(string $path): ?string
    {
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            return null;
        }
        $lines = [];
        $bytes = 0;
        try {
            while (count($lines) < 12 && $bytes < 65_536) {
                $line = fgets($handle, min(8192, 65_537 - $bytes));
                if ($line === false) {
                    break;
                }
                $bytes += strlen($line);
                if (trim($line) !== '') {
                    $lines[] = $line;
                }
            }
        } finally {
            fclose($handle);
        }
        if ($lines === []) {
            return null;
        }
        $scores = [];
        foreach ([',', ';', "\t", '|'] as $delimiter) {
            $counts = array_map(fn ($line) => count(str_getcsv($line, $delimiter)), $lines);
            $average = array_sum($counts) / count($counts);
            $variance = array_sum(array_map(fn ($count) => ($count - $average) ** 2, $counts)) / count($counts);
            $scores[$delimiter] = $average - $variance;
        }
        arsort($scores);
        $keys = array_keys($scores);
        if (($scores[$keys[0]] ?? 0) <= 1 || abs(($scores[$keys[0]] ?? 0) - ($scores[$keys[1]] ?? 0)) < 0.01) {
            return null;
        }

        return $keys[0];
    }

    private function guessCsvEncoding(string $path): string
    {
        $handle = fopen($path, 'rb');
        $sample = $handle === false ? '' : fread($handle, 65536);
        if (is_resource($handle)) {
            fclose($handle);
        }

        if (str_starts_with((string) $sample, "\xEF\xBB\xBF")) {
            return 'UTF-8';
        }

        return mb_check_encoding((string) $sample, 'UTF-8') ? 'UTF-8' : 'Windows-1251';
    }

    private function sheetNames(string $path, string $extension): array
    {
        if ($extension === 'csv') {
            return ['CSV'];
        }
        $reader = new XlsxReader;
        $reader->open($path);
        $names = [];
        try {
            foreach ($reader->getSheetIterator() as $sheet) {
                $names[] = $sheet->getName();
            }
        } finally {
            $reader->close();
        }

        return $names;
    }

    private function suggestHeaderRow(string $path, string $extension, ?string $sheet, string $encoding, string $delimiter): int
    {
        $best = 1;
        $scoreBest = -1;
        foreach ($this->rawRows($path, $extension, $sheet, $encoding, $delimiter) as $record) {
            if ($record['line'] > 30) {
                break;
            }
            $values = array_filter(array_map(fn ($value) => trim((string) $value), $record['values']));
            $nonempty = count($values);
            if ($nonempty < 2) {
                continue;
            }
            $score = $nonempty * 3 + count(array_unique(array_map('mb_strtolower', $values))) * 2 + count(array_filter($values, fn ($value) => ! is_numeric($value)));
            if ($score > $scoreBest) {
                $scoreBest = $score;
                $best = $record['line'];
            }
        }

        return $best;
    }

    /**
     * Rows of the table with characteristics that are packed in cells as columns of their own.
     *
     * @param  array<string, mixed>  $meta
     * @return \Generator<int, array{line: int, values: array<int, mixed>}>
     */
    private function tableRows(User $user, Workspace $workspace, string $id, array $meta, string $path, string $sheet, int $headerRow, string $encoding, string $delimiter): \Generator
    {
        $rows = fn (): \Generator => $this->rawRows($path, $meta['extension'], $sheet, $encoding, $delimiter);
        $packed = new PackedColumns;
        $key = hash('sha256', json_encode([$sheet, $headerRow, $encoding, $delimiter], JSON_THROW_ON_ERROR));
        $headers = [];
        foreach ($rows() as $record) {
            if ($record['line'] >= $headerRow) {
                $headers = $record['line'] === $headerRow ? $this->cleanHeaders($record['values']) : [];
                break;
            }
        }
        $steps = $meta['packed'][$key] ?? null;
        if ($steps === null) {
            $steps = $packed->find($headers, (function () use ($rows, $headerRow): \Generator {
                foreach ($rows() as $record) {
                    if ($record['line'] > $headerRow) {
                        yield $record['values'];
                    }
                }
            })());
            $this->writeSessionMeta($user, $workspace, $id, ['packed' => [$key => $steps]]);
        }
        foreach ($rows() as $record) {
            if ($record['line'] === $headerRow) {
                $record['values'] = $packed->headers($headers, $steps);
            } elseif ($record['line'] > $headerRow && ! $this->blankRow($record['values'])) {
                $record['values'] = $packed->values($record['values'], $steps, count($headers));
            }
            yield $record;
        }
    }

    private function rawRows(string $path, string $extension, ?string $sheet, string $encoding, string $delimiter): \Generator
    {
        if ($extension === 'csv') {
            $reader = CsvReader::from($path);
            $reader->setDelimiter($delimiter);
            if (strcasecmp($encoding, 'UTF-8') !== 0) {
                CharsetConverter::addTo($reader, $encoding, 'UTF-8');
            }
            $line = 0;
            foreach ($reader->getRecords() as $values) {
                yield ['line' => ++$line, 'values' => array_values($values)];
                if ($line > self::MAX_ROWS + 100) {
                    throw new RuntimeException(__('product_import.errors.rows'));
                }
            }

            return;
        }
        $reader = new XlsxReader;
        $reader->open($path);
        try {
            foreach ($reader->getSheetIterator() as $current) {
                if ($sheet !== null && $current->getName() !== $sheet) {
                    continue;
                }
                $line = 0;
                foreach ($current->getRowIterator() as $row) {
                    yield ['line' => ++$line, 'values' => array_map([$this, 'cellValue'], $row->toArray())];
                    if ($line > self::MAX_ROWS + 100) {
                        throw new RuntimeException(__('product_import.errors.rows'));
                    }
                }
                if ($sheet !== null) {
                    return;
                }
            }
        } finally {
            $reader->close();
        }
    }

    private function cellValue(mixed $value): string
    {
        return $value instanceof \DateTimeInterface ? $value->format('Y-m-d H:i:s') : (is_scalar($value) ? (string) $value : '');
    }

    private function auditWorkbook(string $path): void
    {
        if (! class_exists(ZipArchive::class)) {
            throw new RuntimeException(__('product_import.errors.zip_missing'));
        }
        $zip = new ZipArchive;
        if ($zip->open($path) !== true) {
            throw new RuntimeException(__('product_import.errors.invalid_workbook'));
        }
        $total = 0;
        try {
            if ($zip->numFiles > 5000) {
                throw new RuntimeException(__('product_import.errors.zip_entries'));
            }
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                if (! is_array($stat)) {
                    throw new RuntimeException(__('product_import.errors.invalid_workbook'));
                }
                $name = (string) ($stat['name'] ?? '');
                if (stripos($name, 'vbaproject.bin') !== false) {
                    throw new RuntimeException(__('product_import.errors.macros'));
                }
                $size = (int) ($stat['size'] ?? 0);
                $compressed = max(1, (int) ($stat['comp_size'] ?? 0));
                $total += $size;
                if ($total > 100_000_000 || $size > 50_000_000 || $size / $compressed > 100) {
                    throw new RuntimeException(__('product_import.errors.zip_bomb'));
                }
                if (preg_match('#^xl/worksheets/[^/]+\.xml$#i', $name)) {
                    $stream = $zip->getStream($name);
                    if ($stream === false) {
                        throw new RuntimeException(__('product_import.errors.invalid_workbook'));
                    }
                    $tail = '';
                    while (! feof($stream)) {
                        $chunk = fread($stream, 8192);
                        if (! is_string($chunk)) {
                            break;
                        }
                        $buffer = $tail.$chunk;
                        if (preg_match('/<(?:[A-Za-z_][A-Za-z0-9_.-]*:)?f(?:\s|>)/i', $buffer)) {
                            fclose($stream);
                            throw new RuntimeException(__('product_import.errors.formulas'));
                        }
                        $lastTagStart = strrpos($buffer, '<');
                        $lastTagEnd = strrpos($buffer, '>');
                        $tail = $lastTagStart !== false && ($lastTagEnd === false || $lastTagStart > $lastTagEnd)
                            ? substr($buffer, $lastTagStart)
                            : '';
                    }
                    fclose($stream);
                }
            }
        } finally {
            $zip->close();
        }
    }

    private function cleanHeaders(array $values): array
    {
        $headers = [];
        foreach ($values as $index => $value) {
            $name = trim(preg_replace('/\s+/u', ' ', (string) $value) ?? '');
            $name = preg_replace('/^\x{FEFF}/u', '', $name) ?? $name;
            $headers[$index] = $name !== '' ? mb_substr($name, 0, 160) : __('product_import.unnamed_column', ['number' => $index + 1]);
        }

        return $headers;
    }

    private function blankRow(array $values): bool
    {
        foreach ($values as $value) {
            if (trim((string) $value) !== '') {
                return false;
            }
        }

        return true;
    }

    private function normalizeLabel(string $value): string
    {
        $value = trim($value);
        if (class_exists(\Normalizer::class)) {
            $normalized = \Normalizer::normalize($value, \Normalizer::FORM_KC);
            if (is_string($normalized)) {
                $value = $normalized;
            }
        }
        $value = mb_convert_case($value, MB_CASE_FOLD, 'UTF-8');

        return preg_replace('/[\p{P}\p{Z}\s]+/u', '', $value) ?? '';
    }

    private function directory(Workspace $workspace, User $user, string $id): string
    {
        if (! Str::isUuid($id)) {
            throw new RuntimeException(__('product_import.errors.session'));
        }

        return 'product-imports/'.$workspace->getKey().'/'.$user->getAuthIdentifier().'/'.$id;
    }

    private function profilePath(Workspace $workspace, User $user): string
    {
        return 'product-import-profiles/'.$workspace->getKey().'/'.$user->getAuthIdentifier().'.json';
    }

    private function session(User $user, Workspace $workspace, string $id): array
    {
        $meta = $this->readJson($this->directory($workspace, $user, $id).'/session.json', []);
        if (($meta['user_id'] ?? null) !== (string) $user->getAuthIdentifier() || ($meta['workspace_id'] ?? null) !== (string) $workspace->getKey()) {
            throw new RuntimeException(__('product_import.errors.session'));
        }

        return $meta;
    }

    private function assertDraft(array $meta): void
    {
        if (! ($meta['draft_ready'] ?? false)) {
            throw new RuntimeException(__('product_import.errors.draft_missing'));
        }
    }

    private function sourcePath(Workspace $workspace, User $user, array $meta): string
    {
        return Storage::disk('local')->path($this->directory($workspace, $user, $meta['id']).'/source.'.$meta['extension']);
    }

    private function readDraftRows(string $directory): \Generator
    {
        $handle = fopen(Storage::disk('local')->path($directory.'/rows.jsonl'), 'rb');
        if ($handle === false) {
            throw new RuntimeException(__('product_import.errors.draft_missing'));
        }
        try {
            while (($line = fgets($handle)) !== false) {
                $row = json_decode($line, true);
                if (is_array($row)) {
                    yield $row;
                }
            }
        } finally {
            fclose($handle);
        }
    }

    private function findRow(string $directory, string $key): ?array
    {
        foreach ($this->readDraftRows($directory) as $row) {
            if (hash_equals((string) $row['row_key'], $key)) {
                return $row;
            }
        }

        return null;
    }

    private function readJson(string $path, array $fallback): array
    {
        if (! Storage::disk('local')->exists($path)) {
            return $fallback;
        }
        $value = json_decode(Storage::disk('local')->get($path), true);

        return is_array($value) ? $value : $fallback;
    }

    private function writeJson(string $path, array $value): void
    {
        $disk = Storage::disk('local');
        $disk->makeDirectory(dirname($path));
        $tmp = $path.'.'.Str::random(8).'.tmp';
        $disk->put($tmp, json_encode($value, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR));
        rename($disk->path($tmp), $disk->path($path));
    }

    private function protectCsv(string $value): string
    {
        return preg_match('/^[\s\x00-\x1f]*[=+\-@]/u', $value) ? "'".$value : $value;
    }
}
