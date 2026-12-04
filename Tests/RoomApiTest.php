<?php
declare(strict_types=1);

namespace estuaries_modules\Spaces\Tests;

use estuaries_modules\Spaces\RoomApi;
use estuaries_modules\Spaces\Tests\Support\RecordingCalendar;
use estuaries_modules\Spaces\Tests\Support\SpacesHarness;
use PHPUnit\Framework\TestCase;

/**
 * The room API Meetings calls in place of Checkout's (Task 9): which rooms
 * are offered, their busy blocks, and booking, moving and releasing one.
 * Always built with the harness's RecordingCalendar, never GoogleCalendar.
 */
final class RoomApiTest extends TestCase
{
    use SpacesHarness;

    private RecordingCalendar $calendar;

    protected function setUp(): void
    {
        $this->setUpSpaces(28, [3, 901]);
        $this->person(28, 'Kevin', 'Bruce');
        $this->person(30, 'Ada', 'Lovelace');

        $calendar = $this->spaces->calendar_override;
        self::assertInstanceOf(RecordingCalendar::class, $calendar);
        $this->calendar = $calendar;
    }

    protected function tearDown(): void
    {
        $this->tearDownSpaces();
    }

    private function api(): RoomApi
    {
        return new RoomApi($this->core, $this->calendar);
    }

    public function testFreeRoomsLeavesOutBusyRemovedDeskAndAlwaysRoomsAndKeepsAnOvernightRoomForADay(): void
    {
        $day   = $this->workday(7);
        $busy  = $this->room('Busy Room');
        $this->room('Gone Room', ['deleted' => 1]);
        $this->desk('0101', 'A');
        $this->room('Board Room', ['approval' => 'always']);
        $lab   = $this->room('Lab', ['approval' => 'overnight']);
        $quiet = $this->room('Quiet Room');

        $this->roomBookings()->book($busy, ['user_id' => 30, 'users_external_id' => null], 30, "$day 09:00:00", "$day 10:00:00", '');

        self::assertSame(
            [['spaces_id' => $lab['spaces_id'], 'name' => 'Lab'], ['spaces_id' => $quiet['spaces_id'], 'name' => 'Quiet Room']],
            $this->api()->free_rooms("$day 09:30:00", "$day 10:30:00")
        );
    }

    public function testFreeRoomsLeavesOutAnOvernightRoomForAnOvernightWindow(): void
    {
        $day  = $this->workday(7);
        $next = date('Y-m-d', strtotime("$day +1 day"));
        $this->room('Lab', ['approval' => 'overnight']);

        self::assertSame([], $this->api()->free_rooms("$day 17:00:00", "$next 09:00:00"));
    }

    public function testRoomBusyListsEveryBookableRoomWithItsBlocks(): void
    {
        $day   = $this->workday(7);
        $busy  = $this->room('Busy Room');
        $free  = $this->room('Free Room');
        $this->room('Board Room', ['approval' => 'always']);
        $this->room('Gone Room', ['deleted' => 1]);

        $this->roomBookings()->book($busy, ['user_id' => 30, 'users_external_id' => null], 30, "$day 09:00:00", "$day 10:00:00", '');
        $this->roomBookings()->book($busy, ['user_id' => 30, 'users_external_id' => null], 30, "$day 16:00:00", "$day 17:00:00", '');

        self::assertSame(
            [$busy['spaces_id'] => [["$day 09:00:00", "$day 10:00:00"]], $free['spaces_id'] => []],
            $this->api()->room_busy("$day 08:00:00", "$day 12:00:00")
        );
    }

    public function testBookRoomAnswersAnIdAndBooksIt(): void
    {
        $day  = $this->workday(7);
        $room = $this->room('Chesapeake Room', ['google_calendar_id' => 'rooms@example.test']);

        $id = $this->api()->book_room($room['spaces_id'], 28, "$day 09:00:00", "$day 10:00:00", 'Staff meeting');

        self::assertIsInt($id);
        self::assertSame(
            [['spaces_bookings_id' => $id, 'user_id' => 28, 'submitter_user_id' => 28, 'status' => 'booked', 'google_event_id' => 'ev-1', 'reason' => 'Staff meeting']],
            $this->rows('SELECT spaces_bookings_id, user_id, submitter_user_id, status, google_event_id, reason FROM spaces_bookings')
        );
    }

    public function testBookRoomAnswersNullForATakenWindowAnApprovalRoomOrNotARoom(): void
    {
        $day   = $this->workday(7);
        $room  = $this->room('Chesapeake Room');
        $board = $this->room('Board Room', ['approval' => 'always']);
        $desk  = $this->desk('0101', 'A');
        $api   = $this->api();

        self::assertNotNull($api->book_room($room['spaces_id'], 28, "$day 09:00:00", "$day 10:00:00", ''));
        self::assertNull($api->book_room($room['spaces_id'], 30, "$day 09:30:00", "$day 10:30:00", ''));
        self::assertNull($api->book_room($board['spaces_id'], 28, "$day 09:00:00", "$day 10:00:00", ''));
        self::assertNull($api->book_room($desk['spaces_id'], 28, "$day 09:00:00", "$day 10:00:00", ''));
        self::assertSame(1, (int) $this->rows('SELECT COUNT(*) AS c FROM spaces_bookings')[0]['c'], 'nothing pending was left behind');
    }

