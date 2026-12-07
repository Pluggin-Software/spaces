<?php
declare(strict_types=1);

namespace estuaries_modules\Spaces\Tests;

use PHPUnit\Framework\TestCase;

/**
 * The Spaces dashboard tile wears the Dashboard's shared frame (Dashboard
 * 2.5.0): its template opens with the shared header inside a .dw-body.
 * Core's tests/Unit/Dashboard/WidgetFrameTest holds the release's own
 * widgets to the same rule; this is Spaces' row of it, kept with the
 * module (moved from Desk Reservations' own Tests/WidgetFrameTest.php,
 * Task 11 of the build plan).
 */
final class WidgetFrameTest extends TestCase
{
    public function testTheWidgetOpensWithTheSharedHeaderInsideItsBody(): void
    {
        $twig = (string) file_get_contents(dirname(__DIR__) . '/assets/templates/widget.twig');

        $this->assertMatchesRegularExpression('/class="[^"]*\bdw-body\b/', $twig, 'no .dw-body');
        $this->assertStringContainsString('<header class="dw-head">', $twig, 'no shared header');
        $this->assertMatchesRegularExpression('/<h2 class="dw-title">/', $twig, 'no .dw-title');
        $this->assertStringContainsString('class="dw-icon" aria-hidden="true"', $twig, 'no icon chip');
        //one action style: no Bootstrap button in a header
        if (preg_match('/<header class="dw-head">(.*?)<\/header>/s', $twig, $m)) {
            $this->assertDoesNotMatchRegularExpression('/\bbtn\b/', $m[1], 'a header action is a .dw-action, not a .btn');
        }
    }

    /**
     * The dashboard loads widget.css alone, so a class the widget uses to
     * hide text must be hidden there too: without it the full date showed
     * beside the short one ("Mon Dec 8Monday, December 8"; Kevin, 12-07).
     */
    public function testTheWidgetHidesItsScreenReaderTextWithItsOwnStylesheet(): void
    {
        $twig = (string) file_get_contents(dirname(__DIR__) . '/assets/templates/widget.twig');
        $css  = (string) file_get_contents(dirname(__DIR__) . '/assets/css/widget.css');

        $this->assertStringContainsString('class="es_sp_sr"', $twig);
        $this->assertMatchesRegularExpression('/\.es_sp_sr\s*\{[^}]*clip:\s*rect\(0,\s*0,\s*0,\s*0\)/', $css, 'widget.css does not hide .es_sp_sr');
    }
}
