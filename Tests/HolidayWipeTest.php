<?php
declare(strict_types=1);

namespace estuaries_modules\Spaces\Tests;

use estuaries\Core;
use estuaries\DB;
use estuaries_modules\Spaces\Calendar;
use estuaries_modules\Spaces\DeskBookings;
use estuaries_modules\Spaces\Holidays;
use estuaries_modules\Spaces\Inventory;
use estuaries_modules\Spaces\OffSite;
use estuaries_modules\Spaces\Spaces;
use estuaries_modules\Spaces\Tests\Support\RecordingCalendar;
use estuaries_modules\Spaces\Tests\Support\SpacesHarness;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/**
 * A new holiday wipes the desk bookings and off-site entries already sitting
 * on that day (Kevin, 2026-11-20). Moved from Desk Reservations' own
 * Tests/HolidayWipeTest.php: clear_holiday() is DeskBookings::clear_day()
 * now, and what was pinned as FakeDB statements is pinned as rows. The
 * calendar is a RecordingCalendar (or, where one event must refuse and
 * another not, a Calendar of the test's own) — nothing here reaches Google.
 */
final class HolidayWipeTest extends TestCase
{
    use SpacesHarness;

    private RecordingCalendar $calendar;

    protected function setUp(): void
    {
        $this->setUpSpaces(28, [3, 900]);
        $this->core->config['api']['reservations_calendar_id'] = 'cal-test';

        $calendar = $this->spaces->calendar_override;
        self::assertInstanceOf(RecordingCalendar::class, $calendar);
        $this->calendar = $calendar;
    }

    protected function tearDown(): void
    {
        $this->tearDownSpaces();
    }

    /* -------------------------------------------------------------- clear_day */

    public function testClearsBothDeskBookingsAndTheOffsiteEntry(): void
    {
        $day = $this->workday(5);
        $a = $this->desk('0101', 'A');
        $b = $this->desk('0101', 'B');
        $this->deskBooking($a, 7, $day, ['google_event_id' => 'evt10']);
        $this->deskBooking($b, 0, $day, ['users_external_id' => 3, 'submitter_user_id' => 7, 'google_event_id' => 'evt11']);
        (new OffSite($this->db))->save(7, 7, $day, 'Annapolis', '13:00', '16:30');

        $result = $this->deskBookings()->clear_day($day, date('Y-m-d'));

        self::assertSame(['desks' => 2, 'offsite' => 1, 'failed' => 0], $result);
        self::assertSame(
            [['status' => 'canceled', 'slot_key' => null], ['status' => 'canceled', 'slot_key' => null]],
            $this->rows('SELECT status, slot_key FROM spaces_bookings ORDER BY spaces_bookings_id'),
            'the guest booking goes by its own id, like everyone else\'s'
        );
        self::assertSame(
            [['action' => 'delete', 'args' => ['cal-test', 'evt10']], ['action' => 'delete', 'args' => ['cal-test', 'evt11']]],
            $this->calendar->calls
        );
        self::assertSame([['deleted' => 1, 'desk_from' => null, 'desk_to' => null]], $this->rows('SELECT deleted, desk_from, desk_to FROM spaces_offsite'));
    }

    public function testACalendarRefusalLeavesThatBookingAndCountsItFailed(): void
    {
        $day = $this->workday(5);
        $refused = $this->deskBooking($this->desk('0101', 'A'), 7, $day, ['google_event_id' => 'evt10']);
        $this->deskBooking($this->desk('0101', 'B'), 8, $day, ['google_event_id' => 'evt11']);

        //evt10 refuses to go; evt11 goes
        $calendar = new class implements Calendar {
            public function create(string $calendar_id, string $title, string $from, string $to, string $description, bool $all_day): string|false
            {
                return false;
            }

            public function update(string $calendar_id, string $event_id, string $title, string $from, string $to, string $description, bool $all_day): bool
            {
                return false;
            }

            public function delete(string $calendar_id, string $event_id): bool
            {
                return $event_id !== 'evt10';
            }

            public function check(string $calendar_id): string
            {
                return 'ok';
            }
        };
        $bookings = new DeskBookings($this->core, $calendar, new Inventory($this->db), new Holidays($this->db), 'cal-test');

        self::assertSame(['desks' => 1, 'offsite' => 0, 'failed' => 1], $bookings->clear_day($day, date('Y-m-d')));
        self::assertSame(
            [['spaces_bookings_id' => $refused, 'status' => 'booked'], ['spaces_bookings_id' => $refused + 1, 'status' => 'canceled']],
            $this->rows('SELECT spaces_bookings_id, status FROM spaces_bookings ORDER BY spaces_bookings_id'),
            'the refused booking is never canceled'
        );
    }

