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
       php scripts/ci/{$self} --shards=N --stats

  --shards=N      Number of shards
  --index=K       1-based shard index; prints space-separated test file paths (execution order)
  --verify        Exit 0 if partitions are complete and shard-safe
  --stats         Print per-shard weight totals to stdout
  --repo-root=DIR Optional repository root (for isolated verify tests)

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
        fwrite(STDERR, 'Invalid JSON in '.WEIGHTS_FILE.PHP_EOL);

        exit(2);
    }

    $weights = [];
    foreach ($decoded as $key => $value) {
        if (! is_string($key) || (! is_int($value) && ! is_float($value))) {
            fwrite(STDERR, 'Invalid weight entry in '.WEIGHTS_FILE.PHP_EOL);

            exit(2);
        }
        $weights[normalizePath($key)] = (int) $value;
    }

    return $weights;
}

/**
 * @param  list<int>  $values
 */
function medianWeight(array $values): int
{
    if ($values === []) {
        return 1;
    }

    sort($values, SORT_NUMERIC);
    $count = count($values);
    $middle = intdiv($count, 2);

    if ($count % 2 === 1) {
        return max(1, $values[$middle]);
    }

    return max(1, (int) round(($values[$middle - 1] + $values[$middle]) / 2));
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
            if (isAbstractTestFile($repoRoot.'/'.$relative)) {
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
 * @return array{0: string, 1: array<string, string>}
 */
function parseNamespaceAndUses(string $content): array
{
    $namespace = '';
    if (preg_match('/^namespace\s+([^;]+);/m', $content, $match) === 1) {
        $namespace = trim($match[1]);
    }

    $uses = [];
    if (preg_match_all('/^use\s+([^;]+);/m', $content, $matches, PREG_SET_ORDER) === false) {
        return [$namespace, $uses];
    }

    foreach ($matches as $useMatch) {
        $statement = trim($useMatch[1]);
        if (preg_match('/^(.+)\s+as\s+(\w+)$/i', $statement, $aliasMatch) === 1) {
            $uses[trim($aliasMatch[2])] = trim($aliasMatch[1]);

            continue;
        }

        $parts = explode('\\', $statement);
        $uses[end($parts)] = $statement;
    }

    return [$namespace, $uses];
}

function fqcnToTestPath(string $fqcn): string
{
    if (! str_starts_with($fqcn, 'Tests\\')) {
        return '';
    }

    $relative = substr($fqcn, strlen('Tests\\'));

    return 'tests/'.str_replace('\\', '/', $relative).'.php';
}

/**
 * @return list<array{fqcn: string, short: string, file: string}>
 */
function declaredNonPsr4Types(string $relativePath, string $repoRoot): array
{
    $absolute = $repoRoot.'/'.$relativePath;
    $content = @file_get_contents($absolute);
    if ($content === false) {
        return [];
    }

    [$namespace] = parseNamespaceAndUses($content);
    if ($namespace === '') {
        return [];
    }

    $declarations = [];
    $reservedNames = ['extends', 'implements', 'use', 'insteadof', 'as', 'readonly'];
    if (preg_match_all(
        '/^\s*(?:abstract\s+)?(?:final\s+)?(class|interface|trait|enum)\s+(\w+)\b/m',
        $content,
        $matches,
        PREG_SET_ORDER
    ) !== false) {
        foreach ($matches as $match) {
            $shortName = $match[2];
            if (in_array($shortName, $reservedNames, true)) {
                continue;
            }

            $fqcn = $namespace.'\\'.$shortName;
            $expectedPath = fqcnToTestPath($fqcn);
            if ($expectedPath === '') {
                continue;
            }

            if (normalizePath($expectedPath) !== normalizePath($relativePath)) {
                $declarations[] = [
                    'fqcn' => $fqcn,
                    'short' => $shortName,
                    'file' => normalizePath($relativePath),
                ];
            }
        }
    }

    return $declarations;
}

function referencesType(string $content, string $namespace, array $uses, string $shortName, string $fqcn): bool
{
    $reservedNames = ['extends', 'implements', 'use', 'insteadof', 'as', 'readonly', 'new', 'class'];
    if (in_array($shortName, $reservedNames, true)) {
        return false;
    }

    if (str_contains($content, $fqcn)) {
        return true;
    }

    if (isset($uses[$shortName]) && $uses[$shortName] === $fqcn) {
        return preg_match('/\b'.preg_quote($shortName, '/').'\b/', $content) === 1;
    }

    $declaringNamespace = substr($fqcn, 0, (int) strrpos($fqcn, '\\'));
    if ($declaringNamespace === $namespace && ! isset($uses[$shortName])) {
        return preg_match('/\b'.preg_quote($shortName, '/').'\b/', $content) === 1;
    }

    return false;
}

function isDestructiveDbTestFile(string $relativePath, string $repoRoot): bool
{
    $content = @file_get_contents($repoRoot.'/'.$relativePath);
    if ($content === false) {
        return false;
    }

    $patterns = [
        '/DatabaseTruncation/',
        '/migrate:fresh/',
        '/migrate:refresh/',
        '/migrate:rollback/',
        "/->artisan\\('migrate/",
        "/Artisan::call\\('migrate/",
    ];

    foreach ($patterns as $pattern) {
        if (preg_match($pattern, $content) === 1) {
            return true;
        }
    }

    return false;
}

/**
 * @param  list<string>  $files
 * @return list<string>
 */
function orderShardFilesForExecution(array $files, string $repoRoot): array
{
    $normal = [];
    $destructive = [];

    foreach ($files as $path) {
        if (isDestructiveDbTestFile($path, $repoRoot)) {
            $destructive[] = $path;
        } else {
            $normal[] = $path;
        }
    }

    sort($normal, SORT_STRING);
    sort($destructive, SORT_STRING);

    return array_merge($normal, $destructive);
}

/**
 * @param  list<string>  $files
 * @param  array<string, int>  $weights
 * @return array{weighted: list<array{path: string, weight: int}>, missing: list<string>, median: ?int}
 */
function buildWeightedFiles(array $files, string $repoRoot, array $weights): array
{
    $usingWeights = $weights !== [];
    $median = $usingWeights ? medianWeight(array_values($weights)) : null;
    $missing = [];
    $weighted = [];

    foreach ($files as $path) {
        if (isset($weights[$path])) {
            $weight = $weights[$path];
        } elseif ($usingWeights) {
            $weight = $median;
            $missing[] = $path;
        } else {
            $weight = (int) filesize($repoRoot.'/'.$path);
        }

        if ($weight < 1) {
            $weight = 1;
        }

        $weighted[] = ['path' => $path, 'weight' => $weight];
    }

    if ($missing !== []) {
        sort($missing, SORT_STRING);
        fwrite(STDERR, 'Missing shard weights (using median '.$median.' ms): '.implode(', ', $missing).PHP_EOL);
    }

    return ['weighted' => $weighted, 'missing' => $missing, 'median' => $median];
}

/**
 * @param  list<string>  $files
 * @param  array<string, int>  $weights
 * @return list<list<string>>
 */
function partitionFiles(array $files, int $shardCount, string $repoRoot, array $weights): array
{
    $built = buildWeightedFiles($files, $repoRoot, $weights);
    $weighted = $built['weighted'];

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
            } elseif ($shardWeights[$i] === $shardWeights[$lightest] && $i < $lightest) {
                $lightest = $i;
            }
        }

        $shards[$lightest][] = $item['path'];
        $shardWeights[$lightest] += $item['weight'];
    }

    foreach ($shards as $i => $shardFiles) {
        $shards[$i] = orderShardFilesForExecution($shardFiles, $repoRoot);
    }

    return $shards;
}

