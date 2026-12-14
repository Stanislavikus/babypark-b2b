<?php

namespace Tests\Unit\Encoding;

use Illuminate\Support\Facades\Blade;
use PHPUnit\Framework\Attributes\Test;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RegexIterator;
use Tests\TestCase;

class BladeComponentTagsCompileTest extends TestCase
{
    /**
     * @return list<string>
     */
    private function syncWorkbenchBladePaths(): array
    {
        $root = resource_path('views/filament/pages/sync');

        if (! is_dir($root)) {
            return [];
        }

        $paths = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
        );
        $regex = new RegexIterator($iterator, '/^.+\.blade\.php$/i', RegexIterator::GET_MATCH);

        foreach ($regex as $match) {
            $paths[] = $match[0];
        }

        sort($paths);

        return $paths;
    }

    #[Test]
    public function filament_sync_blade_views_compile_without_raw_component_tags(): void
    {
        $paths = $this->syncWorkbenchBladePaths();
        $this->assertNotEmpty($paths, 'Expected at least one Blade view under resources/views/filament/pages/sync');

        $failures = [];

        foreach ($paths as $path) {
            $contents = file_get_contents($path);

            if ($contents === false) {
                $failures[] = $path.' (unreadable)';

                continue;
            }

            if ($contents !== '' && ! str_ends_with($contents, "\n")) {
                $failures[] = $path.' (missing trailing newline)';
            }

            if (preg_match('/<x-[^>]*@(if|foreach|php|unless|empty|isset|for|while|switch)\b/s', $contents) === 1) {
                $failures[] = $path.' (conditional directive inside <x-component> tag)';

                continue;
            }

            try {
                $compiled = Blade::compileString($contents);
            } catch (\Throwable $exception) {
                $failures[] = $path.' (compile exception: '.$exception->getMessage().')';

                continue;
            }

            if (str_contains($compiled, '<x-')) {
                $failures[] = $path.' (raw <x- component tag remains after compile)';
            }
        }

        $this->assertSame([], $failures, "Blade compile failures:\n".implode("\n", $failures));
    }

    #[Test]
    public function component_tag_guard_detects_conditional_directives_inside_opening_tag(): void
    {
        $broken = <<<'BLADE'
<x-filament::button
  :disabled="true"
  @if (true) aria-disabled="true" @endif
  data-testid="x"
>
BLADE;

        $this->assertSame(1, preg_match(
            '/<x-[^>]*@(if|foreach|php|unless|empty|isset|for|while|switch)\b/s',
            $broken,
        ));
    }

    #[Test]
    public function manage_adobe_products_channel_compiled_template_passes_php_lint(): void
    {
        $path = resource_path('views/filament/pages/sync/manage-adobe-products-channel.blade.php');
        $contents = file_get_contents($path);
        $this->assertNotFalse($contents);
        $this->assertTrue(str_ends_with($contents, "\n"), 'manage-adobe-products-channel.blade.php must end with a newline');

        $compiled = Blade::compileString($contents);
        $this->assertStringNotContainsString('<x-', $compiled);

        $tmp = tempnam(sys_get_temp_dir(), 'blade_channel_');
        file_put_contents($tmp, $compiled);
        $lintOutput = [];
        $lintCode = 0;
        exec('php -l '.escapeshellarg($tmp).' 2>&1', $lintOutput, $lintCode);
        @unlink($tmp);

        $this->assertSame(0, $lintCode, implode(' ', $lintOutput));
    }
}
