<?php

namespace Tests\Unit;

use FilesystemIterator;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Keeps docs/CAPABILITIES.md equal to the code and docs/DECISIONS.md linked to it,
 * so that nobody designs again what already exists or is already decided.
 */
class CapabilityRegistryTest extends TestCase
{
    private const CAPABILITIES = 'docs/CAPABILITIES.md';

    private const DECISIONS = 'docs/DECISIONS.md';

    private const CAPABILITY_COLUMNS = ['id', 'capability', 'state', 'screen', 'code', 'data', 'uses', 'decision', 'checked'];

    private const DECISION_COLUMNS = ['id', 'decision', 'status', 'date', 'limits', 'capabilities', 'text'];

    private const STATES = ['planned', 'preview', 'built', 'verified', 'retired'];

    private const STATUSES = ['approved', 'proposed', 'deferred', 'superseded'];

    /** Last number per area when the registry was introduced on 2026-12-24. Never raise it: a new row explains itself. */
    private const BASELINE = ['CAT' => 11, 'SRC' => 5, 'CH' => 10, 'AI' => 5, 'B2B' => 5, 'SYS' => 5];

    private const CURRENT_WORK_COLUMNS = ['open', 'today', 'next', 'forbidden'];

    /** Numbers that no decision ever had when the register was introduced. Never extend it: a new gap is a deleted decision. */
    private const UNUSED_DECISION_NUMBERS = [[6, 9], [27, 29], [39, 39], [60, 89]];

    private const LAST_DECISION_AT_START = 92;

    #[Test]
    public function every_screen_is_registered(): void
    {
        $screens = [];

        foreach (['app/Filament/Pages', 'app/Filament/Resources', 'app/Filament/Cabinet', 'app/Livewire'] as $directory) {
            foreach ($this->phpFiles($directory) as $path) {
                $source = (string) file_get_contents($path);

                if (preg_match('/^(?:final )?class (\w+) extends (Page|Resource|Component)\b/m', $source, $match)
                    || preg_match('/^(?:final )?class (\w+) extends ProcessPage\b/m', $source, $match)) {
                    // Pages inside a resource belong to the row of that resource.
                    if (! preg_match('#/(\w+Resource)/#', $path)) {
                        $screens[] = $match[1];
                    }
                }
            }
        }

        $this->assertNotEmpty($screens);
        $this->assertRegistered($screens, 'screen', 'Screens');
    }

    #[Test]
    public function every_model_has_exactly_one_owner(): void
    {
        $models = array_map(fn (string $path): string => basename($path, '.php'), $this->phpFiles('app/Models', false));

        $this->assertNotEmpty($models);
        $this->assertRegistered($models, 'data', 'Models');

        $owners = array_count_values($this->names('data'));
        $shared = array_keys(array_filter($owners, fn (int $count): bool => $count > 1));

        $this->assertSame([], $shared, 'A model belongs to one capability only. Extend its row instead of adding a second owner.');
    }

    #[Test]
    public function every_service_folder_is_registered(): void
    {
        $folders = [];

        foreach ($this->phpFiles('app/Services') as $path) {
            $folder = substr(dirname($path), strlen($this->root().'/app/'));

            if (! str_ends_with($folder, '/Exceptions')) {
                $folders[$folder] = $folder;
            }
        }

        $this->assertNotEmpty($folders);
        $this->assertRegistered(array_values($folders), 'code', 'Service folders');
    }

    #[Test]
    public function every_named_class_and_folder_is_alive(): void
    {
        $classes = [];

        foreach ($this->phpFiles('app') as $path) {
            $classes[basename($path, '.php')] = true;
        }

        $dead = [];

        foreach (['screen', 'code', 'data'] as $column) {
            foreach ($this->names($column) as $name) {
                $exists = str_contains($name, '/') ? is_dir($this->root().'/app/'.$name) : isset($classes[$name]);

                if (! $exists) {
                    $dead[] = $name;
                }
            }
        }

        $this->assertSame([], $dead, 'docs/CAPABILITIES.md names something that no longer exists.');
    }

    #[Test]
    public function every_link_opens_the_exact_heading(): void
    {
        $dead = [];

        foreach ([...array_column($this->rows(), 'decision'), ...array_column($this->decisions(), 'text')] as $cell) {
            preg_match_all('/\]\(([^)#]+)(?:#([^)]+))?\)/', $cell, $links, PREG_SET_ORDER);

            foreach ($links as $link) {
                $file = $this->root().'/docs/'.$link[1];

                if (! is_file($file) || (isset($link[2]) && ! in_array($link[2], $this->headingAnchors($file), true))) {
                    $dead[] = $link[1].(isset($link[2]) ? '#'.$link[2] : '');
                }
            }
        }

        $this->assertSame([], array_values(array_unique($dead)), 'A link to a decision does not open. Correct it when a heading changes.');
    }

