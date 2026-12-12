<?php

namespace Tests\Unit\Sync;

use App\Services\Sync\MagentoCategoryNameMatchScorer;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class MagentoCategoryNameMatchScorerTest extends TestCase
{
    private MagentoCategoryNameMatchScorer $scorer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->scorer = app(MagentoCategoryNameMatchScorer::class);
    }

    #[Test]
    public function identical_normalized_names_are_green(): void
    {
        $this->assertTrue($this->scorer->isGreenMatch('Візочки', null, 'візочки', null));
    }

    #[Test]
    public function parent_segment_can_make_match_green(): void
    {
        $score = $this->scorer->score('Seats', 'Car', 'Other', 'Car');

        $this->assertGreaterThanOrEqual(0.85, $score);
    }

    #[Test]
    public function unrelated_names_stay_below_threshold(): void
    {
        $this->assertFalse($this->scorer->isGreenMatch('Shoes', null, 'Strollers', null));
    }
}
