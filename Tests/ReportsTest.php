<?php
declare(strict_types=1);

namespace estuaries_modules\Spaces\Tests;

use estuaries_modules\Spaces\Reports;
use estuaries_modules\Spaces\Tests\Support\SpacesSchema;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakeDB;
use Tests\Support\SqliteDB;

/**
 * Spaces Reports (1.0.0, moved from Desk Reservations 1.15.0/1.16.0): the
 * desk side of the numbers behind the Reports page — how full the office
 * is and how often each person is in or off-site. The room side (usage per
 * room, counted in the office's and a person's own report, and in the CSV)
 * is RoomReportsTest's.
 */
final class ReportsTest extends TestCase
{
    private FakeDB $db;

    protected function setUp(): void
    {
        $this->db = new FakeDB();
    }

    private static function day(string $d): \DateTimeImmutable
    {
        return new \DateTimeImmutable($d);
    }

    public static function presets(): array
    {
        return [
            'this month'       => ['month', '2030-02-12', '2030-02-01', '2030-02-28'],
            'last month'       => ['last_month', '2030-01-05', '2029-12-01', '2029-12-31'],
            'fiscal year, fall' => ['fy', '2030-11-20', '2030-07-01', '2031-06-30'],
            'fiscal year, spring' => ['fy', '2030-03-01', '2029-07-01', '2030-06-30'],
            'last fiscal year' => ['last_fy', '2030-11-20', '2029-07-01', '2030-06-30'],
            'calendar year'    => ['cy', '2030-11-20', '2030-01-01', '2030-12-31'],
            'unknown is fy'    => ['nonsense', '2030-11-20', '2030-07-01', '2031-06-30'],
        ];
    }

    #[DataProvider('presets')]
    public function testPresetsComputeTheirRange(string $name, string $today, string $from, string $to): void
    {
        self::assertSame(['from' => $from, 'to' => $to], Reports::preset($name, self::day($today)));
    }

    public function testASiteWhoseYearStartsInOctober(): void
    {
        self::assertSame(['from' => '2029-10-01', 'to' => '2030-09-30'], Reports::preset('fy', self::day('2030-09-30'), 10));
        self::assertSame(['from' => '2028-10-01', 'to' => '2029-09-30'], Reports::preset('last_fy', self::day('2030-09-30'), 10));
    }

    public function testAnAdminDefaultsToTheOfficeThisFiscalYear(): void
    {
        $f = (new Reports($this->db))->filters([], self::day('2030-11-20'), true, 7);

        self::assertSame(['2030-07-01', '2031-06-30', '2030-11-20', 'fy', 0, null], [$f['from'], $f['to'], $f['through'], $f['preset'], $f['person'], $f['note']]);
        self::assertSame('month', $f['by']);
    }

    public function testAnAdminMayNameAnyone(): void
    {
        self::assertSame(3, (new Reports($this->db))->filters(['person' => '3'], self::day('2030-11-20'), true, 7)['person']);
    }

    public function testAnyoneElseAlwaysGetsTheirOwnAndIsToldWhenTheyAskedForMore(): void
    {
        $r = new Reports($this->db);

        $own = $r->filters([], self::day('2030-11-20'), false, 7);
        self::assertSame([7, null], [$own['person'], $own['note']]);

        foreach ([['person' => '0'], ['person' => '3']] as $asked) {
            $f = $r->filters($asked, self::day('2030-11-20'), false, 7);
            self::assertSame(7, $f['person']);
            self::assertSame(Reports::STAFF_ONLY_NOTE, $f['note']);
        }
    }