    public function testAPastDateDoesNothingAndAnswersZeros(): void
    {
        //any call at all fails the test — a past date must not even ask
        $db = $this->createMock(DB::class);
        $db->expects($this->never())->method($this->anything());
        $core = $this->createStub(Core::class);
        $core->db = $db;

        $bookings = new DeskBookings($core, new RecordingCalendar(), new Inventory($db), new Holidays($db), 'cal-test');

        self::assertSame(['desks' => 0, 'offsite' => 0, 'failed' => 0], $bookings->clear_day(date('Y-m-d', strtotime('-1 day')), date('Y-m-d')));
    }

    public function testNoBookingsOrEntriesAnswersZerosWithoutWriting(): void
    {
        $day = $this->workday(5);
        //another day's booking and entry stay exactly as they were
        $this->deskBooking($this->desk('0101', 'A'), 7, $this->workday(6));
        (new OffSite($this->db))->save(7, 7, $this->workday(6), 'Annapolis', null, null);
        $before = [$this->rows('SELECT * FROM spaces_bookings'), $this->rows('SELECT * FROM spaces_offsite')];

        self::assertSame(['desks' => 0, 'offsite' => 0, 'failed' => 0], $this->deskBookings()->clear_day($day, date('Y-m-d')));
        self::assertSame($before, [$this->rows('SELECT * FROM spaces_bookings'), $this->rows('SELECT * FROM spaces_offsite')]);
        self::assertSame([], $this->calendar->calls);
    }

    /* ---------------------------------------------------- generate_standard_holidays */

    public function testGeneratorReportsWhatItClearedFromTheNewDates(): void
    {
        $year = (int) date('Y') + 1;
        $this->bookEveryStandardHoliday($year);

        $report = $this->generatedReport($year);

        self::assertStringContainsString('Cleared 9 desk bookings and 0 off-site entries from those days.', $report);
        self::assertSame([], $this->rows('SELECT 1 FROM spaces_bookings WHERE slot_key IS NOT NULL'));
    }

    public function testGeneratorSaysNothingAboutClearingWhenNothingWasCleared(): void
    {
        $report = $this->generatedReport((int) date('Y') + 1);

        self::assertStringNotContainsString('Cleared', $report);
        self::assertStringNotContainsString('could not be removed', $report);
    }

    public function testGeneratorReportsAFailedRemoval(): void
    {
        $year = (int) date('Y') + 1;
        $this->bookEveryStandardHoliday($year);
        $this->calendar->delete_answer = false;

        $report = $this->generatedReport($year);

        self::assertStringContainsString('9 bookings could not be removed because the calendar did not respond; try again from the Holidays page.', $report);
        self::assertCount(9, $this->rows('SELECT 1 FROM spaces_bookings WHERE slot_key IS NOT NULL'));
    }

    /* -------------------------------------------------------------- rout_holidays */

    public function testTheSweepReadsOnlyNotDeletedHolidaysFromTodayOnward(): void
    {
        $desk = $this->desk('0101', 'A');
        $future  = $this->workday(5);
        $removed = $this->workday(6);
        $past    = date('Y-m-d', strtotime('-7 days'));
        foreach ([$future => 0, $removed => 1, $past => 0] as $date => $deleted) {
            $this->db->insert('INSERT INTO spaces_holidays (date, deleted) VALUES (:d, :x)', ['d' => $date, 'x' => $deleted]);
            $this->deskBooking($desk, 7, $date);
        }

        $this->sweep();

        self::assertSame(
            [[$future, 'canceled'], [$removed, 'booked'], [$past, 'booked']],
            array_map(static fn (array $r): array => [substr((string) $r['starts_at'], 0, 10), $r['status']], $this->rows('SELECT starts_at, status FROM spaces_bookings ORDER BY spaces_bookings_id'))
        );
    }

