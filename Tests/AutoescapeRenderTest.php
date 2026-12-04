<?php
declare(strict_types=1);

namespace estuaries_modules\Spaces\Tests;

use estuaries\Templater;
use PHPUnit\Framework\TestCase;

/**
 * The week grid renders with Twig autoescape on and still prints the markup
 * PHP built, moved from Desk Reservations' own Tests/AutoescapeRenderTest
 * .php, core's AutoescapedTemplatesRenderTest kept with the module. A desk
 * name arrives already escaped from Concerns\Desks::desk_row() and is
 * printed |raw, so it must survive intact and not be escaped a second time;
 * a result message is plain text and must be escaped.
 */
final class AutoescapeRenderTest extends TestCase
{
    private const MARK = '<em id="kept">kept</em>';
    private const HOSTILE = '<script>bad()</script>';
    private const ESCAPED_NAME = '101-a &amp; b';

    public function testTheDeskWeekKeepsAnEscapedNameAndEscapesAMessage(): void
    {
        $file = dirname(__DIR__) . '/assets/templates/week-table.twig';
        $this->assertSame('html', Templater::autoescape_for($file), 'week-table.twig is not autoescaped');

        $html = Templater::fill_template($file, null, [
            'note'    => self::MARK,
            'rows'    => [['name' => self::ESCAPED_NAME, 'features' => [], 'cells' => []]],
            'message' => self::HOSTILE,
            'csrf_field' => '',
            'csrf_token' => 't',
        ]);

        $this->assertStringContainsString(self::MARK, $html, 'week-table.twig escaped a value it should print |raw');
        $this->assertStringContainsString(self::ESCAPED_NAME, $html, 'a name already escaped by desk_row() was escaped a second time');
        $this->assertStringNotContainsString(self::HOSTILE, $html);
        $this->assertStringContainsString('&lt;script&gt;', $html);
    }
}
