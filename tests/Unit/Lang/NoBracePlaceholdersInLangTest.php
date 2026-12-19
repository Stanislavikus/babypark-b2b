<?php

namespace Tests\Unit\Lang;

use Illuminate\Support\Arr;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class NoBracePlaceholdersInLangTest extends TestCase
{
    /** @var array<string, string> */
    private const EXCEPTIONS = [];

    #[Test]
    public function lang_files_do_not_use_brace_word_placeholders(): void
    {
        $pattern = '/\{[A-Za-z_]+\}/';
        $violations = [];

        foreach (glob(base_path('lang/*.json')) ?: [] as $jsonPath) {
            $contents = file_get_contents($jsonPath);
            $this->assertNotFalse($contents);

            $decoded = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
            $this->assertIsArray($decoded);

            foreach ($decoded as $key => $value) {
                if (! is_string($value)) {
                    continue;
                }

                if ($this->isException($jsonPath, (string) $key)) {
                    continue;
                }

                if (preg_match($pattern, $value) === 1 && ! $this->isPluralizationBraceSyntax($value)) {
                    $violations[] = basename($jsonPath).':'.$key.' => '.$value;
                }
            }
        }

        foreach (glob(base_path('lang/**/*.php')) ?: [] as $phpPath) {
            if (str_contains($phpPath, DIRECTORY_SEPARATOR.'vendor'.DIRECTORY_SEPARATOR)) {
                continue;
            }

            $lines = Arr::dot(require $phpPath);
            foreach ($lines as $relativeKey => $value) {
                if (! is_string($value)) {
                    continue;
                }

                if ($this->isException($phpPath, $relativeKey)) {
                    continue;
                }

                if (preg_match($pattern, $value) === 1 && ! $this->isPluralizationBraceSyntax($value)) {
                    $violations[] = str_replace(base_path().DIRECTORY_SEPARATOR, '', $phpPath).':'.$relativeKey.' => '.$value;
                }
            }
        }

        $this->assertSame([], $violations, "Brace placeholders found:\n".implode("\n", $violations));
    }

    private function isException(string $path, string $key): bool
    {
        $compound = str_replace(base_path().DIRECTORY_SEPARATOR, '', $path).':'.$key;

        return array_key_exists($compound, self::EXCEPTIONS);
    }

    private function isPluralizationBraceSyntax(string $value): bool
    {
        return preg_match('/\{\d+(?:,\d+|\*)\}/', $value) === 1;
    }
}