    public function testFromAndToWinOverNoPresetAndAreChecked(): void
    {
        $r = new Reports($this->db);

        $f = $r->filters(['from' => '2030-03-02', 'to' => '2030-04-15'], self::day('2030-11-20'), true, 7);
        self::assertSame(['2030-03-02', '2030-04-15', '2030-04-15', '', 'week'], [$f['from'], $f['to'], $f['through'], $f['preset'], $f['by']]);

        $swapped = $r->filters(['from' => '2030-04-15', 'to' => '2030-03-02'], self::day('2030-11-20'), true, 7);
        self::assertSame(['2030-03-02', '2030-04-15'], [$swapped['from'], $swapped['to']]);

        $bad = $r->filters(['from' => 'yesterday', 'to' => '2030-13-40'], self::day('2030-11-20'), true, 7);
        self::assertSame('fy', $bad['preset'], 'unreadable dates fall back to the default');

        //Capped ending at THROUGH (min(to, today)), not at To itself: to here
        //is 2030-12-31 but today is 2030-11-20, so through is 2030-11-20 and
        //the cap counts 1,100 days back from there, not from 2030-12-31.
        //2030-11-20 minus 1,099 days (1,100 counting both ends) is
        //2027-11-17 — verified with PHP's own DateTimeImmutable::modify(),
        //not by hand.
        $long = $r->filters(['from' => '2020-01-01', 'to' => '2030-12-31'], self::day('2030-11-20'), true, 7);
        self::assertSame('2027-11-17', $long['from'], 'capped at 1,100 days counting back from THROUGH, not from To');
    }

    public function testAFarFutureToDoesNotPushFromPastTodayAndLeavesToAsGiven(): void
    {
        $r = new Reports($this->db);

        //Before the fix, the cap measured back from To (2099-12-31), so From
        //landed decades in the future and through < from — a silently empty
        //report. The cap must measure back from THROUGH (min(to, today) =
        //2030-11-20 here) instead, and To is kept exactly as asked.
        $f = $r->filters(['from' => '2020-01-01', 'to' => '2099-12-31'], self::day('2030-11-20'), true, 7);

        self::assertSame('2027-11-17', $f['from'], 'capped back from through (2030-11-20), not from the far-future to');
        self::assertSame('2099-12-31', $f['to'], 'to is kept as given');
        self::assertSame('2030-11-20', $f['through']);
    }

    public function testAPresetWinsOverFromAndTo(): void
    {
        $f = (new Reports($this->db))->filters(['preset' => 'cy', 'from' => '2030-03-02', 'to' => '2030-04-15'], self::day('2030-11-20'), true, 7);

        self::assertSame(['2030-01-01', '2030-12-31'], [$f['from'], $f['to']]);
    }

    public function testOfficeDaysAreWeekdaysWithoutHolidaysThroughToday(): void
    {
        $this->db->answerByQuery(['FROM spaces_holidays' => [['date' => '2030-01-09']]]);
        $r = new Reports($this->db);
        // Mon 2030-01-07 .. Sun 2030-01-13, today Fri 2030-01-11
        $f = $r->filters(['from' => '2030-01-07', 'to' => '2030-01-13'], self::day('2030-01-11'), true, 7);

        self::assertSame(['2030-01-07', '2030-01-08', '2030-01-10', '2030-01-11'], $r->office_days($f));
        $q = $this->db->callsTo('select')[0];
        self::assertStringContainsString('deleted = 0', $q['query']);
        self::assertSame(['from' => '2030-01-07', 'through' => '2030-01-11'], $q['params']);
    }

    public function testARangeEntirelyInTheFutureHasNoOfficeDays(): void
    {
        $r = new Reports($this->db);
        $f = $r->filters(['from' => '2030-02-01', 'to' => '2030-02-28'], self::day('2030-01-11'), true, 7);

        self::assertSame([], $r->office_days($f));
        self::assertSame([], $this->db->callsTo('select'), 'nothing to ask');
    }

