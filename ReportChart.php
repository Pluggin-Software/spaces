<?php
declare(strict_types=1);

namespace estuaries_modules\Spaces;

/**
 * The Reports PDF's charts (1.0.0, moved from Desk Reservations 1.15.0,
 * unchanged): plain bar charts as PNG, drawn with GD. The PDF renderer
 * runs no JavaScript and turns SVG into its alt text, so the page's
 * ECharts cannot be used there; the numbers are the same.
 */
final class ReportChart
{
    /** Never a request handler. */
    public const REQUEST_METHODS = [];

    /** @param list<array{name: string, values: list<int|float>, color: array{0:int,1:int,2:int}}> $series */
    public function bars(array $labels, array $series, int $w = 640, int $h = 240, bool $horizontal = false): string
    {
        $img   = imagecreatetruecolor($w, $h);
        $white = imagecolorallocate($img, 255, 255, 255);
        $ink   = imagecolorallocate($img, 18, 49, 59);
        $grid  = imagecolorallocate($img, 213, 227, 231);
        imagefilledrectangle($img, 0, 0, $w - 1, $h - 1, $white);

        $n      = count($labels);
        $totals = [];
        for ($i = 0; $i < $n; $i++) {
            $totals[$i] = array_sum(array_map(static fn ($s) => (float) ($s['values'][$i] ?? 0), $series));
        }
        $max = max([1.0, ...array_values($totals)]);

        $legend_h = count($series) > 1 ? 16 : 0;
        $left = $horizontal ? 70 : 34;
        $top = 8 + $legend_h;
        $right = $w - 10;
        $bottom = $h - ($horizontal ? 10 : 22);

        // legend
        $x = $left;
        foreach (count($series) > 1 ? $series : [] as $s) {
            $c = imagecolorallocate($img, ...$s['color']);
            imagefilledrectangle($img, $x, 6, $x + 10, 14, $c);
            imagestring($img, 2, $x + 14, 3, $s['name'], $ink);
            $x += 24 + 6 * strlen($s['name']);
        }

        imageline($img, $left, $top, $left, $bottom, $grid);
        imageline($img, $left, $bottom, $right, $bottom, $grid);

        if ($n > 0) {
            $band = ($horizontal ? $bottom - $top : $right - $left) / $n;
            $bar  = max(2, (int) ($band * 0.6));
            for ($i = 0; $i < $n; $i++) {
                $offset = 0.0;
                $start  = (int) (($horizontal ? $top : $left) + $band * $i + ($band - $bar) / 2);
                foreach ($series as $s) {
                    $v = (float) ($s['values'][$i] ?? 0);
                    if ($v <= 0) {
                        continue;
                    }
                    $c = imagecolorallocate($img, ...$s['color']);
                    if ($horizontal) {
                        $len = ($right - $left) * $v / $max;
                        imagefilledrectangle($img, (int) ($left + $offset), $start, (int) ($left + $offset + $len), $start + $bar, $c);
                    } else {
                        $len = ($bottom - $top) * $v / $max;
                        imagefilledrectangle($img, $start, (int) ($bottom - $offset - $len), $start + $bar, (int) ($bottom - $offset), $c);
                    }
                    $offset += $len;
                }
                $total = $totals[$i] == (int) $totals[$i] ? (string) (int) $totals[$i] : number_format($totals[$i], 1);
                if ($horizontal) {
                    imagestring($img, 2, 4, $start + (int) ($bar / 2) - 6, substr((string) $labels[$i], 0, 10), $ink);
                    imagestring($img, 2, (int) min($right - 30, $left + $offset + 4), $start + (int) ($bar / 2) - 6, $total, $ink);
                } else {
                    imagestring($img, 2, $start, $bottom + 4, substr((string) $labels[$i], 0, 8), $ink);
                    imagestring($img, 2, $start, (int) max($top, $bottom - $offset - 14), $total, $ink);
                }
            }
        }

        ob_start();
        imagepng($img);
        imagedestroy($img);

        return (string) ob_get_clean();
    }
}