/**
 * @param  list<list<string>>  $shards
 */
function verifyDestructiveOrdering(array $shards, string $repoRoot): bool
{
    $ok = true;

    foreach ($shards as $index => $shardFiles) {
        $sawDestructive = false;
        foreach ($shardFiles as $path) {
            $destructive = isDestructiveDbTestFile($path, $repoRoot);
            if ($destructive) {
                $sawDestructive = true;

                continue;
            }

            if ($sawDestructive) {
                fwrite(STDERR, 'Destructive DB test ordering violation in shard '.($index + 1).": normal file after destructive: {$path}".PHP_EOL);
                $ok = false;
            }
        }
    }

    return $ok;
}

/**
 * @param  list<string>  $allFiles
 * @param  list<list<string>>  $shards
 * @return list<string>
 */
function findCrossShardHelperViolations(array $allFiles, array $shards, string $repoRoot): array
{
    $fileToShard = [];
    foreach ($shards as $shardIndex => $shardFiles) {
        foreach ($shardFiles as $path) {
            $fileToShard[$path] = $shardIndex + 1;
        }
    }

    $helpers = [];
    foreach ($allFiles as $path) {
        foreach (declaredNonPsr4Types($path, $repoRoot) as $declaration) {
            $helpers[$declaration['fqcn']] = $declaration;
        }
    }

    if ($helpers === []) {
        return [];
    }

    $contentCache = [];
    foreach ($allFiles as $path) {
        $contentCache[$path] = @file_get_contents($repoRoot.'/'.$path);
    }

    $violations = [];
    foreach ($allFiles as $consumerPath) {
        $content = $contentCache[$consumerPath];
        if ($content === false) {
            continue;
        }

        [$namespace, $uses] = parseNamespaceAndUses($content);

        foreach ($helpers as $helper) {
            if ($helper['file'] === $consumerPath) {
                continue;
            }

            if (! referencesType($content, $namespace, $uses, $helper['short'], $helper['fqcn'])) {
                continue;
            }

            $declaringShard = $fileToShard[$helper['file']] ?? null;
            $consumerShard = $fileToShard[$consumerPath] ?? null;

            if ($declaringShard === null || $consumerShard === null || $declaringShard === $consumerShard) {
                continue;
            }

            $violations[] = $consumerPath.' (shard '.$consumerShard.') uses '.$helper['fqcn'].' declared in '.$helper['file'].' (shard '.$declaringShard.')';
        }
    }

    return array_values(array_unique($violations));
}

