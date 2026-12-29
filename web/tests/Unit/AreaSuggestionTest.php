<?php

namespace Tests\Unit;

use App\Services\VerificationRouting;
use Tests\TestCase;

class AreaSuggestionTest extends TestCase
{
    public function test_category_and_confirmed_severity_select_the_suggestion(): void
    {
        config(['affected_areas' => [
            'Flood' => ['High' => 900, 'Low' => 300],
            'Fire' => ['High' => 450],
        ]]);
        $this->assertSame(900, VerificationRouting::suggestion('Flood', 'High'));
        $this->assertSame(300, VerificationRouting::suggestion('Flood', 'Low'));
        $this->assertSame(450, VerificationRouting::suggestion('Fire', 'High'));
    }

    public function test_no_estimate_is_invented_for_missing_or_invalid_values(): void
    {
        foreach ([null, 0, -20, 100001, '500', 3.14, true] as $invalid) {
            config(['affected_areas.Flood.High' => $invalid]);
            $this->assertNull(VerificationRouting::suggestion('Flood', 'High'));
        }
        $this->assertNull(VerificationRouting::suggestion('No such category', 'High'));
        $this->assertNull(VerificationRouting::suggestion('Flood', 'Unknown'));
    }

    public function test_inclusive_bounds_match_officer_validation(): void
    {
        foreach ([1, 100000] as $n) {
            config(['affected_areas.Flood.High' => $n]);
            $this->assertSame($n, VerificationRouting::suggestion('Flood', 'High'));
        }
    }
}