    #[Test]
    public function capabilities_have_permanent_ids_and_valid_states(): void
    {
        $ids = array_column($this->rows(), 'id');

        $this->assertSame(array_values(array_unique($ids)), $ids, 'An ID belongs to one capability.');

        foreach ($this->rows() as $row) {
            $this->assertMatchesRegularExpression('/^('.implode('|', array_keys(self::BASELINE)).')-\d{3}$/', $row['id']);
            $this->assertContains($row['state'], self::STATES, $row['id']);
            $this->assertNotSame('', $row['decision'], $row['id'].': link the decision or write GAP.');
            $this->assertSame([], array_diff($this->references($row['uses']), $ids), $row['id'].' uses an unknown capability.');
        }

        foreach (self::BASELINE as $area => $last) {
            $numbers = array_map(
                fn (string $id): int => (int) substr($id, -3),
                array_filter($ids, fn (string $id): bool => str_starts_with($id, $area.'-')),
            );

            foreach (range(1, max($last, ...$numbers)) as $number) {
                $this->assertContains(sprintf('%s-%03d', $area, $number), $ids, 'Rows are not deleted and numbers are not skipped. Give the row the state "retired".');
            }
        }
    }

    #[Test]
    public function current_work_lists_exactly_what_is_unfinished(): void
    {
        $unfinished = [];

        foreach ($this->rows() as $row) {
            if (in_array($row['state'], ['planned', 'preview'], true)) {
                $unfinished[] = $row['id'];
            }
        }

        foreach ($this->decisions() as $decision) {
            if (in_array($decision['status'], ['proposed', 'deferred'], true)
                || ($decision['status'] === 'approved' && str_contains($decision['limits'], 'Not built'))) {
                $unfinished[] = $decision['id'];
            }
        }

        $listed = [];

        foreach ($this->table(self::CAPABILITIES, self::CURRENT_WORK_COLUMNS, 'Open') as $row) {
            array_push($listed, ...$this->references($row['open']), ...$this->decisionNumbers($row['open']));

            foreach ($row as $cell) {
                $this->assertNotSame('', $cell, 'Current work: say what is there today, what comes next and what is not allowed yet.');
            }
        }

        sort($unfinished);
        sort($listed);

        $this->assertSame($unfinished, $listed, 'Update "Current work" in docs/CAPABILITIES.md: every unfinished item once, no finished one.');
    }

    #[Test]
    public function a_new_capability_explains_why_an_existing_one_was_not_extended(): void
    {
        $silent = [];

        foreach ($this->rows() as $row) {
            [$area, $number] = explode('-', $row['id']);

            if ((int) $number > self::BASELINE[$area]
                && ($this->references($row['checked']) === [] || mb_strlen($row['checked']) < 30)) {
                $silent[] = $row['id'];
            }
        }

        $this->assertSame([], $silent, 'Name the existing rows that were checked and say why they could not be extended.');
    }

    #[Test]
    public function decisions_are_numbered_dated_and_linked(): void
    {
        $decisions = $this->decisions();
        $ids = array_column($decisions, 'id');
        $capabilities = array_column($this->rows(), 'id');

        $this->assertNotEmpty($decisions);
        $this->assertSame(array_values(array_unique($ids)), $ids, 'An ADR number belongs to one decision.');

        $numbers = array_map(fn (string $id): int => (int) substr($id, -3), $ids);
        $unused = array_merge(...array_map(fn (array $gap): array => range(...$gap), self::UNUSED_DECISION_NUMBERS));
        $missing = array_diff(range(1, max(self::LAST_DECISION_AT_START, ...$numbers)), $numbers);

        $this->assertSame($unused, array_values($missing), 'Decisions are not deleted: mark them as superseded. A new one takes the next number after the highest.');

        foreach ($decisions as $decision) {
            $this->assertMatchesRegularExpression('/^ADR-\d{3}$/', $decision['id']);
            $this->assertContains($decision['status'], self::STATUSES, $decision['id']);
            $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $decision['date'], $decision['id']);
            $this->assertNotSame('', $decision['text'], $decision['id'].': link the full text or write "here".');
            $this->assertSame([], array_diff($this->references($decision['capabilities']), $capabilities), $decision['id'].' names an unknown capability.');
            $this->assertSame([], array_diff($this->decisionNumbers($decision['limits']), $ids), $decision['id'].' names an unknown decision.');

            if ($decision['status'] === 'superseded') {
                $this->assertMatchesRegularExpression('/Replaced by ADR-\d{3}/', $decision['limits'], $decision['id']);
            }
        }

