<?php

declare(strict_types=1);

/**
 * Partition PHPUnit test files (tests/Unit, tests/Feature, tests/Integration)
 * into balanced shards for parallel CI runners.
 */

const TEST_ROOT_DIRS = [
    'tests/Unit',
    'tests/Feature',
    'tests/Integration',
];

const WEIGHTS_FILE = 'tests/ci/shard-weights.json';

function usage(): void
{
    $self = basename(__FILE__);
    fwrite(STDERR, <<<USAGE
Usage: php scripts/ci/{$self} --shards=N --index=K
       php scripts/ci/{$self} --shards=N --verify

  --shards=N   Number of shards (required unless only --verify with defaults)
  --index=K    1-based shard index; prints space-separated test file paths
  --verify     Exit 0 if shards partition the discovered set exactly once

USAGE);
}

function normalizePath(string $path): string
{
    return str_replace('\\', '/', $path);
}

function isAbstractTestFile(string $relativePath): bool
{
    $contents = @file_get_contents($relativePath);
    if ($contents === false) {
        return true;
    }

    if (preg_match('/\babstract\s+class\s+\w+/i', $contents) === 1) {
        return true;
    }

    return false;
}

/**
 * @return array<string, int> path => weight
 */
function loadWeights(string $repoRoot): array
{
    $path = $repoRoot.'/'.WEIGHTS_FILE;
    if (! is_file($path)) {
        return [];
    }

    $json = file_get_contents($path);
    if ($json === false) {
        return [];
    }

    $decoded = json_decode($json, true);
    if (! is_array($decoded)) {
        fwrite(STDERR, "Invalid JSON in ".WEIGHTS_FILE.PHP_EOL);

        exit(2);
    }

    $weights = [];
    foreach ($decoded as $key => $value) {
        if (! is_string($key) || (! is_int($value) && ! is_float($value))) {
            fwrite(STDERR, "Invalid weight entry in ".WEIGHTS_FILE.PHP_EOL);

            exit(2);
        }
        $weights[normalizePath($key)] = (int) $value;
    }

    return $weights;
}

/**
 * @return list<string> sorted relative paths
 */
function discoverTestFiles(string $repoRoot): array
{
    $files = [];

    foreach (TEST_ROOT_DIRS as $dir) {
        $absoluteDir = $repoRoot.'/'.$dir;
        if (! is_dir($absoluteDir)) {
            continue;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($absoluteDir, FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $fileInfo) {
            if (! $fileInfo->isFile()) {
                continue;
            }

            $filename = $fileInfo->getFilename();
            if (! str_ends_with($filename, 'Test.php')) {
                continue;
            }

            $relative = normalizePath(substr($fileInfo->getPathname(), strlen($repoRoot) + 1));
            if (isAbstractTestFile($relative)) {
                continue;
            }

            $files[] = $relative;
        }
    }

    $files = array_values(array_unique($files));
    sort($files, SORT_STRING);

    return $files;
}

/**
 * @param  list<string>  $files
 * @param  array<string, int>  $weights
 * @return list<list<string>>
 */
function partitionFiles(array $files, int $shardCount, string $repoRoot, array $weights): array
{
    $weighted = [];
    foreach ($files as $path) {
        $weight = $weights[$path] ?? filesize($repoRoot.'/'.$path);
        if ($weight < 1) {
            $weight = 1;
        }
        $weighted[] = ['path' => $path, 'weight' => $weight];
    }

    usort($weighted, static function (array $a, array $b): int {
        if ($a['weight'] !== $b['weight']) {
            return $b['weight'] <=> $a['weight'];
        }

        return $a['path'] <=> $b['path'];
    });

    $shards = array_fill(0, $shardCount, []);
    $shardWeights = array_fill(0, $shardCount, 0);

    foreach ($weighted as $item) {
        $lightest = 0;
        for ($i = 1; $i < $shardCount; $i++) {
            if ($shardWeights[$i] < $shardWeights[$lightest]) {
                $lightest = $i;
            } elseif ($shardWeights[$i] === $shardWeights[$lightest]) {
                if ($i < $lightest) {
                    $lightest = $i;
                }
            }
        }

        $shards[$lightest][] = $item['path'];
        $shardWeights[$lightest] += $item['weight'];
    }

    foreach ($shards as $i => $shardFiles) {
        sort($shardFiles, SORT_STRING);
        $shards[$i] = $shardFiles;
    }

    return $shards;
}

/**
 * @param  list<list<string>>  $shards
 * @param  list<string>  $allFiles
 */
function verifyShards(array $shards, array $allFiles): bool
{
    $seen = [];
    foreach ($shards as $index => $shardFiles) {
        foreach ($shardFiles as $path) {
            if (isset($seen[$path])) {
                fwrite(STDERR, "Duplicate in shards: {$path}".PHP_EOL);

                return false;
            }
            $seen[$path] = $index + 1;
        }
    }

    $missing = array_diff($allFiles, array_keys($seen));
    if ($missing !== []) {
        fwrite(STDERR, 'Missing from shards: '.implode(', ', $missing).PHP_EOL);

        return false;
    }

    $extra = array_diff(array_keys($seen), $allFiles);
    if ($extra !== []) {
        fwrite(STDERR, 'Unknown files in shards: '.implode(', ', $extra).PHP_EOL);

        return false;
    }

    return true;
}

$repoRoot = normalizePath(realpath(__DIR__.'/../..') ?: getcwd());

$shardCount = null;
$index = null;
$verify = false;

foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--verify') {
        $verify = true;

        continue;
    }

    if (str_starts_with($arg, '--shards=')) {
        $shardCount = (int) substr($arg, strlen('--shards='));

        continue;
    }

    if (str_starts_with($arg, '--index=')) {
        $index = (int) substr($arg, strlen('--index='));

        continue;
    }

    fwrite(STDERR, "Unknown argument: {$arg}".PHP_EOL);
    usage();

    exit(2);
}

if ($shardCount === null) {
    fwrite(STDERR, "--shards is required".PHP_EOL);
    usage();

    exit(2);
}

if ($shardCount < 1) {
    fwrite(STDERR, '--shards must be >= 1'.PHP_EOL);

    exit(2);
}

$allFiles = discoverTestFiles($repoRoot);
$weights = loadWeights($repoRoot);
$shards = partitionFiles($allFiles, $shardCount, $repoRoot, $weights);

if ($verify) {
    exit(verifyShards($shards, $allFiles) ? 0 : 1);
}

if ($index === null) {
    fwrite(STDERR, '--index is required unless --verify'.PHP_EOL);
    usage();

    exit(2);
}

if ($index < 1 || $index > $shardCount) {
    fwrite(STDERR, "--index must be between 1 and {$shardCount}".PHP_EOL);

    exit(2);
}

echo implode(' ', $shards[$index - 1]);

exit(0);