    private function fixture(): Reports
    {
        $this->db->answerByQuery([
            'FROM spaces_holidays' => [['date' => '2030-01-09']],
            "FROM spaces WHERE kind = 'desk'" => [
                ['spaces_id' => 1, 'room_number' => '0101', 'desk_number' => 'A', 'deleted' => 0],
                ['spaces_id' => 2, 'room_number' => '0101', 'desk_number' => 'B', 'deleted' => 0],
                ['spaces_id' => 3, 'room_number' => '0102', 'desk_number' => 'A', 'deleted' => 0],
            ],
            'FROM spaces_offsite' => [
                ['user_id' => 8, 'date' => '2030-01-08', 'location' => 'Annapolis', 'desk_from' => null, 'desk_to' => null],
                ['user_id' => 7, 'date' => '2030-01-11', 'location' => 'Home', 'desk_from' => null, 'desk_to' => null],
                ['user_id' => 7, 'date' => '2030-01-12', 'location' => 'Weekend', 'desk_from' => null, 'desk_to' => null],
            ],
            'FROM spaces_bookings b' => [
                ['spaces_id' => 1, 'user_id' => 7, 'users_external_id' => null, 'submitter_user_id' => 7, 'starts_at' => '2030-01-07 00:00:00'],
                ['spaces_id' => 2, 'user_id' => 8, 'users_external_id' => null, 'submitter_user_id' => 8, 'starts_at' => '2030-01-07 00:00:00'],
                ['spaces_id' => 1, 'user_id' => 7, 'users_external_id' => null, 'submitter_user_id' => 7, 'starts_at' => '2030-01-08 00:00:00'],
                ['spaces_id' => 2, 'user_id' => 7, 'users_external_id' => null, 'submitter_user_id' => 7, 'starts_at' => '2030-01-08 00:00:00'],
                ['spaces_id' => 2, 'user_id' => 8, 'users_external_id' => null, 'submitter_user_id' => 8, 'starts_at' => '2030-01-09 00:00:00'],
                ['spaces_id' => 1, 'user_id' => 7, 'users_external_id' => null, 'submitter_user_id' => 7, 'starts_at' => '2030-01-10 00:00:00'],
                ['spaces_id' => 3, 'user_id' => null, 'users_external_id' => 5, 'submitter_user_id' => 8, 'starts_at' => '2030-01-10 00:00:00'],
            ],
        ]);

        return new Reports($this->db);
    }

    private function week(Reports $r): array
    {
        return $r->filters(['from' => '2030-01-07', 'to' => '2030-01-11'], self::day('2030-01-11'), true, 7);
    }

    public static function person_name(int $user_id, ?int $guest_id): string
    {
        return $guest_id ? "Guest {$guest_id}" : "Person {$user_id}";
    }

    public function testTheOfficeHeadline(): void
    {
        $r = $this->fixture();
        $o = $r->office($this->week($r), [self::class, 'person_name']);

        // desks booked per office day: Mon 2, Tue 2, Thu 2, Fri 0 → 6 / 4 = 1.5 of 3 = 50%
        self::assertSame([4, 3, 1.5, 50], [$o['office_days'], $o['desks'], $o['avg'], $o['pct']]);
        self::assertSame(['date' => '2030-01-07', 'count' => 2], $o['busiest'], 'first of the tied days');
        self::assertSame(2, $o['people_in'], 'staff only; the guest is not a person');
        self::assertSame(2, $o['offsite_days'], 'Tue and Fri; Saturday is not an office day');
    }

    public function testTheOfficeSeries(): void
    {
        $r = $this->fixture();
        $o = $r->office($this->week($r), [self::class, 'person_name']);

        self::assertSame([['label' => 'Jan 7', 'key' => '2030-01-07', 'avg' => 1.5, 'days' => 4]], $o['by_period'], 'by week: a 5-day range');
        self::assertSame(['Mon' => 2.0, 'Tue' => 2.0, 'Wed' => 0.0, 'Thu' => 2.0, 'Fri' => 0.0], array_column($o['by_weekday'], 'avg', 'label'));
        self::assertSame([
            ['desk' => '0101-A', 'days' => 3, 'pct' => 75],
            ['desk' => '0101-B', 'days' => 2, 'pct' => 50],
            ['desk' => '0102-A', 'days' => 1, 'pct' => 25],
        ], $o['by_desk']);
        self::assertSame([['label' => 'Jan 7', 'key' => '2030-01-07', 'count' => 2]], $o['offsite_by_period']);
    }

