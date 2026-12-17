<?php

namespace Tests\Unit\Console;

use App\Console\Commands\RepairDoubleEncodedProductImagesCommand;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class RepairDoubleEncodedProductImagesDecodeTest extends TestCase
{
    #[Test]
    public function decode_accepts_outer_json_string_containing_list_json(): void
    {
        $raw = json_encode(json_encode(['https://a/1.jpg', 'https://a/2.jpg'], JSON_THROW_ON_ERROR), JSON_THROW_ON_ERROR);

        $this->assertSame(['https://a/1.jpg', 'https://a/2.jpg'], $this->decode($raw));
    }

    #[Test]
    public function decode_rejects_native_array_and_single_level_array_json(): void
    {
        $this->assertNull($this->decode(['https://a/1.jpg']));
        $this->assertNull($this->decode(json_encode(['https://a/1.jpg'], JSON_THROW_ON_ERROR)));
    }

    #[Test]
    public function decode_rejects_garbage_and_empty_list_entries(): void
    {
        $this->assertNull($this->decode(null));
        $this->assertNull($this->decode(json_encode(json_encode('not-an-array', JSON_THROW_ON_ERROR), JSON_THROW_ON_ERROR)));
        $this->assertNull($this->decode(json_encode(json_encode([''], JSON_THROW_ON_ERROR), JSON_THROW_ON_ERROR)));
    }

    /**
     * @return list<string>|null
     */
    private function decode(mixed $raw): ?array
    {
        $command = new RepairDoubleEncodedProductImagesCommand;
        $method = new \ReflectionMethod($command, 'decodeRepairableArray');
        $method->setAccessible(true);

        /** @var list<string>|null $decoded */
        $decoded = $method->invoke($command, $raw);

        return $decoded;
    }
}
