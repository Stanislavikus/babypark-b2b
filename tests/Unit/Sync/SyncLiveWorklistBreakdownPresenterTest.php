<?php

namespace Tests\Unit\Sync;

use App\Enums\SyncLiveOutcome;
use App\Services\Sync\SyncLiveWorklistBreakdownPresenter;
use App\Support\Connectors\AdobePaaS\Command\AdobeProductAppliedStateKnowledge;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class SyncLiveWorklistBreakdownPresenterTest extends TestCase
{
    private SyncLiveWorklistBreakdownPresenter $presenter;

    protected function setUp(): void
    {
        parent::setUp();

        $this->presenter = new SyncLiveWorklistBreakdownPresenter;
    }

    #[Test]
    public function breakdown_shows_product_photo_and_unknown_reason_without_raw_codes(): void
    {
        app()->setLocale('uk');

        $lines = $this->presenter->presentGuidanceLines(SyncLiveOutcome::Partial, [
            [
                'code' => 'command_evidence',
                'subject' => 'SECRET-SKU',
                'context' => [
                    'reason_code' => 'adobe_create_post_reconciled',
                ],
            ],
            [
                'code' => 'media_evidence',
                'subject' => '0',
                'context' => [
                    'reason_code' => 'malformed_image_collection',
                    'applied_state_knowledge' => AdobeProductAppliedStateKnowledge::KnownNotApplied->value,
                ],
            ],
            [
                'code' => 'category_mapping_missing',
                'subject' => '1',
                'context' => [],
            ],
        ]);

        $this->assertNotEmpty($lines);
        $joined = implode("\n", $lines);
        $this->assertStringNotContainsString('malformed_image_collection', $joined);
        $this->assertStringNotContainsString('SECRET-SKU', $joined);
        $this->assertStringContainsString('Товар:', $joined);
        $this->assertStringContainsString('Фото:', $joined);
        $this->assertStringContainsString('Категорія:', $joined);
    }

    #[Test]
    public function unknown_reason_uses_neutral_copy(): void
    {
        app()->setLocale('uk');

        $lines = $this->presenter->presentGuidanceLines(SyncLiveOutcome::NotApplied, [
            [
                'code' => 'command_evidence',
                'context' => ['reason_code' => 'totally_new_internal_reason'],
            ],
        ]);

        $this->assertNotEmpty($lines);
        $this->assertStringContainsString('Деталі у звіті', implode("\n", $lines));
    }
}
