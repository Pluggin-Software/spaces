<?php
declare(strict_types=1);

namespace estuaries_modules\Spaces\Tests;

use estuaries_modules\Spaces\Holidays;
use estuaries_modules\Spaces\OffSite;
use estuaries_modules\Spaces\Tests\Support\SpacesHarness;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Paths;

/**
 * Off-Site through the page (Task 7, moved from Desk Reservations'
 * Tests/OffSiteHandlersTest.php): the day panel (offsite_panel), saving and
 * removing an entry (save_offsite, remove_offsite), and the grid's own
 * Off-Site row — already built in Concerns\Desks::week_table() (Task 6),
 * exercised here through the handlers' own tests.
 *
 * Two groups of the original 38 methods stayed where they already are:
 * the eight booking tests (need_hours and its siblings, driven by
 * add_desk_booking()) moved onto Tests/DeskBookingTest.php in Task 5, and
 * the two widget tests wait for Task 11 — config.php's own comment says
 * 'widget' is that task's key, and Spaces has no widget() method yet.
 *
 * testAHolidayIsRefused is carried as testAnOffSiteDayOnAHolidayIsRefused,
 * built against a real spaces_holidays row (Holidays::add()) rather than a
 * FakeDB stub, per this task's brief.
 *
 * Every fixture is a real row in the harness's SQLite database.
 */
final class OffSiteHandlersTest extends TestCase
{
    use SpacesHarness;

    private const ME = 28;

    protected function setUp(): void
    {
        $this->setUpSpaces(self::ME, [3, 901]);
        $this->person(self::ME, 'Kevin', 'Bruce');
    }

    protected function tearDown(): void
    {
        $this->tearDownSpaces();
    }

    /**
     * Switches to the admin role. Spaces::access() caches its Access object
     * on first use, so a test that already called a handler as the plain
     * user (and so already built that cache) needs the override too —
     * harmless when nothing was cached yet, since this simply replaces it
     * with the same thing access() would have built on its own.
     */
    private function admin(): void
    {
        $this->actAs(self::ME, [3, 900]);
        $this->spaces->access_override = $this->spaces_access();
    }

    /**
     * The $n-th Monday-through-Friday date BEFORE today, computed from
     * 'now' rather than '@' . time() — the latter is always UTC, and the
     * harness's local timezone (America/New_York) can already be on the
     * next UTC day in the evening, which would silently turn "yesterday"
     * into "today".
     */
    private function pastWorkday(int $n): string
    {
        $date  = new \DateTimeImmutable('now');
        $date  = $date->setTime(0, 0);
        $found = 0;

        while (true) {
            $date = $date->modify('-1 day');
            if ((int) $date->format('N') <= 5) {
                $found++;
                if ($found === $n) {
                    return $date->format('Y-m-d');
                }
            }
        }
    }

    /* ---------------------------------------------------------------- panel */

    public function testThePanelListsTheDayAndEscapesWhereTheyAre(): void
    {
        $this->person(3, 'Person', '3');
        $day = $this->workday(5);
        //seeds ME's own recent places, so the datalist has something to offer
        (new OffSite($this->db))->save(self::ME, self::ME, $this->workday(2), 'Horn Point Lab', null, null);
        (new OffSite($this->db))->save(3, 3, $day, '<b>Horn Point</b>', null, null);

        $html = $this->spaces->offsite_panel([], ['date' => $day]);

        self::assertStringContainsString('id="es_sp_offsite_panel"', $html);
        self::assertStringContainsString('Person 3', $html);
        self::assertStringContainsString('&lt;b&gt;Horn Point&lt;/b&gt;', $html);
        self::assertStringNotContainsString('<b>Horn Point</b>', $html);
        self::assertStringContainsString('id="es_sp_off_location"', $html);
        self::assertStringContainsString('<option value="Horn Point Lab">', $html, 'recent places are offered');
        self::assertStringNotContainsString('id="es_sp_off_from"', $html, 'no desk that day, so no hours');
        self::assertStringNotContainsString('id="es_sp_off_person"', $html, 'only an admin picks a person');
    }

    public function testThePanelAsksForDeskHoursWhenTheyHaveADesk(): void
    {
        $desk = $this->desk('0101', 'A');
        $day  = $this->workday(5);
        $this->deskBooking($desk, self::ME, $day);

        $html = $this->spaces->offsite_panel([], ['date' => $day]);

        self::assertStringContainsString('id="es_sp_off_from"', $html);
        self::assertStringContainsString('value="08:00"', $html);
        self::assertStringContainsString('value="17:00"', $html);
        self::assertStringContainsString('0101-A', $html);
    }