    public function testThePeopleTableAndGuests(): void
    {
        $r = $this->fixture();
        $o = $r->office($this->week($r), [self::class, 'person_name']);

        self::assertSame([
            ['user_id' => 7, 'name' => 'Person 7', 'days_in' => 3, 'offsite' => 1, 'guests_booked' => 0],
            ['user_id' => 8, 'name' => 'Person 8', 'days_in' => 1, 'offsite' => 1, 'guests_booked' => 1],
        ], $o['people'], 'two desks on Tuesday are one day in; Wednesday is a holiday');
        self::assertSame(1, $o['guests'], 'guest-days');
    }

    public function testOnePersonsReport(): void
    {
        $r = $this->fixture();
        $p = $r->person($this->week($r), 7);

        self::assertSame([4, 3, 75, 1], [$p['office_days'], $p['days_in'], $p['pct'], $p['offsite_days']]);
        self::assertSame(['Mon', 'Tue', 'Thu'], $p['usual']);
        self::assertSame(['desk' => '0101-A', 'days' => 3], $p['desk']);
        self::assertSame([['label' => 'Jan 7', 'key' => '2030-01-07', 'in' => 3, 'offsite' => 1]], $p['by_period']);
        self::assertSame(['Mon' => [1, 0], 'Tue' => [1, 0], 'Wed' => [0, 0], 'Thu' => [1, 0], 'Fri' => [0, 1]],
            array_map(fn ($w) => [$w['in'], $w['offsite']], array_column($p['by_weekday'], null, 'label')));
        self::assertSame(['2030-01-11', '2030-01-10', '2030-01-08', '2030-01-07'], array_column($p['days'], 'date'), 'newest first, office days only');
        self::assertSame(['', 'Home'], [$p['days'][0]['desk'], $p['days'][0]['place']]);
        self::assertSame('0101-A, 0101-B', $p['days'][2]['desk'], 'both desks of a whole office');
        self::assertSame([], $p['rooms'], 'no room bookings in this fixture');
    }

    public function testAnEmptyRangeHasZerosNotErrors(): void
    {
        $r = new Reports($this->db);
        $f = $r->filters(['from' => '2030-02-01', 'to' => '2030-02-28'], self::day('2030-01-11'), true, 7);

        self::assertSame([0, 0.0, 0, null], [($o = $r->office($f, [self::class, 'person_name']))['office_days'], $o['avg'], $o['pct'], $o['busiest']]);
        self::assertSame([0, 0, []], [($p = $r->person($f, 7))['days_in'], $p['pct'], $p['usual']]);
    }

    public function testTheLoadersReadOnlyTheRangeOfLiveDeskBookings(): void
    {
        $r = $this->fixture();
        $r->office($this->week($r), [self::class, 'person_name']);

        //A canceled desk day clears its slot_key, so "slot_key IS NOT NULL"
        //is what keeps a canceled booking from ever being counted here —
        //there is no separate status filter to ask of a desk day.
        $q = array_values(array_filter($this->db->callsTo('select'), fn ($c) => str_contains($c['query'], 'FROM spaces_bookings b')))[0];
        self::assertStringContainsString('b.slot_key IS NOT NULL', $q['query']);
        self::assertSame(['from' => '2030-01-07', 'through_next' => '2030-01-12'], $q['params']);
    }

