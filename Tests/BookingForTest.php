<?php
declare(strict_types=1);

namespace estuaries_modules\Spaces\Tests;

use estuaries_modules\Spaces\Spaces;
use PHPUnit\Framework\TestCase;
use Tests\Support\Paths;
use Tests\Support\SourceOf;

/**
 * "Booking for: {name} · Change", moved from Desk Reservations' own
 * Tests/BookingForTest.php, `es_dr_` renamed to `es_sp_` throughout.
 *
 * The picker that chooses whom the grid is drawn for is folded behind one
 * line. What matters, and what these pin, is that it stays an honest
 * disclosure — a button that says whether it is open and what it opens —
 * that the fields DeskWeek.who() reads are still the ones inside it, and
 * that the page says plainly when it is booking for someone else.
 */
final class BookingForTest extends TestCase
{
    private function template(): string
    {
        return preg_replace('/\{#.*?#\}/s', '', file_get_contents(Paths::module('Spaces') . '/assets/templates/content-dashboard.twig'));
    }

    public function testChangeIsADisclosureForThePanel(): void
    {
        $t = $this->template();

        $this->assertMatchesRegularExpression(
            '/<button type="button" class="[^"]*es_sp_for_change" aria-expanded="false" aria-controls="es_sp_for_panel">Change<span class="es_sp_sr"> who this booking is for<\/span><\/button>/',
            $t,
            'starts closed, names what it controls, and its visible word is in its name'
        );
        $this->assertMatchesRegularExpression('/<div id="es_sp_for_panel" class="es_sp_for_panel" hidden>/', $t);
    }

    /** The fields everything else reads are the ones in the panel, unchanged. */
    public function testThePickerFieldsLiveInsideThePanel(): void
    {
        $t = $this->template();
        $panel = substr($t, strpos($t, 'id="es_sp_for_panel"'));
        $panel = substr($panel, 0, strpos($panel, '</section>'));

        foreach (['{{ userdrop|raw }}', '{{ user_other_email|raw }}', '{{ user_other_name|raw }}'] as $field) {
            $this->assertStringContainsString($field, $panel);
            $this->assertSame(1, substr_count($t, $field), "{$field} once on the page");
        }
    }

    public function testTheLineNamesWhoAndOffersAWayBack(): void
    {
        $t = $this->template();

        $this->assertStringContainsString('<strong id="es_sp_for_name">{{ me_name|raw }}</strong>', $t);
        $this->assertStringContainsString('data-me-id="{{ me_id }}" data-me-name="{{ me_name|raw }}"', $t);
        $this->assertMatchesRegularExpression('/<button type="button" class="[^"]*es_sp_for_me" hidden>Back to me<\/button>/', $t, 'hidden until it means something');
    }

    /**
     * The name the template prints raw is escaped where it is made.
     *
     * Read through SourceOf::method() rather than file_get_contents():
     * Spaces is trait-split (Concerns/…). me_name moved from rout_index()
     * into booking_for_vars() (Concerns\Desks, Task 10) once the Rooms page
     * needed the same picker, so this reads whichever method builds it
     * without this test's assumption about which one that is ever needing
     * to change again.
     */
    public function testTheNameIsEscapedOnTheServer(): void
    {
        $php = SourceOf::method(Spaces::class, 'booking_for_vars');

        $this->assertStringContainsString("\$vars['me_name'] = htmlspecialchars(\$this->person_name(\$me), ENT_QUOTES);", $php);
    }

    /** The script keeps the line honest and says each change out loud. */
    public function testTheScriptFollowsTheServersRule(): void
    {
        $js = file_get_contents(Paths::module('Spaces') . '/assets/js/javascript.js');

        $this->assertStringContainsString('var BookingFor', $js);
        $this->assertStringContainsString("attr('aria-expanded', 'true')", $js);
        $this->assertStringContainsString("attr('aria-expanded', 'false')", $js);
        $this->assertStringContainsString("e.key === 'Escape'", $js);
        $this->assertStringContainsString("toggleClass('es_sp_for_other', !c.me)", $js);
        //a guest email wins, then the dropdown, and a cleared dropdown is "me" —
        //default_to_me()'s order
        $this->assertMatchesRegularExpression("/if \\(email\\) \\{.*if \\(id === '' \\|\\| id === this\\.me\\.id\\)/s", $js);
        $this->assertStringContainsString('DeskWeek.announce(words)', $js);
    }

    /**
     * Leaving the guest email field empty is not choosing a guest. It used
     * to reset the staff dropdown regardless, so tabbing through the
     * picker switched the booking back to the person signed in.
     */
    public function testAnEmptyGuestEmailLeavesTheStaffChoiceAlone(): void
    {
        $js = file_get_contents(Paths::module('Spaces') . '/assets/js/javascript.js');
        $blur = substr($js, strpos($js, "on('blur', '#user_other_email'"));
        $blur = substr($blur, 0, strpos($blur, '});'));

        $guard = strpos($blur, "if (!String(contents || '').trim())");
        $reset = strpos($blur, 'selectedIndex');
        $this->assertNotFalse($guard);
        $this->assertLessThan($reset, $guard, 'the empty check comes before the reset');
    }
}
