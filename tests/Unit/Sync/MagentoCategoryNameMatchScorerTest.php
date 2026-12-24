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
    public function the_same_parent_does_not_make_different_categories_a_match(): void
    {
        $this->assertFalse($this->scorer->isGreenMatch('Seats', 'Car', 'Mats', 'Car'));
        $this->assertLessThan(0.85, $this->scorer->score('Seats', 'Car', 'Other', 'Car'));
    }

    #[Test]
    public function the_same_parent_supports_almost_equal_names(): void
    {
        $this->assertGreaterThan(
            $this->scorer->score('Car seats', null, 'Car seat', null),
            $this->scorer->score('Car seats', 'Travel', 'Car seat', 'Travel'),
        );
    }

    #[Test]
    public function unrelated_names_stay_below_threshold(): void
    {
        $this->assertFalse($this->scorer->isGreenMatch('Shoes', null, 'Strollers', null));
    }
}