    public function testOfficeIgnoresBookingsOnDeletedDesks(): void
    {
        // The existing fixture's desks 1-3, plus a fourth, deleted, with one
        // booking on it (Thu 2030-01-10, user 8): office()'s headline and
        // by_desk must come out exactly as the original fixture's (the
        // deleted desk contributes nothing), while person(8) still counts
        // that day in and still shows the desk's label.
        $this->db->answerByQuery([
            'FROM spaces_holidays' => [['date' => '2030-01-09']],
            "FROM spaces WHERE kind = 'desk'" => [
                ['spaces_id' => 1, 'room_number' => '0101', 'desk_number' => 'A', 'deleted' => 0],
                ['spaces_id' => 2, 'room_number' => '0101', 'desk_number' => 'B', 'deleted' => 0],
                ['spaces_id' => 3, 'room_number' => '0102', 'desk_number' => 'A', 'deleted' => 0],
                ['spaces_id' => 4, 'room_number' => '0103', 'desk_number' => 'A', 'deleted' => 1],
            ],
            'FROM spaces_offsite' => [],
            'FROM spaces_bookings b' => [
                ['spaces_id' => 1, 'user_id' => 7, 'users_external_id' => null, 'submitter_user_id' => 7, 'starts_at' => '2030-01-07 00:00:00'],
                ['spaces_id' => 2, 'user_id' => 8, 'users_external_id' => null, 'submitter_user_id' => 8, 'starts_at' => '2030-01-07 00:00:00'],
                ['spaces_id' => 1, 'user_id' => 7, 'users_external_id' => null, 'submitter_user_id' => 7, 'starts_at' => '2030-01-08 00:00:00'],
                ['spaces_id' => 2, 'user_id' => 7, 'users_external_id' => null, 'submitter_user_id' => 7, 'starts_at' => '2030-01-08 00:00:00'],
                ['spaces_id' => 1, 'user_id' => 7, 'users_external_id' => null, 'submitter_user_id' => 7, 'starts_at' => '2030-01-10 00:00:00'],
                ['spaces_id' => 3, 'user_id' => null, 'users_external_id' => 5, 'submitter_user_id' => 8, 'starts_at' => '2030-01-10 00:00:00'],
                ['spaces_id' => 4, 'user_id' => 8, 'users_external_id' => null, 'submitter_user_id' => 8, 'starts_at' => '2030-01-10 00:00:00'],
            ],
        ]);
        $r = new Reports($this->db);
        $f = $r->filters(['from' => '2030-01-07', 'to' => '2030-01-11'], self::day('2030-01-11'), true, 7);

        $o = $r->office($f, [self::class, 'person_name']);
        self::assertSame([1.5, 50], [$o['avg'], $o['pct']], 'the deleted desk is not counted');
        self::assertSame(['date' => '2030-01-07', 'count' => 2], $o['busiest']);
        self::assertSame([
            ['desk' => '0101-A', 'days' => 3, 'pct' => 75],
            ['desk' => '0101-B', 'days' => 2, 'pct' => 50],
            ['desk' => '0102-A', 'days' => 1, 'pct' => 25],
        ], $o['by_desk'], 'the deleted desk does not appear at all');

        $p = $r->person($f, 8);
        $row = array_values(array_filter($p['days'], static fn ($d) => $d['date'] === '2030-01-10'))[0];
        self::assertSame('0103-A', $row['desk'], "a person's own day still counts and labels a deleted desk");
    }

