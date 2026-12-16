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

    #[Test]
    public function configurable_first_create_chain_shows_product_photo_and_stock_lines(): void
    {
        app()->setLocale('uk');

        $lines = $this->presenter->presentGuidanceLines(SyncLiveOutcome::Partial, $this->bp00030FirstCreateFindings(
            secondChildLinkApplied: AdobeProductAppliedStateKnowledge::KnownApplied->value,
        ));

        $joined = implode("\n", $lines);
        $this->assertStringContainsString('Товар: створено або оновлено', $joined);
        $this->assertStringContainsString('Фото:', $joined);
        $this->assertStringNotContainsString('stock_write_verified', $joined);
        $this->assertStringContainsString('Залишок:', $joined);
    }

    #[Test]
    public function configurable_chain_with_failed_child_link_does_not_show_product_applied(): void
    {
        app()->setLocale('uk');

        $lines = $this->presenter->presentGuidanceLines(SyncLiveOutcome::Partial, $this->bp00030FirstCreateFindings(
            secondChildLinkApplied: AdobeProductAppliedStateKnowledge::KnownNotApplied->value,
        ));

        $joined = implode("\n", $lines);
        $this->assertStringNotContainsString('Товар: створено або оновлено', $joined);
        $this->assertStringContainsString('Товар: не передано', $joined);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function bp00030FirstCreateFindings(string $secondChildLinkApplied): array
    {
        $knownApplied = AdobeProductAppliedStateKnowledge::KnownApplied->value;

        return [
            $this->commandEvidence('adobe_create_post_reconciled', $knownApplied),
            $this->commandEvidence('adobe_create_post_reconciled', $knownApplied),
            $this->commandEvidence('configurable_parent_create_post_reconciled', $knownApplied),
            $this->commandEvidence('configurable_option_post_reconciled_pre_link', $knownApplied),
            $this->commandEvidence('configurable_child_link_reconciled', $knownApplied),
            $this->commandEvidence('configurable_child_link_reconciled', $secondChildLinkApplied),
            $this->commandEvidence('configurable_option_put_reconciled', $knownApplied),
            $this->commandEvidence('configurable_parent_bootstrap_normalized', $knownApplied),
            $this->commandEvidence('stock_write_verified', $knownApplied),
            [
                'code' => 'media_evidence',
                'subject' => '0',
                'context' => [
                    'reason_code' => 'malformed_image_collection',
                    'applied_state_knowledge' => AdobeProductAppliedStateKnowledge::KnownNotApplied->value,
                ],
            ],
        ];
    }

    #[Test]
    public function ambiguous_outcome_with_findings_leads_with_do_not_retry_guidance(): void
    {
        app()->setLocale('uk');

        $lines = $this->presenter->presentGuidanceLines(SyncLiveOutcome::Ambiguous, [
            $this->commandEvidence('adobe_create_post_reconciled', AdobeProductAppliedStateKnowledge::UnknownOrAmbiguous->value),
        ]);

        $this->assertNotEmpty($lines);
        $this->assertSame(__('sync_live.guidance.ambiguous'), $lines[0]);
    }

    #[Test]
    public function ambiguous_outcome_without_findings_leads_with_do_not_retry_guidance(): void
    {
        app()->setLocale('uk');

        $lines = $this->presenter->presentGuidanceLines(SyncLiveOutcome::Ambiguous, []);

        $this->assertSame([__('sync_live.guidance.ambiguous')], $lines);
    }

    /**
     * @return array<string, mixed>
     */
    private function commandEvidence(string $reason, string $applied): array
    {
        return [
            'code' => 'command_evidence',
            'context' => [
                'reason_code' => $reason,
                'applied_state_knowledge' => $applied,
            ],
        ];
    }
}