    public function testAnAdminGetsThePersonPicker(): void
    {
        $this->admin();

        $html = $this->spaces->offsite_panel([], ['date' => $this->workday(5)]);

        //Forms::select_drop() (which type_ahead_select() is built on) prints
        //attributes single-quoted, unlike the twig-built ids elsewhere in
        //this panel.
        self::assertStringContainsString("id='es_sp_off_person'", $html);
        //type_ahead_select(), not a plain select_drop(): select2's own init
        //script, targeting this select by id, proves the type-ahead element
        //was actually used.
        self::assertStringContainsString(".select2({", $html);
        self::assertStringContainsString("'#es_sp_off_person'", $html);
    }

    /**
     * The picker lists only active, live accounts (Fix round 1): Desk
     * Reservations' User::user_drop() would have shown the inactive and
     * deleted colleagues too (get_users()'s active/deleted filter is
     * skipped once show_all is a bool rather than null, which is exactly
     * what user_drop() passes by default). Also pins that a name is
     * escaped where the picker builds it, not left to the template.
     */
    public function testThePickerListsOnlyActiveLivePeopleAndEscapesTheirNames(): void
    {
        $this->admin();
        $this->colleague(50, 'Active', 'A<b>&B');
        $this->colleague(51, 'Inactive', 'Nope', active: 0);
        $this->colleague(52, 'Deleted', 'Gone', deleted: 1);

        $html = $this->spaces->offsite_panel([], ['date' => $this->workday(5)]);

        self::assertStringContainsString('Active, A&lt;b&gt;&amp;B', $html);
        self::assertStringNotContainsString('<b>&B', $html, 'the raw markup never reaches the page');
        self::assertStringNotContainsString('Inactive', $html);
        self::assertStringNotContainsString('Deleted', $html);
    }

    /** A person who can be looked up by id, with control over active/deleted (unlike the harness's own person()). */
    private function colleague(int $id, string $last, string $first, int $active = 1, int $deleted = 0): void
    {
        $this->db->insert(
            'INSERT INTO users (user_id, user_first, user_last) VALUES (:id, :first, :last)',
            ['id' => $id, 'first' => $first, 'last' => $last]
        );
        $this->db->insert(
            'INSERT INTO user_registry (user_id, user_email, active, deleted) VALUES (:id, :email, :active, :deleted)',
            ['id' => $id, 'email' => "u{$id}@example.com", 'active' => $active, 'deleted' => $deleted]
        );
    }

    public function testAPastDayShowsTheListWithoutTheForm(): void
    {
        $html = $this->spaces->offsite_panel([], ['date' => $this->pastWorkday(1)]);

        self::assertStringNotContainsString('id="es_sp_offsite_form"', $html);
        self::assertStringContainsString('has passed', $html);
    }

    public function testThePanelCarriesTheCsrfField(): void
    {
        self::assertStringContainsString('{{ csrf_field }}', (string) file_get_contents(Paths::module('Spaces') . '/assets/templates/offsite-panel.twig'));
    }

    /** A CSRF-carrying form must never be able to submit its token in a URL. */
    public function testThePanelFormPosts(): void
    {
        $html = $this->spaces->offsite_panel([], ['date' => $this->workday(5)]);

        self::assertMatchesRegularExpression('/<form id="es_sp_offsite_form"[^>]*\bmethod="post"/', $html);
    }

    /* ----------------------------------------------------------------- save */

    public function testSavingYourOwnEntryWritesItAndRedrawsTheWeek(): void
    {
        $day    = $this->workday(5);
        $answer = json_decode($this->spaces->save_offsite([], ['date' => $day, 'location' => '  Horn   Point Lab ']), true);

        self::assertSame('success', $answer['message']['type']);
        self::assertArrayHasKey('table', $answer);
        self::assertSame(
            [['user_id' => self::ME, 'submitter_user_id' => self::ME, 'location' => 'Horn Point Lab', 'desk_from' => null]],
            $this->rows('SELECT user_id, submitter_user_id, location, desk_from FROM spaces_offsite')
        );
    }