    /**
     * A desk booking with all three identifying columns at 0/null — never
     * written by real code (DeskBookings::claim() always sets a
     * submitter), but bookings()/csv_rows() must not trust that, the same
     * guard DeskBookings::upcoming() already carries: "(user_id > 0 OR
     * users_external_id > 0 OR submitter_user_id > 0)" (restored from Desk
     * Reservations' own Reports.php, where it read the same way over its
     * single-table DeskReservations). Left uncounted, it would inflate the
     * office's total/avg/pct/busiest/by_desk and people_in while never
     * appearing in the People list (user_id <= 0 is dropped there too) or
     * the CSV. A real booking on another desk, the same day, still counts.
     *
     * Over a real SQLite database, not FakeDB: FakeDB answers every select
     * from its canned fixture regardless of the WHERE clause, so a fixture
     * row cannot prove the SQL guard actually filters anything out — only
     * a real engine evaluating "NULL > 0 OR 0 > 0 OR 0 > 0" as false can.
     */
    public function testANobodysDeskBookingCountsInNoDeskNumber(): void
    {
        $db = new SqliteDB();
        SpacesSchema::create($db);

        $db->exec("INSERT INTO spaces (kind, room_number, desk_number, deleted) VALUES ('desk', '0101', 'A', 0)");
        $db->exec("INSERT INTO spaces (kind, room_number, desk_number, deleted) VALUES ('desk', '0101', 'B', 0)");

        $db->exec("INSERT INTO spaces_bookings (spaces_id, user_id, submitter_user_id, users_external_id, starts_at, ends_at, status, slot_key)
                    VALUES (1, 7, 7, NULL, '2030-01-07 00:00:00', '2030-01-08 00:00:00', 'booked', '1:2030-01-07')");
        // Nobody's booking: every identifying column at 0/null.
        $db->exec("INSERT INTO spaces_bookings (spaces_id, user_id, submitter_user_id, users_external_id, starts_at, ends_at, status, slot_key)
                    VALUES (2, NULL, 0, NULL, '2030-01-07 00:00:00', '2030-01-08 00:00:00', 'booked', '2:2030-01-07')");

        $r = new Reports($db);
        $f = $r->filters(['from' => '2030-01-07', 'to' => '2030-01-07'], self::day('2030-01-07'), true, 7);

        $o = $r->office($f, [self::class, 'person_name']);
        self::assertSame([1, 1.0, 50], [$o['office_days'], $o['avg'], $o['pct']], "nobody's desk never inflates the day's total");
        self::assertSame(['date' => '2030-01-07', 'count' => 1], $o['busiest']);
        self::assertSame(1, $o['people_in'], 'the ghost owner never becomes a "person in"');
        self::assertSame(['0101-A' => 1, '0101-B' => 0], array_column($o['by_desk'], 'days', 'desk'));

        self::assertSame(
            [['2030-01-07', 'Mon', 'Person 7', 'Desk', '0101-A', '', '', 'Person 7']],
            $r->csv_rows($f, [self::class, 'person_name']),
            "nobody's row never reaches the CSV"
        );
    }

    public function testASubmitterStandsInForAnAbsentUserId(): void
    {
        $this->db->answerByQuery([
            'FROM spaces_holidays' => [],
            "FROM spaces WHERE kind = 'desk'" => [
                ['spaces_id' => 1, 'room_number' => '0101', 'desk_number' => 'A', 'deleted' => 0],
            ],
            'FROM spaces_offsite' => [],
            'FROM spaces_bookings b' => [
                ['spaces_id' => 1, 'user_id' => 0, 'users_external_id' => null, 'submitter_user_id' => 9, 'starts_at' => '2030-01-07 00:00:00'],
            ],
        ]);
        $r = new Reports($this->db);
        $f = $r->filters(['from' => '2030-01-07', 'to' => '2030-01-07'], self::day('2030-01-07'), true, 7);

        $o = $r->office($f, [self::class, 'person_name']);
        self::assertSame(
            [['user_id' => 9, 'name' => 'Person 9', 'days_in' => 1, 'offsite' => 0, 'guests_booked' => 0]],
            $o['people']
        );

        self::assertSame(1, $r->person($f, 9)['days_in']);
    }

    public function testMonthBucketingOverALongRange(): void
    {
        $this->db->answerByQuery([
            'FROM spaces_holidays' => [],
            "FROM spaces WHERE kind = 'desk'" => [
                ['spaces_id' => 1, 'room_number' => '0101', 'desk_number' => 'A', 'deleted' => 0],
            ],
            'FROM spaces_offsite' => [],
            'FROM spaces_bookings b' => [
                ['spaces_id' => 1, 'user_id' => 7, 'users_external_id' => null, 'submitter_user_id' => 7, 'starts_at' => '2030-01-07 00:00:00'],
                ['spaces_id' => 1, 'user_id' => 7, 'users_external_id' => null, 'submitter_user_id' => 7, 'starts_at' => '2030-03-04 00:00:00'],
            ],
        ]);
        $r = new Reports($this->db);
        $f = $r->filters(['from' => '2030-01-01', 'to' => '2030-04-30'], self::day('2030-04-30'), true, 7);
        self::assertSame('month', $f['by'], 'a 120-day range is over the 92-day week threshold');

        $o = $r->office($f, [self::class, 'person_name']);
        // Weekdays per month, counted by hand: Jan 2030 opens on a Tuesday (23
        // weekdays of 31 days), Feb opens on a Friday (28 days = exactly 4
        // weeks, 20 weekdays), Mar opens on a Friday (21 weekdays of 31 days),
        // Apr opens on a Monday (22 weekdays of 30 days).
        self::assertSame([
            ['label' => 'Jan 2030', 'key' => '2030-01', 'avg' => 0.0, 'days' => 23],
            ['label' => 'Feb 2030', 'key' => '2030-02', 'avg' => 0.0, 'days' => 20],
            ['label' => 'Mar 2030', 'key' => '2030-03', 'avg' => 0.0, 'days' => 21],
            ['label' => 'Apr 2030', 'key' => '2030-04', 'avg' => 0.0, 'days' => 22],
        ], $o['by_period']);
    }

    public function testOffSiteAndADeskTheSameDay(): void
    {
        $this->db->answerByQuery([
            'FROM spaces_holidays' => [],
            "FROM spaces WHERE kind = 'desk'" => [
                ['spaces_id' => 1, 'room_number' => '0101', 'desk_number' => 'A', 'deleted' => 0],
            ],
            'FROM spaces_offsite' => [
                ['user_id' => 7, 'date' => '2030-01-07', 'location' => 'Annapolis', 'desk_from' => '13:00', 'desk_to' => '16:30'],
            ],
            'FROM spaces_bookings b' => [
                ['spaces_id' => 1, 'user_id' => 7, 'users_external_id' => null, 'submitter_user_id' => 7, 'starts_at' => '2030-01-07 00:00:00'],
            ],
        ]);
        $r = new Reports($this->db);
        $f = $r->filters(['from' => '2030-01-07', 'to' => '2030-01-07'], self::day('2030-01-07'), true, 7);

        $p = $r->person($f, 7);
        self::assertSame([1, 1], [$p['days_in'], $p['offsite_days']], 'the day counts toward both');
        self::assertSame(
            ['desk' => '0101-A', 'place' => 'Annapolis', 'hours' => '1:00 PM to 4:30 PM'],
            ['desk' => $p['days'][0]['desk'], 'place' => $p['days'][0]['place'], 'hours' => $p['days'][0]['hours']]
        );
    }

    public function testTheCsvRowsForTheOffice(): void
    {
        $r = $this->fixture();
        $rows = $r->csv_rows($this->week($r), [self::class, 'person_name']);

        self::assertSame(['2030-01-07', 'Mon', 'Person 7', 'Desk', '0101-A', '', '', 'Person 7'], $rows[0]);
        self::assertContains(['2030-01-10', 'Thu', 'Guest 5 (guest)', 'Desk', '0102-A', '', '', 'Person 8'], $rows);
        self::assertContains(['2030-01-08', 'Tue', 'Person 8', 'Off-site', '', 'Annapolis', '', ''], $rows);
        self::assertNotContains('2030-01-09', array_column($rows, 0), 'the holiday is not an office day');
        self::assertNotContains('2030-01-12', array_column($rows, 0));
        self::assertCount(8, $rows, '7 desk rows on office days minus the holiday one = 6, plus 2 off-site; no rooms in this fixture');
    }

    public function testAPersonsCsvHoldsOnlyTheirRows(): void
    {
        $r = $this->fixture();
        $f = $r->filters(['from' => '2030-01-07', 'to' => '2030-01-11', 'person' => '7'], self::day('2030-01-11'), true, 7);

        self::assertSame(['Person 7'], array_values(array_unique(array_column($r->csv_rows($f, [self::class, 'person_name']), 2))));
    }

    public function testTheCsvGuardsFormulasAndCarriesTheBom(): void
    {
        $csv = Reports::csv(Reports::CSV_HEADER, [['2030-01-07', 'Mon', '=HYPERLINK("x")', 'Desk', '0101-A', '+1', '', '-2']]);

        self::assertStringStartsWith("\xEF\xBB\xBF" . 'Date,Weekday,Person,Type,Space,Place,Hours,"Booked by"', $csv);
        self::assertStringContainsString("\"'=HYPERLINK(\"\"x\"\")\"", $csv);
        self::assertStringContainsString(',+1,', $csv, 'a number is left alone');
    }
}
