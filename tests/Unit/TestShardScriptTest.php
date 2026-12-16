<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class TestShardScriptTest extends TestCase
{
    private function scriptPath(): string
    {
        return base_path('scripts/ci/test-shard.php');
    }

    private function runScript(string ...$args): array
    {
        $command = escapeshellarg(PHP_BINARY).' '.escapeshellarg($this->scriptPath());
        foreach ($args as $arg) {
            $command .= ' '.escapeshellarg($arg);
        }
        $output = [];
        $stderr = [];
        $exitCode = 0;
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $process = proc_open($command, $descriptors, $pipes);
        $this->assertNotFalse($process);
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);

        return [
            'exit_code' => $exitCode,
            'output' => trim($output),
            'stderr' => trim($stderr),
        ];
    }

  /** @return list<string> */
    private function shardFiles(int $shards, int $index): array
    {
        $result = $this->runScript('--shards='.$shards, '--index='.$index);
        $this->assertSame(0, $result['exit_code'], $result['output']);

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
        $this->assertSame(0, $verify['exit_code'], $verify['output']);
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
    public function intentional_ci_shard_failure_demo(): void
    {
        $this->fail('Intentional mysql-shards failure to verify aggregate mysql-tests is red (reverted next commit).');
    }

    #[Test]
    public function verify_fails_when_a_file_is_dropped_from_partitioning(): void
    {
        $brokenScript = base_path('scripts/ci/.test-shard-broken.php');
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
}