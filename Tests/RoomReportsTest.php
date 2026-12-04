<?php
declare(strict_types=1);

namespace estuaries_modules\Spaces\Tests;

use estuaries_modules\Spaces\Reports;
use estuaries_modules\Spaces\Tests\Support\SpacesHarness;
use PHPUnit\Framework\TestCase;

/**
 * Reports gaining rooms (Task 12): how much each room is used, counted
 * alongside the desk side (ReportsTest's). Never a pending, denied or
 * canceled booking — only status = 'booked' is usage (root CLAUDE.md,
 * cross-task rule: a reports module must not count those as usage).
 *
 * Over the real SQLite harness (Tests\Support\SpacesHarness), not FakeDB:
 * rooms() and person()'s room list need a real JOIN against `spaces`, and
 * the window-clipping test needs a real row to clip.
 */
final class RoomReportsTest extends TestCase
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

    public function testABookingCrossingThePeriodsEndCountsOnlyItsHoursInside(): void
    {
        $room = $this->room('Board Room');
        $last = $this->workday(10);
        $next = date('Y-m-d', strtotime("$last +1 day"));
        $this->db->exec("INSERT INTO spaces_bookings (spaces_id, user_id, submitter_user_id, starts_at, ends_at, status)
                         VALUES ({$room['spaces_id']}, 28, 28, '$last 22:00:00', '$next 02:00:00', 'booked')");
        $out = (new Reports($this->db))->rooms(['from' => $this->workday(1), 'through' => $last]);
        self::assertSame(2.0, $out['rows'][0]['hours']);
    }

    public function testPendingDeniedAndCanceledRoomBookingsAreNeverUsage(): void
    {
        $room = $this->room('Board Room');
        $day  = $this->workday(2);

        $this->roomBooking($room, "$day 09:00:00", "$day 10:00:00", ['status' => 'pending']);
        $this->roomBooking($room, "$day 11:00:00", "$day 12:00:00", ['status' => 'denied']);
        $this->roomBooking($room, "$day 13:00:00", "$day 14:00:00", ['status' => 'canceled']);

        $out = (new Reports($this->db))->rooms(['from' => $this->workday(1), 'through' => $this->workday(5)]);

        self::assertSame([], $out['rows'], 'nothing here is usage');
        self::assertSame(0.0, $out['total_hours']);
    }

    public function testASoftDeletedBookedRoomBookingDoesNotCount(): void
    {
        $room = $this->room('Board Room');
        $day  = $this->workday(2);

        $this->roomBooking($room, "$day 09:00:00", "$day 10:00:00", ['status' => 'booked', 'deleted' => 1]);

        $out = (new Reports($this->db))->rooms(['from' => $this->workday(1), 'through' => $this->workday(5)]);

        self::assertSame([], $out['rows']);
    }

    public function testRoomsAggregateBookingsAndHoursAndSortByHoursDescending(): void
    {
        $board = $this->room('Board Room');
        $annex = $this->room('Annex');
        $day1  = $this->workday(2);
        $day2  = $this->workday(3);

        $this->roomBooking($board, "$day1 09:00:00", "$day1 10:00:00"); // 1h
        $this->roomBooking($board, "$day2 09:00:00", "$day2 10:30:00"); // 1.5h
        $this->roomBooking($annex, "$day1 13:00:00", "$day1 17:00:00"); // 4h

        $out = (new Reports($this->db))->rooms(['from' => $this->workday(1), 'through' => $this->workday(5)]);

        self::assertSame(['Annex', 'Board Room'], array_column($out['rows'], 'name'), 'busier room first');
        self::assertSame([4.0, 2.5], array_column($out['rows'], 'hours'));
        self::assertSame([1, 2], array_column($out['rows'], 'bookings'));
        self::assertSame(6.5, $out['total_hours']);
    }

    public function testBusiestDayIsTheDayWithTheMostHoursBooked(): void
    {
        $room = $this->room('Board Room');
        $light = $this->workday(2);
        $heavy = $this->workday(3);

        $this->roomBooking($room, "$light 09:00:00", "$light 10:00:00"); // 1h
        $this->roomBooking($room, "$heavy 09:00:00", "$heavy 13:00:00"); // 4h

        $out = (new Reports($this->db))->rooms(['from' => $this->workday(1), 'through' => $this->workday(5)]);

        self::assertSame(date('D M j, Y', strtotime($heavy)), $out['rows'][0]['busiest']);
    }

    public function testARoomNeverBookedInThePeriodIsNotListed(): void
    {
        $this->room('Empty Room');

        $out = (new Reports($this->db))->rooms(['from' => $this->workday(1), 'through' => $this->workday(5)]);

        self::assertSame([], $out['rows']);
    }

    public function testAPersonsReportListsOnlyTheirOwnBookedRoomBookingsNewestFirst(): void
    {
        $room = $this->room('Board Room');
        $day1 = $this->workday(2);
        $day2 = $this->workday(4);

        $this->roomBooking($room, "$day1 09:00:00", "$day1 10:30:00", ['user_id' => 28]);
        $this->roomBooking($room, "$day2 13:00:00", "$day2 14:00:00", ['user_id' => 28]);
        $this->roomBooking($room, "$day1 15:00:00", "$day1 16:00:00", ['user_id' => 30, 'submitter_user_id' => 30]);
        $this->roomBooking($room, "$day1 08:00:00", "$day1 09:00:00", ['user_id' => 28, 'status' => 'canceled']);

        $f = (new Reports($this->db))->filters(['from' => $this->workday(1), 'to' => $this->workday(5)], new \DateTimeImmutable($this->workday(5)), true, 28);
        $rooms = (new Reports($this->db))->person($f, 28)['rooms'];

        self::assertCount(2, $rooms, "28's two booked bookings, not person 30's and not the canceled one");
        self::assertSame([$day2, $day1], array_column($rooms, 'date'), 'newest first');
        self::assertSame('Board Room', $rooms[0]['room']);
        self::assertSame(['1:00 PM', '2:00 PM'], [$rooms[0]['from'], $rooms[0]['to']]);
    }

    public function testASomeoneWithoutTheAdminRoleAskingForTheOfficeGetsTheirOwnReportAndTheNote(): void
    {
        $this->actAs(30, [3, 901]);

        $html = $this->spaces->reports_content(['person' => '0']);

        self::assertStringContainsString('Your report', $html);
        self::assertStringContainsString(Reports::STAFF_ONLY_NOTE, $html);
        self::assertStringNotContainsString('id="es_sp_rep_people"', $html, 'no office People list');
        self::assertStringNotContainsString('id="es_sp_rep_rooms"', $html, 'no office Rooms list');
        self::assertStringContainsString('Your room bookings', $html);
    }

    public function testTheCsvHasRoomRowsWithTheirOwnHoursFormatAndStatusIsNeverUsage(): void
    {
        $room = $this->room('Board Room');
        //A past range: Reports::filters() (reached through reports_csv_body())
        //clamps `through` to today, so a future workday() range would read
        //back empty.
        $day  = $this->pastWorkday(2);

        $this->roomBooking($room, "$day 09:00:00", "$day 10:30:00", ['user_id' => 28]);
        $this->roomBooking($room, "$day 13:00:00", "$day 14:00:00", ['user_id' => 28, 'status' => 'pending']);

        $csv = $this->spaces->reports_csv_body(['from' => $this->pastWorkday(5), 'to' => $this->pastWorkday(1)]);

        //fputcsv() quotes any field holding a space (as "Desk hours" and
        //"Booked by" already do in the header; Reports::csv_cell() itself
        //only guards a leading formula character).
        self::assertStringContainsString('Room,"Board Room",,9:00–10:30', $csv['body'], 'the booked room row, with its plain (no AM/PM) hours range');
        self::assertStringContainsString($day . ',' . Reports::WEEKDAYS[(int) (new \DateTimeImmutable($day))->format('N')], $csv['body']);

        $rows = explode("\n", trim($csv['body']));
        self::assertCount(1, array_filter($rows, static fn (string $r): bool => str_contains($r, ',Room,')), 'the pending booking never appears — only the booked one does');
    }

    public function testTheOfficeReportsAdminSeesTheRoomsListAndItsChart(): void
    {
        $this->actAs(28, [3, 900]);
        $room = $this->room('Board Room');
        //Within the default fiscal-year-to-date range: reports_content([])
        //asks no range of its own, so Reports::filters() falls back to this
        //fiscal year through today.
        $day  = $this->pastWorkday(2);
        $this->roomBooking($room, "$day 09:00:00", "$day 10:00:00", ['user_id' => 28]);

        $html = $this->spaces->reports_content([]);

        self::assertStringContainsString('id="es_sp_rep_rooms"', $html);
        self::assertStringContainsString('Board Room', $html);
        self::assertStringContainsString('Hours by room', $html);
    }

    public function testTheRoomsAjaxListIsAdminOnly(): void
    {
        $this->actAs(30, [3, 901]);

        $refused = $this->spaces->ajax_reports_rooms([], []);

        self::assertStringContainsString('Spaces admins', $refused);
        self::assertStringNotContainsString('<table', $refused);
    }
}
