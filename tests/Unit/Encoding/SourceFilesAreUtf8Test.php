<?php

namespace Tests\Unit\Encoding;

use PHPUnit\Framework\Attributes\Test;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RegexIterator;
use Tests\TestCase;

class SourceFilesAreUtf8Test extends TestCase
{
    /**
     * @return list<string>
     */
    private function sourceRoots(): array
    {
        return [
            base_path('app'),
            base_path('resources'),
            base_path('lang'),
            base_path('tests'),
            base_path('database'),
        ];
    }

    /**
     * @return list<string>
     */
    private function allowedExtensions(): array
    {
        return ['php', 'blade.php', 'json', 'js', 'mjs', 'css', 'md', 'yml'];
    }

    /**
     * @return list<string>
     */
    private function collectSourceFiles(): array
    {
        $extensions = $this->allowedExtensions();
        $files = [];

        foreach ($this->sourceRoots() as $root) {
            if (! is_dir($root)) {
                continue;
            }

            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            );
            $regex = new RegexIterator($iterator, '/^.+$/i', RegexIterator::GET_MATCH);

            foreach ($regex as $match) {
                $path = $match[0];

                if (! is_file($path)) {
                    continue;
                }

                $basename = basename($path);

                if (str_starts_with($basename, '.')) {
                    continue;
                }

                if (str_ends_with($basename, '.blade.php')) {
                    $files[] = $path;

                    continue;
                }

                $extension = pathinfo($path, PATHINFO_EXTENSION);

                if (in_array($extension, $extensions, true)) {
                    $files[] = $path;
                }
            }
        }

        sort($files);

        return $files;
    }

    #[Test]
    public function source_files_do_not_contain_nul_bytes_or_utf16_bom(): void
    {
        $invalid = [];

        foreach ($this->collectSourceFiles() as $path) {
            $handle = fopen($path, 'rb');

            if ($handle === false) {
                $invalid[] = $path.' (unreadable)';

                continue;
            }

            $firstBytes = fread($handle, 3);
            fclose($handle);

            if ($firstBytes === false || $firstBytes === '') {
                continue;
            }

            if (str_contains($firstBytes, "\0")) {
                $invalid[] = $path.' (NUL byte)';

                continue;
            }

            $prefix = substr($firstBytes, 0, 2);

            if ($prefix === "\xFF\xFE" || $prefix === "\xFE\xFF") {
                $invalid[] = $path.' (UTF-16 BOM)';

                continue;
            }

            $contents = @file_get_contents($path);

            if ($contents === false) {
                continue;
            }

            if (str_contains($contents, "\0")) {
                $invalid[] = $path.' (NUL byte)';
            }
        }

        $this->assertSame(
            [],
            $invalid,
            "Non-UTF-8 source files detected:\n".implode("\n", $invalid),
        );
    }
}