    public function testSomeoneElsesIdIsIgnoredUnlessAnAdminSendsIt(): void
    {
        $this->person(3, 'Person', '3');
        $day = $this->workday(5);

        $this->spaces->save_offsite([], ['date' => $day, 'location' => 'Annapolis', 'offsite_user_id' => 3]);
        self::assertSame([self::ME], array_column($this->rows('SELECT user_id FROM spaces_offsite'), 'user_id'));

        $this->admin();
        $this->spaces->save_offsite([], ['date' => $day, 'location' => 'Annapolis', 'offsite_user_id' => 3]);
        $row = $this->rows('SELECT user_id, submitter_user_id FROM spaces_offsite WHERE user_id = 3')[0];
        self::assertSame(3, $row['user_id']);
        self::assertSame(self::ME, $row['submitter_user_id']);
    }

    /**
     * Finding 6 (Desk Reservations 1.14.0): offsite_user_id is not trusted
     * just because it is a positive int from an admin — a real account has
     * to be found for it.
     */
    public function testSaveRefusesAnAdminNamingAnUnknownPerson(): void
    {
        $this->admin();

        $answer = json_decode($this->spaces->save_offsite([], ['date' => $this->workday(5), 'location' => 'Annapolis', 'offsite_user_id' => 3]), true);

        self::assertStringContainsString('could not be found', $answer['message']['text']);
        self::assertSame([], $this->rows('SELECT 1 FROM spaces_offsite'));
    }

    public function testRemoveRefusesAnAdminNamingAnUnknownPerson(): void
    {
        $this->admin();

        $answer = json_decode($this->spaces->remove_offsite([], ['date' => $this->workday(5), 'offsite_user_id' => 3]), true);

        self::assertStringContainsString('could not be found', $answer['message']['text']);
    }

    public function testPanelRefusesAnAdminNamingAnUnknownPerson(): void
    {
        $this->admin();

        $html = $this->spaces->offsite_panel([], ['date' => $this->workday(5), 'offsite_user_id' => 3]);

        self::assertStringContainsString('could not be found', $html);
    }

    public static function refusals(): array
    {
        //Computed from 'now', never a literal date (root CLAUDE.md, "No test
        //names a date") — and never '@' . time(), which is always UTC and
        //can already read as tomorrow this late in the evening, Eastern.
        $past = (new \DateTimeImmutable('now'))->setTime(0, 0);
        do {
            $past = $past->modify('-1 day');
        } while ((int) $past->format('N') > 5);

        $weekend = (new \DateTimeImmutable('now'))->setTime(0, 0);
        do {
            $weekend = $weekend->modify('+1 day');
        } while ((int) $weekend->format('N') !== 6);

        return [
            'no place'   => [['location' => '   '], 'Say where'],
            'past day'   => [['date' => $past->format('Y-m-d')], 'has passed'],
            'a weekend'  => [['date' => $weekend->format('Y-m-d')], 'not a day on the desk grid'],
            'not a date' => [['date' => 'tomorrow'], 'not a day on the desk grid'],
        ];
    }

    #[DataProvider('refusals')]
    public function testARefusedSaveWritesNothingAndSaysWhy(array $override, string $says): void
    {
        $answer = $this->spaces->save_offsite([], $override + ['date' => $this->workday(5), 'location' => 'Annapolis']);

        self::assertStringContainsString($says, $answer);
        self::assertSame([], $this->rows('SELECT 1 FROM spaces_offsite'));
    }

    public function testAnOffSiteDayOnAHolidayIsRefused(): void
    {
        $day = $this->workday(5);
        (new Holidays($this->db))->add($day);

        self::assertStringContainsString('closed that day', $this->spaces->save_offsite([], ['date' => $day, 'location' => 'Annapolis']));
        self::assertSame([], $this->rows('SELECT 1 FROM spaces_offsite'));
    }

    public function testWithADeskTheHoursAreRequiredAndChecked(): void
    {
        $desk = $this->desk('0101', 'A');
        $day  = $this->workday(5);
        $this->deskBooking($desk, self::ME, $day);

        $missing = json_decode($this->spaces->save_offsite([], ['date' => $day, 'location' => 'Annapolis']), true);
        self::assertStringContainsString('from and a to', $missing['panel']);

        $backwards = json_decode($this->spaces->save_offsite([], ['date' => $day, 'location' => 'Annapolis', 'desk_from' => '17:00', 'desk_to' => '08:00']), true);
        self::assertStringContainsString('earlier', $backwards['panel']);
        self::assertSame([], $this->rows('SELECT 1 FROM spaces_offsite'));

        $this->spaces->save_offsite([], ['date' => $day, 'location' => 'Annapolis', 'desk_from' => '13:00', 'desk_to' => '16:30']);
        $row = $this->rows('SELECT desk_from, desk_to FROM spaces_offsite')[0];
        self::assertSame(['13:00', '16:30'], [$row['desk_from'], $row['desk_to']]);
    }