    public function testMoveBookingRefusesAClashAndAllowsItsOwnOldTime(): void
    {
        $day  = $this->workday(7);
        $room = $this->room('Chesapeake Room');
        $api  = $this->api();
        $mine = (int) $api->book_room($room['spaces_id'], 28, "$day 09:00:00", "$day 10:00:00", '');
        $api->book_room($room['spaces_id'], 30, "$day 11:00:00", "$day 12:00:00", '');

        self::assertFalse($api->move_booking($mine, "$day 10:45:00", "$day 11:15:00"));
        self::assertTrue($api->move_booking($mine, "$day 09:15:00", "$day 10:15:00"));
        self::assertSame(
            [['starts_at' => "$day 09:15:00", 'ends_at' => "$day 10:15:00"]],
            $this->rows('SELECT starts_at, ends_at FROM spaces_bookings WHERE spaces_bookings_id = :id', ['id' => $mine])
        );
    }

    public function testMoveBookingWillNotMoveIntoAWindowNeedingApproval(): void
    {
        $day  = $this->workday(7);
        $next = date('Y-m-d', strtotime("$day +1 day"));
        $lab  = $this->room('Lab', ['approval' => 'overnight']);
        $api  = $this->api();
        $id   = (int) $api->book_room($lab['spaces_id'], 28, "$day 09:00:00", "$day 10:00:00", '');

        self::assertFalse($api->move_booking($id, "$day 17:00:00", "$next 09:00:00"));
    }

    public function testReleaseBookingCancelsAndDeletesTheEvent(): void
    {
        $day  = $this->workday(7);
        $room = $this->room('Chesapeake Room', ['google_calendar_id' => 'rooms@example.test']);
        $api  = $this->api();
        $id   = (int) $api->book_room($room['spaces_id'], 28, "$day 09:00:00", "$day 10:00:00", '');

        self::assertTrue($api->release_booking($id));
        self::assertSame(['action' => 'delete', 'args' => ['rooms@example.test', 'ev-1']], end($this->calendar->calls));
        self::assertSame([['status' => 'canceled']], $this->rows('SELECT status FROM spaces_bookings'));
        self::assertSame([], $api->room_busy("$day 09:00:00", "$day 10:00:00")[$room['spaces_id']]);
    }

    public function testReleaseBookingFreesTheRoomEvenWhenTheCalendarRefuses(): void
    {
        $day  = $this->workday(7);
        $room = $this->room('Chesapeake Room', ['google_calendar_id' => 'rooms@example.test']);
        $api  = $this->api();
        $id   = (int) $api->book_room($room['spaces_id'], 28, "$day 09:00:00", "$day 10:00:00", '');
        $this->calendar->delete_answer = false;

        self::assertTrue($api->release_booking($id));
        self::assertSame([['status' => 'canceled']], $this->rows('SELECT status FROM spaces_bookings'));
        self::assertSame(['Spaces' => 'release', 'orphaned_calendar_event' => 'ev-1'], unserialize($this->rows('SELECT message FROM core_logger')[0]['message']));
    }

    public function testBookRoomRefusesABackwardsOrOverlongWindow(): void
    {
        $day  = $this->workday(7);
        $room = $this->room('Chesapeake Room');
        $api  = $this->api();

        self::assertNull($api->book_room($room['spaces_id'], 28, "$day 10:00:00", "$day 09:00:00", ''));
        self::assertNull($api->book_room($room['spaces_id'], 28, "$day 09:00:00", date('Y-m-d', strtotime("$day +31 days")) . ' 09:00:00', ''));
        self::assertSame([], $this->rows('SELECT 1 FROM spaces_bookings'));
    }

    public function testABookingStillMovesAfterItsRoomIsSwitchedToApproval(): void
    {
        $day  = $this->workday(7);
        $room = $this->room('Chesapeake Room');
        $api  = $this->api();
        $id   = (int) $api->book_room($room['spaces_id'], 28, "$day 09:00:00", "$day 10:00:00", '');
        $this->db->exec("UPDATE spaces SET approval = 'always' WHERE spaces_id = {$room['spaces_id']}");

        self::assertTrue($api->move_booking($id, "$day 11:00:00", "$day 12:00:00"), 'the move adds no need for approval it did not already have');
        self::assertNull($api->book_room($room['spaces_id'], 28, "$day 13:00:00", "$day 14:00:00", ''), 'but nothing new is booked there');
    }
}
