<?php
declare(strict_types=1);

namespace estuaries_modules\Spaces\Tests;

use estuaries_modules\Spaces\ReportChart;
use PHPUnit\Framework\TestCase;

/** The PDF's charts (1.0.0, moved from Desk Reservations 1.15.0, unchanged): PNGs drawn with GD, since the PDF runs no JavaScript and drops SVG. */
final class ReportChartTest extends TestCase
{
    public function testABarChartIsAPng(): void
    {
        $png = (new ReportChart())->bars(['Mon', 'Tue'], [['name' => 'Desks', 'values' => [3, 5.5], 'color' => [26, 96, 122]]]);

        self::assertStringStartsWith("\x89PNG\r\n\x1a\n", $png);
        self::assertSame([640, 240], array_slice(getimagesizefromstring($png), 0, 2));
    }

    public function testStackedHorizontalAndEmptyChartsDrawToo(): void
    {
        $c = new ReportChart();
        $stacked = $c->bars(['Jan', 'Feb'], [
            ['name' => 'In', 'values' => [10, 12], 'color' => [26, 96, 122]],
            ['name' => 'Off-site', 'values' => [2, 0], 'color' => [201, 154, 0]],
        ], 500, 200);
        $flat  = $c->bars(['0101-A'], [['name' => 'Share', 'values' => [75], 'color' => [8, 67, 89]]], 500, 200, true);
        $empty = $c->bars([], [['name' => 'None', 'values' => [], 'color' => [0, 0, 0]]], 300, 120);

        foreach ([$stacked, $flat, $empty] as $png) {
            self::assertStringStartsWith("\x89PNG", $png);
        }
    }
}
