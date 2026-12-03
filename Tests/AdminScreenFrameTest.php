<?php
declare(strict_types=1);

namespace estuaries_modules\Spaces\Tests;

use estuaries_modules\Spaces\Spaces;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/**
 * The Manage screen's frame (moved from Desk Reservations' own
 * Tests/AdminScreenFrameTest.php, task 2 of the build plan): a back link to
 * the booking page instead of a cyan "<< Back" button, and the intro (plus
 * any extra block) placed right after SimpleCRUD's own heading, on the list
 * only, so the page keeps one h1 and a form keeps its own heading.
 *
 * `es_dr_` renamed to `es_sp_` throughout, pointed at rout_manage's own
 * links['index'] ("/apps/spaces").
 */
final class AdminScreenFrameTest extends TestCase
{
    private function frame(string $crud, string $intro = 'What this list is.', string $extra = ''): string
    {
        $module = (new ReflectionClass(Spaces::class))->newInstanceWithoutConstructor();
        $module->links = ['index' => '/apps/spaces'];

        return (new ReflectionMethod($module, 'admin_screen'))->invoke($module, $crud, $intro, $extra);
    }

    public function testTheListGetsItsIntroAndExtraRightAfterItsHeading(): void
    {
        $html = $this->frame(
            '<div class="Spaces-css es_list sc-list"><h1>Spaces</h1><div class="sc-list-search"></div></div>',
            'Every desk and room people can book.',
            '<div class="es_sp_generator">gen</div>'
        );

        $this->assertStringContainsString(
            '<h1>Spaces</h1><p class="es_sp_intro">Every desk and room people can book.</p><div class="es_sp_generator">gen</div><div class="sc-list-search">',
            $html
        );
        $this->assertSame(1, substr_count($html, '<h1'), 'one heading on the page');
    }

    public function testTheBackLinkGoesToTheBookingPageNotACyanButton(): void
    {
        $html = $this->frame('<div class="sc-list"><h1>Spaces</h1></div>');

        $this->assertStringContainsString('class="es_sp_backlink" href="/apps/spaces"', $html);
        $this->assertStringNotContainsString('btn-info', $html);
        $this->assertStringContainsString('es_sp_admin_page', $html, 'the scope the styles hang on');
    }

    public function testAFormKeepsItsOwnHeadingAndGetsNoIntro(): void
    {
        $form = '<form><h1>Spaces - Edit space</h1></form>';

        $html = $this->frame($form, 'Intro.', '<div class="es_sp_generator">gen</div>');

        $this->assertStringContainsString($form, $html);
        $this->assertStringNotContainsString('es_sp_intro', $html);
        $this->assertStringNotContainsString('es_sp_generator', $html);
    }

    public function testTheIntroIsEscaped(): void
    {
        $html = $this->frame('<div class="sc-list"><h1>Spaces</h1></div>', 'A desk\'s <owner>');

        $this->assertStringContainsString('A desk&#039;s &lt;owner&gt;', $html);
    }
}
