<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class TestShardScriptTest extends TestCase
{
    private function repoRoot(): string
    {
        return dirname(__DIR__, 2);
    }

    private function scriptPath(): string
    {
        return $this->repoRoot().'/scripts/ci/test-shard.php';
    }

    private function runScript(string ...$args): array
    {
        $command = escapeshellarg(PHP_BINARY).' '.escapeshellarg($this->scriptPath());
        foreach ($args as $arg) {
            $command .= ' '.escapeshellarg($arg);
        }

        $stderrFile = tempnam(sys_get_temp_dir(), 'test-shard-stderr-');
        $this->assertNotFalse($stderrFile);
        $command .= ' 2>'.escapeshellarg($stderrFile);

        $output = [];
        $exitCode = 0;
        exec($command, $output, $exitCode);
        $stderr = is_file($stderrFile) ? (string) file_get_contents($stderrFile) : '';
        @unlink($stderrFile);

        return [
            'exit_code' => $exitCode,
            'output' => trim(implode("\n", $output)),
            'stderr' => trim($stderr),
        ];
    }

    /**
     * @return list<string>
     */
    private function shardFiles(int $shards, int $index): array
    {
        $result = $this->runScript('--shards='.$shards, '--index='.$index);
        $this->assertSame(0, $result['exit_code'], $result['output']."\n".$result['stderr']);

        if ($result['output'] === '') {
            return [];
        }

        return explode(' ', $result['output']);
    }

    #[Test]
    public function partitions_are_complete_without_duplicates(): void
    {
        $shards = 4;
        $merged = [];
        for ($i = 1; $i <= $shards; $i++) {
            $merged = array_merge($merged, $this->shardFiles($shards, $i));
        }

        $duplicateCounts = array_filter(array_count_values($merged), static fn (int $count): bool => $count > 1);
        $this->assertSame([], $duplicateCounts, 'Shard partitions must not list the same file twice: '.json_encode($duplicateCounts));

        $verify = $this->runScript('--shards=4', '--verify');
        $this->assertSame(0, $verify['exit_code'], $verify['stderr'] ?: $verify['output']);
    }

    #[Test]
    public function partitioning_is_deterministic(): void
    {
        $first = $this->shardFiles(4, 2);
        $second = $this->shardFiles(4, 2);

        $this->assertSame($first, $second);
    }

    #[Test]
    public function single_shard_contains_entire_discovered_set(): void
    {
        $single = $this->shardFiles(1, 1);
        $union = [];
        for ($i = 1; $i <= 4; $i++) {
            $union = array_merge($union, $this->shardFiles(4, $i));
        }

        sort($single);
        sort($union);

        $this->assertSame($union, $single);
    }

    #[Test]
    public function verify_fails_when_a_file_is_dropped_from_partitioning(): void
    {
        $brokenScript = $this->repoRoot().'/scripts/ci/.test-shard-broken.php';
        $source = file_get_contents($this->scriptPath());
        $this->assertNotFalse($source);

        $needle = '        $shards[$lightest][] = $item[\'path\'];';
        $this->assertStringContainsString($needle, $source);
        $source = str_replace(
            $needle,
            '// Intentionally drop assignments for verify-failure test.',
            $source,
        );
        file_put_contents($brokenScript, $source);

        $command = escapeshellarg(PHP_BINARY).' '.escapeshellarg($brokenScript)
            .' '.escapeshellarg('--shards=4').' '.escapeshellarg('--verify').' 2>&1';
        $output = [];
        $exitCode = 0;
        exec($command, $output, $exitCode);

        @unlink($brokenScript);

        $this->assertNotSame(0, $exitCode);
        $this->assertStringContainsString('Missing from shards', implode("\n", $output));
    }

    #[Test]
    public function destructive_database_tests_run_after_normal_tests_within_each_shard(): void
    {
        for ($shard = 1; $shard <= 4; $shard++) {
            $files = $this->shardFiles(4, $shard);
            $sawDestructive = false;
            foreach ($files as $file) {
                $content = file_get_contents($this->repoRoot().'/'.$file);
                $this->assertNotFalse($content);
                $destructive = (bool) preg_match('/DatabaseTruncation|migrate:fresh|migrate:refresh|migrate:rollback|->artisan\\(\'migrate|Artisan::call\\(\'migrate/', $content);
                if ($destructive) {
                    $sawDestructive = true;

                    continue;
                }

                $this->assertFalse($sawDestructive, "Normal test after destructive DB test in shard {$shard}: {$file}");
            }
        }
    }

    #[Test]
    public function verify_fails_for_cross_shard_non_psr4_helper_usage_in_temporary_tree(): void
    {
        $tempRoot = sys_get_temp_dir().'/test-shard-tree-'.uniqid('', true);
        mkdir($tempRoot.'/tests/Feature/Alpha', 0777, true);
        mkdir($tempRoot.'/tests/Feature/Beta', 0777, true);
        mkdir($tempRoot.'/tests/Unit', 0777, true);
        mkdir($tempRoot.'/tests/Integration', 0777, true);
        mkdir($tempRoot.'/tests/ci', 0777, true);

        file_put_contents($tempRoot.'/tests/Feature/Alpha/DeclTest.php', <<<'PHP'
<?php

namespace Tests\Feature\Alpha;

use PHPUnit\Framework\TestCase;

class DeclTest extends TestCase
{
    public function test_declares_helper(): void
    {
        $this->assertTrue(class_exists(InlineHelper::class));
    }
}

class InlineHelper
{
}
PHP);

        file_put_contents($tempRoot.'/tests/Feature/Beta/ConsumerTest.php', <<<'PHP'
<?php

namespace Tests\Feature\Beta;

use Tests\Feature\Alpha\InlineHelper;
use PHPUnit\Framework\TestCase;

class ConsumerTest extends TestCase
{
    public function test_uses_helper(): void
    {
        $this->assertInstanceOf(InlineHelper::class, new InlineHelper);
    }
}
PHP);

        file_put_contents($tempRoot.'/tests/ci/shard-weights.json', '{}');

        try {
            $verify = $this->runScript('--repo-root='.$tempRoot, '--shards=2', '--verify');
            $this->assertNotSame(0, $verify['exit_code']);
            $this->assertStringContainsString('Cross-shard helper violation', $verify['stderr']);
        } finally {
            $this->deleteDirectory($tempRoot);
        }
    }

    #[Test]
    public function missing_weight_entries_use_median_and_warn_on_stderr(): void
    {
        $weightsPath = $this->repoRoot().'/tests/ci/shard-weights.json';
        $hadWeights = is_file($weightsPath);
        $backup = $hadWeights ? file_get_contents($weightsPath) : null;

        try {
            $sample = [
                'tests/Unit/ExampleTest.php' => 1000,
                'tests/Unit/CatalogRowDataTest.php' => 3000,
            ];
            file_put_contents($weightsPath, json_encode($sample, JSON_THROW_ON_ERROR));

            $result = $this->runScript('--shards=4', '--stats');
            $this->assertSame(0, $result['exit_code'], $result['stderr']);
            $this->assertStringContainsString('Missing shard weights (using median 2000 ms)', $result['stderr']);
        } finally {
            if ($hadWeights) {
                file_put_contents($weightsPath, $backup);
            }
        }
    }

    private function deleteDirectory(string $directory): void
    {
        if (! is_dir($directory)) {
            return;
        }

        $items = scandir($directory);
        if ($items === false) {
            return;
        }

        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }

            $path = $directory.DIRECTORY_SEPARATOR.$item;
            if (is_dir($path)) {
                $this->deleteDirectory($path);
            } else {
                unlink($path);
            }
        }

        rmdir($directory);
    }
}
