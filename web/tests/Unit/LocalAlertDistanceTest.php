<?php

namespace Tests\Unit;

use App\Services\LocalAlerts;
use PHPUnit\Framework\TestCase;

class LocalAlertDistanceTest extends TestCase
{
    private function point(float $metres): float
    {
        return 5.95 + rad2deg($metres / 6371008.8);
    }

    public function test_same_point_and_one_kilometre_inside(): void
    {
        $this->assertTrue(LocalAlerts::inside(5.95, 80.54, 5.95, 80.54, 1));
        $this->assertTrue(LocalAlerts::inside(5.95, 80.54, $this->point(1000), 80.54, 2000));
    }

    public function test_boundary_is_inclusive_and_a_centimetre_beyond_is_outside(): void
    {
        $this->assertTrue(LocalAlerts::inside(5.95, 80.54, $this->point(2000), 80.54, 2000));
        $this->assertFalse(LocalAlerts::inside(5.95, 80.54, $this->point(2000.01), 80.54, 2000));
    }

    public function test_three_kilometres_and_diagonal_outside(): void
    {
        $this->assertFalse(LocalAlerts::inside(5.95, 80.54, $this->point(3000), 80.54, 2000));
        $this->assertFalse(LocalAlerts::inside(5.95, 80.54, $this->point(1600), 80.555, 2000));
    }

    public function test_longitude_wrap_and_high_latitudes(): void
    {
        $this->assertTrue(LocalAlerts::inside(0, 179.999, 0, -179.999, 250));
        $this->assertTrue(LocalAlerts::inside(89.999, 0, 89.999, 180, 250));
        $this->assertFalse(LocalAlerts::inside(0, 0, 0, 180, 100000));
    }
}