        foreach ($this->rows() as $row) {
            $this->assertSame([], array_diff($this->decisionNumbers($row['decision']), $ids), $row['id'].' names an unknown decision.');
        }
    }

    #[Test]
    public function agents_get_the_registry_at_the_start_and_it_stays_short(): void
    {
        $claude = (string) file_get_contents($this->root().'/CLAUDE.md');
        $agents = (string) file_get_contents($this->root().'/AGENTS.md');

        $this->assertStringContainsString('@AGENTS.md', $claude);
        $this->assertStringContainsString('@'.self::CAPABILITIES, $claude);
        $this->assertStringContainsString(self::CAPABILITIES, $agents);
        $this->assertStringContainsString(self::DECISIONS, $agents);
        $this->assertLessThanOrEqual(200, count(file($this->root().'/AGENTS.md')), 'Agents follow short instructions. Move details to docs/.');
        $this->assertLessThanOrEqual(24_000, filesize($this->root().'/'.self::CAPABILITIES), 'Keep one line per capability. Move details to the linked document.');
    }

    /** @param list<string> $expected */
    private function assertRegistered(array $expected, string $column, string $what): void
    {
        $missing = array_values(array_diff($expected, $this->names($column)));
        sort($missing);

        $this->assertSame([], $missing, $what.' without a row in docs/CAPABILITIES.md. First look for a row to extend.');
    }

    /** @return list<string> */
    private function names(string $column): array
    {
        $names = [];

        foreach ($this->rows() as $row) {
            preg_match_all('/`([^`]+)`/', $row[$column], $matches);
            array_push($names, ...$matches[1]);
        }

        return $names;
    }

    /** @return list<array<string, string>> */
    private function rows(): array
    {
        return $this->table(self::CAPABILITIES, self::CAPABILITY_COLUMNS);
    }

    /** @return list<array<string, string>> */
    private function decisions(): array
    {
        return $this->table(self::DECISIONS, self::DECISION_COLUMNS);
    }

    /**
     * @param  list<string>  $columns
     * @return list<array<string, string>>
     */
    private function table(string $file, array $columns, string $firstColumn = 'ID'): array
    {
        $rows = [];
        $header = null;

        foreach (file($this->root().'/'.$file, FILE_IGNORE_NEW_LINES) as $line) {
            if (! str_starts_with($line, '|')) {
                $header = null;

                continue;
            }

            $cells = array_map('trim', explode('|', substr(rtrim($line), 1, -1)));

            if ($header === null) {
                $header = $cells[0];

                continue;
            }

            if ($header !== $firstColumn || str_starts_with($line, '|---')) {
                continue;
            }

            $this->assertCount(count($columns), $cells, 'Wrong number of columns: '.$line);
            $rows[] = array_combine($columns, $cells);
        }

        return $rows;
    }

    /** @return list<string> */
    private function references(string $cell): array
    {
        preg_match_all('/\b(?:'.implode('|', array_keys(self::BASELINE)).')-\d+\b/', $cell, $matches);

        return $matches[0];
    }

    /** @return list<string> */
    private function decisionNumbers(string $cell): array
    {
        preg_match_all('/\bADR-\d+\b/', $cell, $matches);

        return $matches[0];
    }

    /**
     * Anchors as GitHub makes them, so that a checked link really jumps to the text.
     *
     * @return list<string>
     */
    private function headingAnchors(string $file): array
    {
        $anchors = [];

        foreach (file($file, FILE_IGNORE_NEW_LINES) as $line) {
            if (preg_match('/^#{1,6} (.+)$/', $line, $match)) {
                $slug = preg_replace('/[^\p{L}\p{M}\p{N}_ -]/u', '', mb_strtolower(trim($match[1])));
                $anchors[] = str_replace(' ', '-', (string) $slug);
            }
        }

        return $anchors;
    }

    /** @return list<string> */
    private function phpFiles(string $directory, bool $recursive = true): array
    {
        $path = $this->root().'/'.$directory;

        if (! $recursive) {
            return glob($path.'/*.php') ?: [];
        }

        $files = [];

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }

        return $files;
    }

    private function root(): string
    {
        return dirname(__DIR__, 2);
    }
}
