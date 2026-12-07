<?php
declare(strict_types=1);

namespace estuaries_modules\Spaces\Tests;

use estuaries_modules\Spaces\Holidays;
use estuaries_modules\Spaces\Tests\Support\SpacesHarness;
use PHPUnit\Framework\TestCase;
use Tests\Support\Paths;

/**
 * The desk week's table and the booking page's tabs (Task 6), moved from
 * Desk Reservations' DayFormAndBookingTest: the day-panel half (the booking
 * half moved to DeskBookingTest in Task 5), the grid, past-day and
 * holiday-panel tests, plus the file-content checks that pin javascript.js,
 * styles.css and the templates once they too moved here.
 *
 * Every fixture is a real row in the harness's SQLite database —
 * Inventory::all('desk') and DeskBookings::between() read the same `spaces`
 * and `spaces_bookings` tables a real page would.
 */
final class DeskWeekTest extends TestCase
{
    use SpacesHarness;

    protected function setUp(): void
    {
        $this->setUpSpaces(28, [3, 901]);
        $this->person(28, 'Kevin', 'Bruce');
    }

    protected function tearDown(): void
    {
        $this->tearDownSpaces();
    }

    /** Monday through Friday of a week with nothing special about it — never a named date. */
    private function days(): array
    {
        return $this->spaces->week_days(strtotime('next monday'));
    }

    /* ------------------------------------------------------------ day panel */