/**
 * @param  list<list<string>>  $shards
 * @param  list<string>  $allFiles
 */
function verifyShards(array $shards, array $allFiles, string $repoRoot): bool
{
    $ok = true;

    $seen = [];
    foreach ($shards as $index => $shardFiles) {
        foreach ($shardFiles as $path) {
            if (isset($seen[$path])) {
                fwrite(STDERR, "Duplicate in shards: {$path}".PHP_EOL);
                $ok = false;
            }
            $seen[$path] = $index + 1;
        }
    }

    $missing = array_diff($allFiles, array_keys($seen));
    if ($missing !== []) {
        fwrite(STDERR, 'Missing from shards: '.implode(', ', $missing).PHP_EOL);
        $ok = false;
    }

    $extra = array_diff(array_keys($seen), $allFiles);
    if ($extra !== []) {
        fwrite(STDERR, 'Unknown files in shards: '.implode(', ', $extra).PHP_EOL);
        $ok = false;
    }

    if (! verifyDestructiveOrdering($shards, $repoRoot)) {
        $ok = false;
    }

    $violations = findCrossShardHelperViolations($allFiles, $shards, $repoRoot);
    if ($violations !== []) {
        foreach ($violations as $violation) {
            fwrite(STDERR, 'Cross-shard helper violation: '.$violation.PHP_EOL);
        }
        $ok = false;
    }

    return $ok;
}

/**
 * @param  list<list<string>>  $shards
 * @param  array<string, int>  $weights
 */
function printShardStats(array $shards, string $repoRoot, array $weights): void
{
    foreach ($shards as $index => $shardFiles) {
        $built = buildWeightedFiles($shardFiles, $repoRoot, $weights);
        $sum = 0;
        foreach ($built['weighted'] as $item) {
            $sum += $item['weight'];
        }

        echo 'shard '.($index + 1).': weight_sum='.$sum.' files='.count($shardFiles).PHP_EOL;
    }
}

$defaultRepoRoot = normalizePath(realpath(__DIR__.'/../..') ?: getcwd());
$repoRoot = $defaultRepoRoot;
$shardCount = null;
$index = null;
$verify = false;
$stats = false;

foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--verify') {
        $verify = true;

        continue;
    }

    if ($arg === '--stats') {
        $stats = true;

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

    if (str_starts_with($arg, '--repo-root=')) {
        $customRoot = substr($arg, strlen('--repo-root='));
        $resolved = realpath($customRoot);
        if ($resolved === false) {
            fwrite(STDERR, "Invalid --repo-root: {$customRoot}".PHP_EOL);
            exit(2);
        }
        $repoRoot = normalizePath($resolved);

        continue;
    }

    fwrite(STDERR, "Unknown argument: {$arg}".PHP_EOL);
    usage();

    exit(2);
}

if ($shardCount === null) {
    fwrite(STDERR, '--shards is required'.PHP_EOL);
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

if ($stats) {
    printShardStats($shards, $repoRoot, $weights);
}

if ($verify) {
    exit(verifyShards($shards, $allFiles, $repoRoot) ? 0 : 1);
}

if ($index === null) {
    if ($stats) {
        exit(0);
    }

    fwrite(STDERR, '--index is required unless --verify or --stats'.PHP_EOL);
    usage();

    exit(2);
}

if ($index < 1 || $index > $shardCount) {
    fwrite(STDERR, "--index must be between 1 and {$shardCount}".PHP_EOL);

    exit(2);
}

echo implode(' ', $shards[$index - 1]);

exit(0);