    public function testWithoutADeskPostedHoursAreDropped(): void
    {
        $this->spaces->save_offsite([], ['date' => $this->workday(5), 'location' => 'Annapolis', 'desk_from' => '13:00', 'desk_to' => '16:30']);

        $row = $this->rows('SELECT desk_from, desk_to FROM spaces_offsite')[0];
        self::assertNull($row['desk_from']);
        self::assertNull($row['desk_to']);
    }

    public function testSignedOutIsAskedToSignIn(): void
    {
        $this->actAs(0, []);
        //login_prompt()'s truly-signed-out branch builds a full sign-in
        //form unless the request says ajax, same seam CalendarSettingTest
        //uses for its own signed-out/no-permission cases.
        $this->spaces->post = ['action' => 'ajax'];

        self::assertStringContainsString('signed_out', $this->spaces->save_offsite([], ['date' => $this->workday(5), 'location' => 'Annapolis']));
        self::assertSame([], $this->rows('SELECT 1 FROM spaces_offsite'));
    }

    /* --------------------------------------------------------------- remove */

    public function testRemovingYourOwnLeavesTheDeskAlone(): void
    {
        $day = $this->workday(5);
        (new OffSite($this->db))->save(self::ME, self::ME, $day, 'Annapolis', null, null);

        $answer = json_decode($this->spaces->remove_offsite([], ['date' => $day]), true);

        self::assertSame('success', $answer['message']['type']);
        self::assertSame(
            [['user_id' => self::ME, 'deleted' => 1]],
            $this->rows('SELECT user_id, deleted FROM spaces_offsite')
        );
        self::assertSame([], $this->rows('SELECT 1 FROM spaces_bookings'), 'the desk side is untouched');
    }

    public function testANonAdminCannotRemoveSomeoneElses(): void
    {
        $day = $this->workday(5);
        (new OffSite($this->db))->save(self::ME, self::ME, $day, 'Annapolis', null, null);

        $this->spaces->remove_offsite([], ['date' => $day, 'offsite_user_id' => 3]);

        self::assertSame(
            [['user_id' => self::ME, 'deleted' => 1]],
            $this->rows('SELECT user_id, deleted FROM spaces_offsite')
        );
    }

    public function testAPastDayCannotBeRemoved(): void
    {
        self::assertStringContainsString('has passed', $this->spaces->remove_offsite([], ['date' => $this->pastWorkday(1)]));
        self::assertSame([], $this->rows('SELECT 1 FROM spaces_offsite'));
    }

    /* ----------------------------------------------------------------- grid */

    private function grid(string $day, bool $holiday = false): string
    {
        return $this->spaces->week_table([['date' => $day, 'holiday' => $holiday]], ['user_id' => self::ME]);
    }

    private function offCell(string $html): string
    {
        self::assertSame(1, preg_match('~<button[^>]*data-spaces-id="offsite"[^>]*>.*?</button>~s', $html, $m), 'no off-site cell');

        return $m[0];
    }

    private function deskCell(string $html, int $desk_id): string
    {
        self::assertSame(1, preg_match('~<button[^>]*data-spaces-id="' . $desk_id . '"[^>]*>.*?</button>~s', $html, $m), 'no desk cell');

        return $m[0];
    }

    public function testNobodyOffSiteIsAnAddButton(): void
    {
        $day  = $this->workday(5);
        $cell = $this->offCell($this->grid($day));

        self::assertStringContainsString('es_sp_off-add', $cell);
        self::assertStringContainsString('Add', $cell);
        self::assertStringContainsString('data-date="' . $day . '"', $cell);
    }

    public function testOthersOffSiteShowsTheCountAndFirstNames(): void
    {
        $this->person(3, 'Person', '3');
        $this->person(4, 'Person', '4');
        $day = $this->workday(5);
        (new OffSite($this->db))->save(3, 3, $day, 'Annapolis', null, null);
        (new OffSite($this->db))->save(4, 4, $day, 'Home', null, null);

        $cell = $this->offCell($this->grid($day));

        self::assertStringContainsString('es_sp_off-some', $cell);
        self::assertStringContainsString('2 off-site', $cell);
        self::assertStringContainsString('Person, Person', $cell);
    }