    /**
     * Moved from Desk Reservations' testTheDayIsReadWithoutTheCrossJoinAnd
     * SkipsOwnerlessRows (deleted — the SQL it pinned moved to
     * DeskBookings::between() in Task 5). In its place: a row with no
     * person, no guest and no submitter must never be drawn as taken,
     * checked against a real row rather than a SQL string.
     */
    public function testARowThatBelongsToNobodyIsNotDrawnAsTaken(): void
    {
        $desk = $this->desk('0101', 'A');
        $day  = $this->workday(5);
        $this->db->exec("INSERT INTO spaces_bookings (spaces_id, user_id, submitter_user_id, users_external_id, starts_at, ends_at, status, slot_key)
                         VALUES ({$desk['spaces_id']}, NULL, 0, NULL, '$day 00:00:00', '$day 23:59:59', 'booked', '{$desk['spaces_id']}:$day')");
        $out = $this->spaces->week_table($this->spaces->week_days(strtotime($day)), ['user_id' => 28]);
        self::assertStringNotContainsString('Booked by', $out);
    }

    /**
     * Of two bookings on one desk and day, the grid shows whoever booked it
     * first. The two rows carry distinct slot_key values (rather than the
     * standard "{spaces_id}:{date}" both would collide on under the
     * UNIQUE index) to stand in for history from before that index existed
     * — exactly what DeskBookings::between()'s dedupe guards against.
     */
    public function testADoubleBookedDeskShowsWhoeverBookedItFirst(): void
    {
        $this->person(30, 'Ada', 'Lovelace');
        $this->person(181, 'Zoe', 'Nguyen');
        $desk = $this->desk('0101', 'A');
        $day  = $this->days()[0]['date'];

        $this->deskBooking($desk, 30, $day, ['slot_key' => 'legacy:1']);
        $this->deskBooking($desk, 181, $day, ['slot_key' => 'legacy:2']);

        $out = $this->spaces->week_table($this->days(), ['user_id' => 28]);

        self::assertStringContainsString('Booked by Ada Lovelace', $this->spoken($out));
        self::assertStringNotContainsString('Zoe Nguyen', $out);
    }

    public function testADeskNoteIsEscapedAndTiedToItsDesk(): void
    {
        $desk = $this->desk('0101', 'A', ['comments' => "Alex's desk <b>by the window</b>"]);

        $out = $this->spaces->week_table($this->days(), ['user_id' => 28]);

        $noteId = 'es_sp_note_' . $desk['spaces_id'];
        self::assertStringContainsString("<dd id=\"{$noteId}\">Alex&#039;s desk &lt;b&gt;by the window&lt;/b&gt;</dd>", $out);
        self::assertSame(5, substr_count($out, "aria-describedby=\"{$noteId}\""), "each of the desk's five days");
        self::assertStringNotContainsString('<details', explode('</table>', $out)[0], 'no control inside the grid but the desks');
    }

    /* --------------------------------------------- desk states and markup */

    public function testEachDeskStateIsNamedInWords(): void
    {
        $this->person(9, 'Mark', 'Owner');
        $this->person(20, 'Tess', 'InOffice');
        $this->person(30, 'Ada', 'Lovelace');

        $mine       = $this->desk('0101', 'A');
        $taken      = $this->desk('0101', 'B');
        $assigned   = $this->desk('0102', 'A', ['user_id' => 9]);
        $assignedIn = $this->desk('0105', 'A', ['user_id' => 20]);

        $day = $this->days()[0]['date'];
        $this->deskBooking($mine, 28, $day);
        $this->deskBooking($taken, 30, $day);
        $this->deskBooking($assignedIn, 20, $day);

        $out = $this->spaces->week_table($this->days(), ['user_id' => 28]);

        self::assertSame(
            ['mine', 'taken', 'assigned', 'assigned-in'],
            [
                $this->states($out, $day)[$mine['spaces_id']],
                $this->states($out, $day)[$taken['spaces_id']],
                $this->states($out, $day)[$assigned['spaces_id']],
                $this->states($out, $day)[$assignedIn['spaces_id']],
            ]
        );
        $text = $this->spoken($out);
        self::assertStringContainsString('Booked for Kevin Bruce. Select to cancel.', $text);
        self::assertStringContainsString('Booked by Ada Lovelace.', $text);
        self::assertStringContainsString('Assigned to Mark Owner, Not in.', $text);
        self::assertStringContainsString('Tess InOffice, In office.', $text);
    }

    public function testOnlyBookableDesksCanBePressed(): void
    {
        $this->person(30, 'Ada', 'Lovelace');
        $free  = $this->desk('0101', 'A');
        $taken = $this->desk('0101', 'B');
        $day   = $this->days()[0]['date'];
        $this->deskBooking($taken, 30, $day);

        $buttons = $this->buttons($this->spaces->week_table($this->days(), ['user_id' => 28]), $day);

        self::assertStringContainsString('type="button"', $buttons[$free['spaces_id']]);
        self::assertStringNotContainsString('aria-disabled', $buttons[$free['spaces_id']], 'a free desk can be pressed');
        self::assertStringContainsString('Select to book.', $buttons[$free['spaces_id']]);
        self::assertStringContainsString('aria-disabled="true"', $buttons[$taken['spaces_id']], 'a taken desk cannot');
        self::assertDoesNotMatchRegularExpression('/\sdisabled[\s>]/', $buttons[$taken['spaces_id']], 'aria-disabled, not disabled: the arrow keys must still reach it');
    }

    /**
     * Minor 5 (final review, Kevin 12-07, "Own bookings only"): viewing
     * the week as a colleague must not offer a cancel action on a
     * booking belonging to someone else. The booking here is Ada's own
     * (30); the signed-in viewer is Kevin (28, from setUpSpaces()), who
     * is neither the booking's owner nor its submitter, nor an admin --
     * so even though the grid is drawn "for Ada" (state 'mine'), Kevin
     * must not be offered a way to cancel it.
     */
    public function testAColleaguesBookingOffersNoCancelToAViewerWhoMayNotCancelIt(): void
    {
        $this->person(30, 'Ada', 'Lovelace');
        $desk = $this->desk('0101', 'A');
        $day  = $this->days()[0]['date'];
        $this->deskBooking($desk, 30, $day);

        $html = $this->spaces->week_table($this->days(), ['user_id' => 30]);

        self::assertStringContainsString('Booked for Ada Lovelace', $this->spoken($html));
        self::assertSame('mine', $this->states($html, $day)[$desk['spaces_id']]);
        self::assertStringContainsString('aria-disabled="true"', $this->buttons($html, $day)[$desk['spaces_id']]);
    }

    /** Never a named date: a week comfortably in the past, computed from now(). */
    public function testAPastDayHasNothingToPress(): void
    {
        $this->desk('0101', 'A');
        $days = $this->spaces->week_days(strtotime('-60 days'));

        $buttons = $this->buttons($this->spaces->week_table($days, ['user_id' => 28]), $days[0]['date']);

        self::assertNotEmpty($buttons);
        foreach ($buttons as $button) {
            self::assertStringContainsString('aria-disabled="true"', $button);
            self::assertStringNotContainsString('Select to', $button);
        }
    }

    public function testSomeoneWithAnAssignedDeskSeesOtherDesksAsUnavailable(): void
    {
        $other = $this->desk('0101', 'A');
        $own   = $this->desk('0101', 'B', ['user_id' => 28]);

        $out  = $this->spaces->week_table($this->days(), ['user_id' => 28]);
        $date = $this->days()[0]['date'];

        self::assertSame('unavailable', $this->states($out, $date)[$other['spaces_id']]);
        self::assertSame('free', $this->states($out, $date)[$own['spaces_id']]);
    }

    /**
     * Booking for a guest is not booking for yourself: the signed-in
     * person's assigned desk used to make every desk unavailable for their
     * guest too.
     */
    public function testAGuestIsNotHeldToTheBookersAssignedDesk(): void
    {
        $other = $this->desk('0101', 'A');
        $this->desk('0101', 'B', ['user_id' => 28]);

        $out  = $this->spaces->week_table($this->days(), ['user_id' => '', 'user_other_email' => 'guest@example.org']);
        $date = $this->days()[0]['date'];

        self::assertSame('free', $this->states($out, $date)[$other['spaces_id']]);
    }

    public function testFeaturesAreSpelledOutForScreenReaders(): void
    {
        $this->desk('0101', 'A', ['standing_desk' => 1, 'number_of_monitors' => 2]);

        $out = $this->spaces->week_table($this->days(), ['user_id' => 28]);

        self::assertStringContainsString('<span class="es_sp_sr">, standing desk, 2 monitors</span>', $out);
        self::assertMatchesRegularExpression('/<span class="es_sp_features" aria-hidden="true">/', $out, 'the icons are hidden; the words beside them are read');
    }

    /* --------------------------------------------------- the week table */

    public function testTheWeekIsAGridWithRowAndColumnHeaders(): void
    {
        $this->desk('0101', 'A');
        $this->desk('0101', 'B');

        $out = $this->spaces->week_table($this->days(), ['user_id' => 28]);

        self::assertMatchesRegularExpression('/<table class="es_sp_table" role="grid" aria-labelledby="es_sp_weektitle"/', $out);
        self::assertSame(6, preg_match_all('/<th scope="col"/', $out), 'Desk + five days');
        self::assertSame(2, preg_match_all('/<th scope="row" class="es_sp_deskhead">/', $out), 'one per desk');
        self::assertSame(1, preg_match_all('/<th scope="row" class="es_sp_deskhead es_sp_offhead">/', $out), 'and the Off-Site row');
    }

    /** One tab stop for the whole table; the arrow keys do the rest. */
    public function testTheTableHasExactlyOneTabStop(): void
    {
        $this->person(30, 'Ada', 'Lovelace');
        $desk1 = $this->desk('0101', 'A');
        $this->desk('0101', 'B');
        $days = $this->days();
        $this->deskBooking($desk1, 30, $days[0]['date']);

        $out = $this->spaces->week_table($days, ['user_id' => 28]);

        self::assertSame(1, substr_count($out, 'tabindex="0"'));
        //reading row by row: the first desk is taken Monday, free Tuesday
        self::assertMatchesRegularExpression(
            '/data-spaces-id="' . $desk1['spaces_id'] . '"\s+data-date="' . preg_quote($days[1]['date'], '/') . '"\s+data-action="book"\s+tabindex="0"/',
            $out,
            'the first cell that can be pressed, not the taken one before it'
        );
    }

    /** Label in name (WCAG 2.5.3): the word a cell shows is inside what it says. */
    public function testEveryCellSaysTheWordItShows(): void
    {
        $this->person(9, 'Mark', 'Owner');
        $this->person(30, 'Ada', 'Lovelace');
        $this->desk('0101', 'A');
        $taken = $this->desk('0101', 'B');
        $this->desk('0102', 'A', ['user_id' => 9]);
        $this->deskBooking($taken, 30, $this->days()[0]['date']);

        $out = $this->spaces->week_table($this->days(), ['user_id' => 28]);

        preg_match_all('/<span class="es_sp_short">([^<]*)<\/span>/', $out, $shown);
        $spoken = explode("\n", $this->spoken($out));
        self::assertCount(count($spoken), $shown[1]);
        foreach ($shown[1] as $i => $word) {
            self::assertStringContainsString($word, $spoken[$i]);
        }
    }

    public function testAClosedDayIsAColumnWithNothingToPress(): void
    {
        $this->desk('0101', 'A');
        $this->desk('0101', 'B');
        $before = $this->days();
        (new Holidays($this->db))->add($before[2]['date']);
        //recomputed now that the holiday is live
        $days = $this->spaces->week_days(strtotime($before[0]['date']));

        $out = $this->spaces->week_table($days, ['user_id' => 28]);

        self::assertSame([], $this->buttons($out, $days[2]['date']));
        self::assertSame(3, preg_match_all('/<td data-col="3" class="es_sp_cell es_sp_closed">Closed<\/td>/', $out), 'two desks and the Off-Site row');
        self::assertStringContainsString('Office closed', $out);
    }

    /* ------------------------------------------------- the week refresh */

    public function testTheWeekComesBackAsOneTable(): void
    {
        $this->desk('0101', 'A');
        $this->desk('0101', 'B');
        $days = $this->days();

        $week = json_decode($this->spaces->get_week_ajax([], ['week_start' => strtotime($days[0]['date']), 'user_id' => 28]), true);

        self::assertSame(1, substr_count($week['table'], '<table'));
        foreach ($days as $day) {
            self::assertCount(2, $this->buttons($week['table'], $day['date']), "both desks on {$day['date']}");
        }
        self::assertSame([], $this->buttons($week['table'], date('Y-m-d', strtotime($days[4]['date'] . ' +2 days'))), 'no weekend');
    }

    /** A week_start that is not a time draws this week rather than 1970. */
    public function testAWeekStartThatIsNotATimeDrawsThisWeek(): void
    {
        $this->desk('0101', 'A');

        $week = json_decode($this->spaces->get_week_ajax([], ['week_start' => 'soon', 'user_id' => 28]), true);

        preg_match_all('/data-date="([\d-]+)"/', $week['table'], $m);
        self::assertNotEmpty($m[1]);
        foreach (array_unique($m[1]) as $date) {
            //within a week of now; not naming a date keeps this true on any day
            self::assertLessThan(8 * 86400, abs(strtotime($date) - time()), $date);
        }
    }

    /** A click answers JSON: what happened, and the week redrawn around it. */
    public function testAClickAnswersWithTheOutcomeAndTheWeek(): void
    {
        $desk = $this->desk('0101', 'A');
        $day  = $this->workday(5);

        $answer = json_decode($this->spaces->add_desk_booking([], [
            'spaces_id' => $desk['spaces_id'], 'date' => $day, 'add_reservation' => '1', 'user_id' => 28,
        ]), true);

        self::assertSame(['text' => 'Reservation Saved', 'type' => 'success'], $answer['message']);
        self::assertSame($day, $answer['date']);
        self::assertStringContainsString('<table class="es_sp_table"', $answer['table']);
        self::assertStringContainsString('id="es_sp_result" tabindex="-1">Reservation Saved</p>', $answer['table'], 'shown, not only spoken');
    }

    /* ------------------------------------------------------------ the tabs */

    /**
     * A page runs its module through process() (Core::run_module_class_process),
     * never a route by name. process() returning '' left /apps/spaces blank.
     */
    public function testThePageGetsTheModulesOwnScreen(): void
    {
        $out = (string) $this->spaces->process([], []);

        self::assertStringContainsString('es_sp_tabs', $out);
        self::assertSame($this->spaces->rout_index(), $out);
    }

    /** Least friction: a site with only rooms never lands on an empty grid. */
    public function testTheFirstTabIsRoomsWhenThereAreNoDesks(): void
    {
        $out = $this->spaces->rout_index();

        self::assertStringContainsString('es_sp_tab_current" href="/apps/spaces/m~/rooms" aria-current="page"', $out);
        self::assertStringNotContainsString('es_sp_tab_current" href="/apps/spaces" aria-current="page"', $out);
        //the Rooms tab is lit, so the Rooms screen is what's under it
        self::assertSame($this->spaces->rout_rooms(), $out);
        self::assertStringNotContainsString('No desks are set up yet.', $out);
    }

    /* ------------------------------------------------------ moved file checks */

    /**
     * The polling lives in javascript.js and nowhere else. Inline scripts
     * in the week template were run twice (jQuery on insert, then eval()),
     * which is how every day came to be fetched on two timers.
     */
    public function testThePageHasOneRefreshAndItRespectsVisibility(): void
    {
        $dir = Paths::module('Spaces') . '/assets';

        foreach (glob($dir . '/templates/*.twig') ?: [] as $twig) {
            self::assertDoesNotMatchRegularExpression('/<script\b/i', preg_replace('/\{#.*?#\}/s', '', (string) file_get_contents($twig)), basename($twig));
        }

        $js = (string) file_get_contents($dir . '/js/javascript.js');
        self::assertDoesNotMatchRegularExpression('/\beval\s*\(\s*[\w$]/', $js, 'no eval() call');
        self::assertStringNotContainsString("'get_day_form_ajax'", $js);
        self::assertStringContainsString('visibilitychange', $js);
        self::assertMatchesRegularExpression('/REFRESH_MS:\s*30000/', $js);
        self::assertMatchesRegularExpression('/global:\s*false/', $js, 'a background refresh must not fire page-wide ajax hooks');
    }

    /** The keyboard model lives in javascript.js: arrows, Home/End, one stop. */
    public function testTheGridIsDrivenByTheArrowKeys(): void
    {
        $js = (string) file_get_contents(Paths::module('Spaces') . '/assets/js/javascript.js');

        foreach (["'ArrowRight'", "'ArrowLeft'", "'ArrowDown'", "'ArrowUp'", "'Home'", "'End'"] as $key) {
            self::assertStringContainsString("case {$key}", $js);
        }
        self::assertStringContainsString('aria-disabled', $js, 'an unbookable cell is reachable but does nothing');
        self::assertStringContainsString("attr('tabindex', '-1')", $js);
    }

    /* ------------------------------------------------------- floor plan */

    public function testThePageNoLongerUsesTheImage(): void
    {
        $t = (string) file_get_contents(Paths::module('Spaces') . '/assets/templates/content-dashboard.twig');
        self::assertStringNotContainsString('map.png', $t);
    }

    public function testThePlanFollowsTheGrid(): void
    {
        $js = (string) file_get_contents(Paths::module('Spaces') . '/assets/js/javascript.js');

        self::assertStringContainsString('planSync: function', $js);
        self::assertSame(2, substr_count($js, 'this.planSync();'), 'when the tab stop moves, and when a phone changes day');
        self::assertStringContainsString("on('click', '#es_sp_weekbody g.es_sp_plan_desk'", $js);
    }

    public function testTheStripsScriptKeepsTheWeekAndFocus(): void
    {
        $js = (string) file_get_contents(Paths::module('Spaces') . '/assets/js/javascript.js');

        self::assertSame(3, substr_count($js, "'week_start': DeskWeek.body().data('datestart')"), 'grid clicks, strip cancels and the Off-Site panel all say which week is showing');
        self::assertStringContainsString("'week_of': weekOf || ''", $js);
        self::assertStringContainsString('BookingStrip.paint(answer.strip, index)', $js);
    }

    /**
     * The module's CSS styles the module. It used to set body line-height
     * and h1-h5 with !important, restyling the theme's own header on this
     * page.
     */
    public function testTheStylesheetTouchesOnlyTheModule(): void
    {
        $css = (string) file_get_contents(Paths::module('Spaces') . '/assets/css/styles.css');
        $css = preg_replace('#/\*.*?\*/#s', '', $css);

        self::assertDoesNotMatchRegularExpression('/(^|[},])\s*(body|html|h[1-6])\b[^{]*\{/m', $css, 'a bare element selector restyles the theme');
        self::assertSame(1, substr_count($css, '!important'), 'only .es_sp_sr may use !important');
    }

    /* -------------------------------------------------------------- helpers */

    /**
     * What a screen reader is given for each desk button: its text with
     * anything aria-hidden left out, one button per line.
     */
    private function spoken(string $html): string
    {
        $doc = new \DOMDocument();
        libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="utf-8"?><div>' . $html . '</div>');
        libxml_clear_errors();
        $xp = new \DOMXPath($doc);

        foreach (iterator_to_array($xp->query('//*[@aria-hidden="true"]')) as $hidden) {
            $hidden->parentNode->removeChild($hidden);
        }

        $lines = [];
        foreach ($xp->query('//button[contains(@class, "es_sp_desk")]') as $button) {
            $lines[] = trim(preg_replace('/\s+/', ' ', $button->textContent));
        }

        return implode("\n", $lines);
    }

    /** The state of each desk on one day, keyed by spaces_id, read from its class. */
    private function states(string $html, string $date): array
    {
        preg_match_all('/class="es_sp_desk es_sp_([\w-]+)"\s+data-spaces-id="(\d+)"\s+data-date="' . preg_quote($date, '/') . '"/', $html, $m, PREG_SET_ORDER);
        $out = [];
        foreach ($m as [, $state, $id]) {
            $out[(int) $id] = $state;
        }
        return $out;
    }

    /** @return array<int,string> each desk's <button> markup on one day, keyed by spaces_id */
    private function buttons(string $html, string $date): array
    {
        preg_match_all('/<button\b(?:(?!<\/button>).)*data-spaces-id="(\d+)"\s+data-date="' . preg_quote($date, '/') . '"(?:(?!<\/button>).)*<\/button>/s', $html, $m, PREG_SET_ORDER);
        $out = [];
        foreach ($m as [$button, $id]) {
            $out[(int) $id] = $button;
        }
        return $out;
    }
}
