<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\TestCase;

class NoNulBytesInSourceFilesTest extends TestCase
{
    /** @var list<string> */
    private const DIRECTORIES = [
        'app',
        'resources/views',
        'lang',
        'tests',
    ];

    #[Test]
    public function source_files_do_not_contain_nul_bytes(): void
    {
        $violations = [];

        foreach (self::DIRECTORIES as $directory) {
            $root = base_path($directory);

            if (! is_dir($root)) {
                continue;
            }

            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS),
            );

            /** @var \SplFileInfo $file */
            foreach ($iterator as $file) {
                if (! $file->isFile()) {
                    continue;
                }

                $path = $file->getPathname();

                if (! $this->shouldScan($path)) {
                    continue;
                }

                $contents = file_get_contents($path);

                if ($contents === false) {
                    continue;
                }

                if (str_contains($contents, "\0")) {
                    $violations[] = str_replace('\\', '/', substr($path, strlen(base_path()) + 1));
                }
            }
        }

        $this->assertSame(
            [],
            $violations,
            "Files must be UTF-8 (or ASCII) text without NUL bytes:\n".implode("\n", $violations),
        );
    }

    private function shouldScan(string $path): bool
    {
        $lower = strtolower($path);

        return str_ends_with($lower, '.blade.php')
            || str_ends_with($lower, '.php')
            || str_ends_with($lower, '.json')
            || str_ends_with($lower, '.md')
            || str_ends_with($lower, '.mjs');
    }
}
