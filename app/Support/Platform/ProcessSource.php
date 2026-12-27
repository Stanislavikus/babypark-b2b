<?php

namespace App\Support\Platform;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use ReflectionClass;

/**
 * The code of one process as it lies on this server, to be read and never changed.
 * The files follow from the classes of the process, a path never comes from the browser.
 */
final readonly class ProcessSource
{
    /** @param  list<string>  $files  absolute paths, the main one first */
    private function __construct(private array $files) {}

    /** @param  class-string  ...$classes  every class of the same folder belongs to the process, a screen stands for itself */
    public static function of(string $screen, string ...$classes): self
    {
        $files = [(new ReflectionClass($screen))->getFileName()];

        foreach ($classes as $class) {
            $own = (new ReflectionClass($class))->getFileName();
            array_push($files, $own, ...glob(dirname($own).'/*.php'));
        }

        return new self(array_values(array_unique($files)));
    }

    /** @return list<array{path: string, purpose: string, lines: int, code: string, url: ?string}> */
    public function files(): array
    {
        $release = self::release();

        return array_map(static function (string $file) use ($release): array {
            $code = File::get($file);
            $path = str_replace('\\', '/', substr($file, strlen(base_path()) + 1));

            return [
                'path' => $path,
                'purpose' => self::purpose($code),
                'lines' => substr_count(rtrim($code), "\n") + 1,
                'code' => $code,
                'url' => $release === null ? null : config('app.source_url').'/blob/'.$release['commit'].'/'.$path,
            ];
        }, $this->files);
    }

    /** @return ?array{commit: string, at: Carbon} the version put on this server, null on a computer of a developer */
    public static function release(): ?array
    {
        $file = public_path('build/.release-sha');
        $commit = is_file($file) ? trim(File::get($file)) : '';

        return preg_match('/^[0-9a-f]{40}$/', $commit) === 1
            ? ['commit' => $commit, 'at' => Carbon::createFromTimestamp(filemtime($file), config('app.timezone'))]
            : null;
    }

    /** First sentence of the comment above the class. */
    private static function purpose(string $code): string
    {
        if (preg_match('~/\*\*((?:(?!\*/).)*)\*/\s*(?:final |abstract |readonly )*(?:class|interface|trait|enum) ~s', $code, $match) !== 1) {
            return '';
        }

        $text = trim(preg_replace('/\s+/', ' ', preg_replace('/^\s*\* ?/m', '', $match[1])));

        return preg_match('/^.+?[.!?](?= [A-Z]|$)/', $text, $sentence) === 1 ? $sentence[0] : $text;
    }
}
