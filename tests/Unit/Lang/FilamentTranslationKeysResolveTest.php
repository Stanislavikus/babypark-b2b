<?php

namespace Tests\Unit\Lang;

use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class FilamentTranslationKeysResolveTest extends TestCase
{
    /** @var list<string> */
    private array $literalKeys = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->literalKeys = $this->collectLiteralFilamentTranslationKeys();
    }

    #[Test]
    public function literal_filament_translation_keys_resolve_for_supported_locales(): void
    {
        $missing = [];

        foreach ($this->literalKeys as $key) {
            foreach (['uk', 'ru', 'en'] as $locale) {
                app()->setLocale($locale);

                $translated = __($key);

                if ($translated === $key) {
                    $missing[] = $locale.':'.$key;
                }
            }
        }

        $this->assertSame([], $missing, "Missing filament translations:\n".implode("\n", $missing));
    }

    /** @return list<string> */
    private function collectLiteralFilamentTranslationKeys(): array
    {
        $pattern = "/(?:__|@lang|trans(?:_choice)?)\\(\\s*['\"](filament-(?:forms|tables|panels|support|actions|schemas|notifications|infolists|widgets)::[^'\"]+)['\"]/";
        $keys = [];

        foreach ([
            base_path('resources/views/vendor'),
            base_path('resources/views'),
            base_path('app'),
        ] as $root) {
            if (! is_dir($root)) {
                continue;
            }

            foreach (File::allFiles($root) as $file) {
                if (! in_array($file->getExtension(), ['php', 'blade.php'], true)) {
                    continue;
                }

                $contents = file_get_contents($file->getPathname());
                if ($contents === false) {
                    continue;
                }

                if (preg_match_all($pattern, $contents, $matches) === false) {
                    continue;
                }

                foreach ($matches[1] as $key) {
                    if ($this->shouldSkipKey($key)) {
                        continue;
                    }

                    $keys[$key] = true;
                }
            }
        }

        return array_keys($keys);
    }

    private function shouldSkipKey(string $key): bool
    {
        if (str_contains($key, '$')) {
            return true;
        }

        if (str_contains($key, '{')) {
            return true;
        }

        if (str_ends_with($key, '.')) {
            return true;
        }

        return false;
    }
}