    public function testTheSweepClearsEveryFutureHoliday(): void
    {
        $desk = $this->desk('0101', 'A');
        foreach ([$this->workday(5), $this->workday(9)] as $date) {
            $this->db->insert('INSERT INTO spaces_holidays (date, deleted) VALUES (:d, 0)', ['d' => $date]);
            $this->deskBooking($desk, 7, $date);
        }

        $this->sweep();

        self::assertSame([], $this->rows('SELECT 1 FROM spaces_bookings WHERE slot_key IS NOT NULL'));
    }

    public function testTheSweepShowsASuccessMessageWhenSomethingWasCleared(): void
    {
        $day = $this->workday(5);
        $this->db->insert('INSERT INTO spaces_holidays (date, deleted) VALUES (:d, 0)', ['d' => $day]);
        foreach (['A', 'B', 'C'] as $n => $letter) {
            $this->deskBooking($this->desk('0101', $letter), 7 + $n, $day);
        }
        (new OffSite($this->db))->save(20, 20, $day, 'Annapolis', null, null);

        $this->sweep();

        self::assertStringContainsString('Cleared 3 desk bookings and 1 off-site entry from holiday dates.', $this->core->message['success'] ?? '');
        self::assertArrayNotHasKey('error', $this->core->message);
    }

    public function testTheSweepShowsAnErrorMessageWhenSomethingFailed(): void
    {
        $day = $this->workday(5);
        $this->db->insert('INSERT INTO spaces_holidays (date, deleted) VALUES (:d, 0)', ['d' => $day]);
        $this->deskBooking($this->desk('0101', 'A'), 7, $day);
        $this->deskBooking($this->desk('0101', 'B'), 8, $day);
        $this->calendar->delete_answer = false;

        $this->sweep();

        self::assertStringContainsString('2 bookings could not be removed', $this->core->message['error'] ?? '');
        self::assertArrayNotHasKey('success', $this->core->message);
    }

    public function testTheSweepShowsNoMessageWhenNothingWasClearedOrFailed(): void
    {
        $this->db->insert('INSERT INTO spaces_holidays (date, deleted) VALUES (:d, 0)', ['d' => $this->workday(5)]);

        $this->sweep();

        self::assertSame([], $this->core->message);
    }

    public function testTheIntroSaysBookingsAreRemoved(): void
    {
        $module = $this->getMockBuilder(Spaces::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['module_simplecrud'])
            ->getMock();
        $module->expects($this->once())->method('module_simplecrud')->with('holidays')->willReturn('<div class="sc-list"><h1>Holidays</h1></div>');
        $this->copyHarnessInto($module);
        $module->is_admin = true;

        $html = $module->rout_holidays();

        self::assertStringContainsString('any bookings already on it are removed', $html);
    }

    /* ------------------------------------------------------------- helpers */

    /** One booking on each of $year's nine standard holidays. */
    private function bookEveryStandardHoliday(int $year): void
    {
        $desk = $this->desk('0101', 'A');
        foreach (Holidays::standard($year) as $date) {
            $this->deskBooking($desk, 7, $date);
        }
    }

    /**
     * What generate_standard_holidays() reports, every holiday ticked
     * (HolidayChoiceTest covers the picking itself). A stub Core catches
     * post_save_action(), whose real body ends in header() and exit.
     */
    private function generatedReport(int $year): string
    {
        $core = $this->createStub(Core::class);
        $core->db     = $this->db;
        $core->config = $this->core->config;
        $report = null;
        $core->method('post_save_action')->willReturnCallback(function ($ok, $error) use (&$report): void {
            $report = $ok ?? $error;
        });
        $this->spaces->core = $core;
        $this->spaces->is_admin = true;

        $this->spaces->generate_standard_holidays([], [
            'holiday_year' => $year,
            'holidays'     => array_keys(Holidays::standard($year)),
        ]);

        return (string) $report;
    }

    /** rout_holidays()' sweep, without SimpleCRUD's list around it. */
    private function sweep(): void
    {
        (new ReflectionMethod(Spaces::class, 'sweep_future_holidays'))->invoke($this->spaces);
    }

    /** Every property the harness set on its Spaces, onto a partial mock of one. */
    private function copyHarnessInto(Spaces $module): void
    {
        for ($class = new ReflectionClass(Spaces::class); $class !== false; $class = $class->getParentClass()) {
            foreach ($class->getProperties() as $property) {
                if ($property->isStatic() || !$property->isInitialized($this->spaces)) {
                    continue;
                }
                $property->setValue($module, $property->getValue($this->spaces));
            }
        }
    }
}