    public function testYouOffSiteIsMarkedAsYours(): void
    {
        $day = $this->workday(5);
        (new OffSite($this->db))->save(self::ME, self::ME, $day, 'Horn Point Lab', null, null);

        $cell = $this->offCell($this->grid($day));

        self::assertStringContainsString('es_sp_off-you', $cell);
        self::assertStringContainsString('fa-check', $cell);
        //the accessible name reads "...Off-Site: You...": the check icon's
        //own markup sits between the two spans, so this is checked as two
        //pieces rather than one literal substring.
        self::assertStringContainsString('Off-Site: ', $cell);
        self::assertStringContainsString('<span class="es_sp_short">You</span>', $cell);
    }

    /** Only you off-site: the place is spoken, since cell.names is aria-hidden. */
    public function testYouAloneOffSiteNamesThePlaceToScreenReaders(): void
    {
        $day = $this->workday(5);
        (new OffSite($this->db))->save(self::ME, self::ME, $day, 'Horn Point Lab', null, null);

        $cell = $this->offCell($this->grid($day));

        self::assertStringContainsString('<span class="es_sp_sr">, at Horn Point Lab. Select to see or change.</span>', $cell);
    }

    /** Grammar: "with 1 other", never "with 1 others". */
    public function testYouOffSiteWithExactlyOneOtherSaysOneOtherNotOthers(): void
    {
        $this->person(3, 'Person', '3');
        $day = $this->workday(5);
        (new OffSite($this->db))->save(self::ME, self::ME, $day, 'Horn Point Lab', null, null);
        (new OffSite($this->db))->save(3, 3, $day, 'Annapolis', null, null);

        $cell = $this->offCell($this->grid($day));

        self::assertStringContainsString(', with 1 other.', $cell);
        self::assertStringNotContainsString(', with 1 others', $cell);
    }

    public function testYouOffSiteWithTwoOthersSaysOthersPlural(): void
    {
        $this->person(3, 'Person', '3');
        $this->person(4, 'Person', '4');
        $day = $this->workday(5);
        (new OffSite($this->db))->save(self::ME, self::ME, $day, 'Horn Point Lab', null, null);
        (new OffSite($this->db))->save(3, 3, $day, 'Annapolis', null, null);
        (new OffSite($this->db))->save(4, 4, $day, 'Home', null, null);

        $cell = $this->offCell($this->grid($day));

        self::assertStringContainsString(', with 2 others.', $cell);
    }

    public function testThePlaceIsEscapedInTheGrid(): void
    {
        $day = $this->workday(5);
        (new OffSite($this->db))->save(self::ME, self::ME, $day, '<script>x()</script>', null, null);

        $html = $this->grid($day);

        self::assertStringNotContainsString('<script>x()</script>', $html);
    }

    public function testAHolidayAndAPastDayHaveNothingToAdd(): void
    {
        $closed = $this->grid($this->workday(5), true);
        self::assertSame(0, preg_match('~data-spaces-id="offsite"~', $closed));

        $past = $this->grid($this->pastWorkday(1));
        $cell = $this->offCell($past);
        self::assertStringContainsString('es_sp_off-none', $cell);
        self::assertStringContainsString('aria-disabled="true"', $cell);
    }

    public function testADeskCellShowsTheHoursOfSomeoneAlsoOffSite(): void
    {
        $desk = $this->desk('0101', 'A');
        $day  = $this->workday(5);
        $this->deskBooking($desk, self::ME, $day);
        (new OffSite($this->db))->save(self::ME, self::ME, $day, 'Annapolis', '13:00', '16:30');

        $html = $this->grid($day);

        self::assertStringContainsString('1–4:30', $html);
        self::assertStringContainsString('1:00 PM to 4:30 PM', $html);

        //spoken order: before + short + hours + after. It used to read
        //"...Select to cancel., at the desk 1:00 PM to 4:30 PM" — the hours
        //AFTER the sentence that ends the cell (Desk Reservations 1.14.0 review).
        $cell   = $this->deskCell($html, $desk['spaces_id']);
        $before = strpos($cell, 'Booked for');
        $short  = strpos($cell, 'Kevin Bruce');
        $hours  = strpos($cell, '1:00 PM to 4:30 PM');
        $after  = strpos($cell, 'Select to cancel');
        self::assertNotFalse($before);
        self::assertNotFalse($short);
        self::assertNotFalse($hours);
        self::assertNotFalse($after);
        self::assertLessThan($short, $before, 'before comes first');
        self::assertLessThan($hours, $short, 'then the short word');
        self::assertLessThan($after, $hours, 'then the hours, then after');
    }
}
