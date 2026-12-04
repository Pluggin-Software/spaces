<?php
declare(strict_types=1);

namespace estuaries_modules\Spaces\Tests;

use estuaries_modules\Spaces\RoomBookings;
use estuaries_modules\Spaces\Tests\Support\RecordingCalendar;
use estuaries_modules\Spaces\Tests\Support\SpacesHarness;
use PHPUnit\Framework\TestCase;

/**
 * Room windows (Task 9): the window rules, the overlap, the smaller-id
 * claim, approval per room, guests, cancel, move, approve and deny, and the
 * lists the Rooms and Approvals screens read. Every fixture is a real row
 * in the harness's SQLite database; the calendar is the harness's
 * RecordingCalendar, so nothing here can reach Google.
 */
final class RoomBookingsTest extends TestCase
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

    private function me(): array
    {
        return ['user_id' => 28, 'users_external_id' => null];
    }

    /* ------------------------------------------------------- brief's tests */

    public function testAnOverlapIsRefusedAndBackToBackIsNot(): void
    {
        $room = $this->room('Chesapeake Room');
        $day  = $this->workday(7);
        $rb   = $this->roomBookings();
        $me   = ['user_id' => 28, 'users_external_id' => null];

        $first = $rb->book($room, $me, 28, "$day 09:00:00", "$day 10:00:00", 'Planning');
        self::assertTrue($first['ok']);
        self::assertSame('booked', $first['status']);

        $clash = $rb->book($room, ['user_id' => 30, 'users_external_id' => null], 30, "$day 09:45:00", "$day 10:30:00", '');
        self::assertFalse($clash['ok']);
        self::assertSame('Chesapeake Room is booked for some of that time. Pick another room or other times.', $clash['message']);

        self::assertTrue($rb->book($room, $me, 28, "$day 10:00:00", "$day 11:00:00", '')['ok'], 'back to back does not clash');
    }

    public function testTheSmallerIdWinsARace(): void
    {
        $room = $this->room('Chesapeake Room');
        $day  = $this->workday(7);
        foreach ([1, 2] as $id) {
            $this->db->exec("INSERT INTO spaces_bookings (spaces_bookings_id, spaces_id, user_id, submitter_user_id, starts_at, ends_at, status)
                             VALUES ($id, {$room['spaces_id']}, 28, 28, '$day 09:00:00', '$day 10:00:00', 'booked')");
        }
        $rb = $this->roomBookings();
        self::assertTrue($rb->claim_wins(1, $room['spaces_id'], "$day 09:00:00", "$day 10:00:00"));
        self::assertFalse($rb->claim_wins(2, $room['spaces_id'], "$day 09:00:00", "$day 10:00:00"));
    }

    public function testApprovalFollowsTheRoomsSetting(): void
    {
        $day  = $this->workday(7);
        $next = date('Y-m-d', strtotime("$day +1 day"));
        self::assertFalse(RoomBookings::needs_approval('never', "$day 17:00:00", "$next 09:00:00"));
        self::assertTrue(RoomBookings::needs_approval('always', "$day 09:00:00", "$day 10:00:00"));
        self::assertFalse(RoomBookings::needs_approval('overnight', "$day 09:00:00", "$day 17:00:00"));
        self::assertFalse(RoomBookings::needs_approval('overnight', "$day 23:00:00", "$next 00:00:00"), 'ending at midnight is not overnight');
        self::assertTrue(RoomBookings::needs_approval('overnight', "$day 17:00:00", "$next 09:00:00"));
    }

    public function testAPendingBookingHoldsTheRoomAndADeniedOneFreesIt(): void
    {
        $room = $this->room('Board Room', ['approval' => 'always']);
        $day  = $this->workday(7);
        $rb   = $this->roomBookings();
        $held = $rb->book($room, ['user_id' => 28, 'users_external_id' => null], 28, "$day 09:00:00", "$day 10:00:00", '');
        self::assertSame('pending', $held['status']);
        self::assertCount(1, $rb->busy([$room['spaces_id']], "$day 09:00:00", "$day 10:00:00"));
        self::assertTrue($rb->deny($held['id'], 40, 'Board meets then'));
        self::assertSame([], $rb->busy([$room['spaces_id']], "$day 09:00:00", "$day 10:00:00"));
        self::assertSame([['status' => 'denied', 'deny_reason' => 'Board meets then', 'approved_by' => 40]],
            $this->rows('SELECT status, deny_reason, approved_by FROM spaces_bookings'));
        self::assertSame([], $this->calendar->calls, 'a room with no calendar never reaches the calendar');
    }

    public function testAGuestBookingHasNoUserIdAndNamesItsSubmitter(): void
    {
        $room = $this->room('Chesapeake Room');
        $day  = $this->workday(7);
        $r = $this->roomBookings()->book($room, ['user_id' => null, 'users_external_id' => 5], 28, "$day 13:00:00", "$day 14:00:00", 'Visitor');
        self::assertSame([['user_id' => null, 'users_external_id' => 5, 'submitter_user_id' => 28]],
            $this->rows('SELECT user_id, users_external_id, submitter_user_id FROM spaces_bookings WHERE spaces_bookings_id = :id', ['id' => $r['id']]));
    }

    public function testAWindowOffTheQuarterHourIsRefused(): void
    {
        $day = $this->workday(7);
        self::assertSame('Pick a start and end time on the quarter hour.', RoomBookings::window($day, '09:10', $day, '10:00')['message']);
    }

    public function testGoogleRefusingTheEventBooksNothing(): void
    {
        $room = $this->room('Chesapeake Room', ['google_calendar_id' => 'rooms@example.test']);
        $this->calendar->next_create = false;
        $r = $this->roomBookings()->book($room, ['user_id' => 28, 'users_external_id' => null], 28, $this->workday(7) . ' 09:00:00', $this->workday(7) . ' 10:00:00', '');
        self::assertFalse($r['ok']);
        self::assertSame([], $this->rows("SELECT 1 FROM spaces_bookings WHERE status IN ('booked','pending')"));
    }

    /* -------------------------------------------------------------- window */

    public function testAWindowOnTheQuarterHourComesBackAsTimestamps(): void
    {
        $day  = $this->workday(7);
        $next = date('Y-m-d', strtotime("$day +1 day"));

        self::assertSame(
            ['ok' => true, 'from' => "$day 09:45:00", 'to' => "$next 08:15:00"],
            RoomBookings::window($day, '09:45', $next, '08:15')
        );
    }

    public function testAWindowThatEndsBeforeItStartsIsRefused(): void
    {
        $day = $this->workday(7);

        self::assertSame('The end has to come after the start.', RoomBookings::window($day, '10:00', $day, '10:00')['message']);
        self::assertSame('The end has to come after the start.', RoomBookings::window($day, '10:00', $day, '09:00')['message']);
    }

    public function testAWindowOfThirtyDaysIsTheMost(): void
    {
        $day     = $this->workday(7);
        $thirty  = date('Y-m-d', strtotime("$day +30 days"));

        self::assertTrue(RoomBookings::window($day, '09:00', $thirty, '09:00')['ok']);
        self::assertSame(
            'A room can be booked for up to 30 days at a time.',
            RoomBookings::window($day, '09:00', $thirty, '09:15')['message']
        );
    }

    public function testAWindowThatIsNotADateOrTimeIsRefused(): void
    {
        $day = $this->workday(7);
        $msg = 'Pick a start and end time on the quarter hour.';

        self::assertSame($msg, RoomBookings::window('', '09:00', $day, '10:00')['message']);
        self::assertSame($msg, RoomBookings::window($day, '9am', $day, '10:00')['message']);
        self::assertSame($msg, RoomBookings::window($day, '24:00', $day, '10:00')['message']);
        self::assertSame($msg, RoomBookings::window(substr($day, 0, 5) . '02-30', '09:00', $day, '10:00')['message']);
    }

    /* ---------------------------------------------------------------- book */

    public function testTheLostRacePathCancelsItsOwnClaimAndSaysTheRoomIsTaken(): void
    {
        $room = $this->room('Chesapeake Room', ['google_calendar_id' => 'rooms@example.test']);
        $day  = $this->workday(7);

        //A rival request books the same window between our busy() check and
        //our INSERT: the trigger slips its row in first, so it takes the
        //smaller id — what AUTO_INCREMENT does for the request that got there
        //first on MySQL.
        $this->db->exec("CREATE TRIGGER rival BEFORE INSERT ON spaces_bookings
                          WHEN NEW.google_event_id LIKE 'claim:%'
                          BEGIN
                            INSERT INTO spaces_bookings (spaces_id, user_id, submitter_user_id, starts_at, ends_at, status, google_event_id)
                            VALUES (NEW.spaces_id, 30, 30, '$day 09:30:00', '$day 10:30:00', 'booked', 'ev-rival');
                          END");

        $r = $this->roomBookings()->book($room, $this->me(), 28, "$day 09:00:00", "$day 10:00:00", '');

        self::assertSame(['ok' => false, 'message' => 'Chesapeake Room is booked for some of that time. Pick another room or other times.'], $r);
        self::assertSame(
            [['user_id' => 30, 'status' => 'booked', 'google_event_id' => 'ev-rival'], ['user_id' => 28, 'status' => 'canceled', 'google_event_id' => null]],
            $this->rows('SELECT user_id, status, google_event_id FROM spaces_bookings ORDER BY spaces_bookings_id')
        );
        self::assertSame([], $this->calendar->calls, 'the loser never makes an event');
    }

    public function testABookingMakesATimedEventOnTheRoomsCalendarAndKeepsItsId(): void
    {
        $room = $this->room('Chesapeake Room', ['google_calendar_id' => 'rooms@example.test']);
        $day  = $this->workday(7);
        $this->calendar->next_create = 'ev-room';

        $r = $this->roomBookings()->book($room, $this->me(), 28, "$day 09:00:00", "$day 10:00:00", 'Planning');

        self::assertSame(['ok' => true, 'id' => $r['id'], 'status' => 'booked'], $r);
        self::assertSame(
            [['action' => 'create', 'args' => ['rooms@example.test', 'Kevin Bruce has Chesapeake Room', "$day 09:00:00", "$day 10:00:00", 'Planning', false]]],
            $this->calendar->calls
        );
        self::assertSame(
            [['google_event_id' => 'ev-room', 'reason' => 'Planning', 'slot_key' => null, 'status' => 'booked']],
            $this->rows('SELECT google_event_id, reason, slot_key, status FROM spaces_bookings')
        );
    }

    public function testWithNoCalendarTheBookingSavesWithNoEvent(): void
    {
        $room = $this->room('Chesapeake Room');
        $day  = $this->workday(7);

        self::assertTrue($this->roomBookings()->book($room, $this->me(), 28, "$day 09:00:00", "$day 10:00:00", '')['ok']);
        self::assertSame([['google_event_id' => null]], $this->rows('SELECT google_event_id FROM spaces_bookings'));
        self::assertSame([], $this->calendar->calls);
    }

    public function testADeskARemovedRoomOrNoRoomIsNotBooked(): void
    {
        $day   = $this->workday(7);
        $rb    = $this->roomBookings();
        $msg   = 'That room could not be found. Reload the page and try again.';

        self::assertSame($msg, $rb->book($this->desk('0101', 'A'), $this->me(), 28, "$day 09:00:00", "$day 10:00:00", '')['message']);
        self::assertSame($msg, $rb->book($this->room('Old Room', ['deleted' => 1]), $this->me(), 28, "$day 09:00:00", "$day 10:00:00", '')['message']);
        self::assertSame($msg, $rb->book(['spaces_id' => 999], $this->me(), 28, "$day 09:00:00", "$day 10:00:00", '')['message']);
        self::assertSame([], $this->rows('SELECT 1 FROM spaces_bookings'));
    }

    public function testApprovalIsReadFromTheSavedRoomNotTheOneHandedIn(): void
    {
        $room = $this->room('Board Room', ['approval' => 'always']);
        $day  = $this->workday(7);

        $r = $this->roomBookings()->book(['approval' => 'never'] + $room, $this->me(), 28, "$day 09:00:00", "$day 10:00:00", '');

        self::assertSame('pending', $r['status']);
    }

    public function testAnApproverBookingSkipsApproval(): void
    {
        $room = $this->room('Board Room', ['approval' => 'always']);
        $day  = $this->workday(7);

        $r = $this->roomBookings()->book($room, $this->me(), 28, "$day 09:00:00", "$day 10:00:00", '', true);

        self::assertSame('booked', $r['status']);
    }

    public function testAnOvernightWindowOnAnOvernightRoomWaitsAndSaysSoOnTheCalendar(): void
    {
        $room = $this->room('Lab', ['approval' => 'overnight', 'google_calendar_id' => 'lab@example.test']);
        $day  = $this->workday(7);
        $next = date('Y-m-d', strtotime("$day +1 day"));

        $r = $this->roomBookings()->book($room, $this->me(), 28, "$day 17:00:00", "$next 09:00:00", '');

        self::assertSame('pending', $r['status']);
        self::assertSame('Kevin Bruce has Lab (pending approval)', $this->calendar->calls[0]['args'][1]);
    }

    public function testACanceledOrDeniedBookingDoesNotHoldTheRoom(): void
    {
        $room = $this->room('Chesapeake Room');
        $day  = $this->workday(7);
        foreach (['canceled', 'denied'] as $status) {
            $this->db->exec("INSERT INTO spaces_bookings (spaces_id, user_id, submitter_user_id, starts_at, ends_at, status)
                             VALUES ({$room['spaces_id']}, 30, 30, '$day 09:00:00', '$day 10:00:00', '$status')");
        }
        $this->db->exec("INSERT INTO spaces_bookings (spaces_id, user_id, submitter_user_id, starts_at, ends_at, status, deleted)
                         VALUES ({$room['spaces_id']}, 30, 30, '$day 09:00:00', '$day 10:00:00', 'booked', 1)");

        self::assertTrue($this->roomBookings()->book($room, $this->me(), 28, "$day 09:00:00", "$day 10:00:00", '')['ok']);
    }

    /* --------------------------------------------------------------- title */

    public function testTheTitleMarksAGuest(): void
    {
        $this->db->exec("INSERT INTO users_external (users_external_id, username, user_email) VALUES (5, 'Jane Doe', 'jane@example.test')");
        $room = $this->room('Chesapeake Room', ['google_calendar_id' => 'rooms@example.test']);
        $day  = $this->workday(7);

        $this->roomBookings()->book($room, ['user_id' => null, 'users_external_id' => 5], 28, "$day 13:00:00", "$day 14:00:00", '');

        self::assertSame('Jane Doe (guest) has Chesapeake Room', $this->calendar->calls[0]['args'][1]);
        self::assertSame('Someone has Chesapeake Room', $this->roomBookings()->title(['user_id' => 77, 'name' => 'Chesapeake Room']));
    }

    /* -------------------------------------------------------------- cancel */

    public function testCancelDeletesTheEventThenCancels(): void
    {
        $room = $this->room('Chesapeake Room', ['google_calendar_id' => 'rooms@example.test']);
        $day  = $this->workday(7);
        $rb   = $this->roomBookings();
        $id   = $rb->book($room, $this->me(), 28, "$day 09:00:00", "$day 10:00:00", '')['id'];

        self::assertTrue($rb->cancel($id));
        self::assertSame(['action' => 'delete', 'args' => ['rooms@example.test', 'ev-1']], $this->calendar->calls[1]);
        self::assertSame([['status' => 'canceled', 'google_event_id' => null]], $this->rows('SELECT status, google_event_id FROM spaces_bookings'));
        self::assertFalse($rb->cancel($id), 'already canceled');
    }

    public function testCancelChangesNothingWhenTheCalendarRefuses(): void
    {
        $room = $this->room('Chesapeake Room', ['google_calendar_id' => 'rooms@example.test']);
        $day  = $this->workday(7);
        $rb   = $this->roomBookings();
        $id   = $rb->book($room, $this->me(), 28, "$day 09:00:00", "$day 10:00:00", '')['id'];
        $this->calendar->delete_answer = false;

        self::assertFalse($rb->cancel($id));
        self::assertSame([['status' => 'booked', 'google_event_id' => 'ev-1']], $this->rows('SELECT status, google_event_id FROM spaces_bookings'));
    }

    /* ---------------------------------------------------------------- move */

    public function testMoveRefusesAClashAllowsItsOwnOldTimeAndMovesTheEvent(): void
    {
        $room = $this->room('Chesapeake Room', ['google_calendar_id' => 'rooms@example.test']);
        $day  = $this->workday(7);
        $rb   = $this->roomBookings();
        $mine = $rb->book($room, $this->me(), 28, "$day 09:00:00", "$day 10:00:00", 'Planning')['id'];
        $rb->book($room, ['user_id' => 30, 'users_external_id' => null], 30, "$day 11:00:00", "$day 12:00:00", '');

        self::assertFalse($rb->move($mine, "$day 10:30:00", "$day 11:30:00"));
        self::assertTrue($rb->move($mine, "$day 09:30:00", "$day 10:30:00"), 'overlapping its own old time is fine');

        self::assertSame(
            ['action' => 'update', 'args' => ['rooms@example.test', 'ev-1', 'Kevin Bruce has Chesapeake Room', "$day 09:30:00", "$day 10:30:00", 'Planning', false]],
            end($this->calendar->calls)
        );
        self::assertSame(
            [['starts_at' => "$day 09:30:00", 'ends_at' => "$day 10:30:00"]],
            $this->rows('SELECT starts_at, ends_at FROM spaces_bookings WHERE spaces_bookings_id = :id', ['id' => $mine])
        );
    }

    public function testAMoveThatLosesARaceStepsBack(): void
    {
        $room = $this->room('Chesapeake Room');
        $day  = $this->workday(7);
        $rb   = $this->roomBookings();
        $mine = $rb->book($room, $this->me(), 28, "$day 09:00:00", "$day 10:00:00", '')['id'];

        //Someone books the new window between the move's check and its write.
        $this->db->exec("CREATE TRIGGER rival AFTER UPDATE OF starts_at ON spaces_bookings
                          WHEN NOT EXISTS (SELECT 1 FROM spaces_bookings WHERE user_id = 30)
                          BEGIN
                            INSERT INTO spaces_bookings (spaces_id, user_id, submitter_user_id, starts_at, ends_at, status)
                            VALUES (NEW.spaces_id, 30, 30, '$day 14:00:00', '$day 15:00:00', 'booked');
                          END");

        self::assertFalse($rb->move($mine, "$day 14:00:00", "$day 15:00:00"));
        self::assertSame(
            [['starts_at' => "$day 09:00:00", 'ends_at' => "$day 10:00:00"]],
            $this->rows('SELECT starts_at, ends_at FROM spaces_bookings WHERE spaces_bookings_id = :id', ['id' => $mine])
        );
    }

    /* ------------------------------------------------------ approve / deny */

    public function testApproveBooksItAndTheEventLosesPendingApproval(): void
    {
        $room = $this->room('Board Room', ['approval' => 'always', 'google_calendar_id' => 'board@example.test']);
        $day  = $this->workday(7);
        $rb   = $this->roomBookings();
        $id   = $rb->book($room, $this->me(), 28, "$day 09:00:00", "$day 10:00:00", 'Budget')['id'];

        self::assertTrue($rb->approve($id, 40));
        self::assertSame([['status' => 'booked', 'approved_by' => 40]], $this->rows('SELECT status, approved_by FROM spaces_bookings'));
        self::assertSame(
            ['action' => 'update', 'args' => ['board@example.test', 'ev-1', 'Kevin Bruce has Board Room', "$day 09:00:00", "$day 10:00:00", 'Budget', false]],
            end($this->calendar->calls)
        );
        self::assertFalse($rb->approve($id, 40), 'only a pending booking is approved');
        self::assertFalse($rb->deny($id, 40, 'no'), 'only a pending booking is denied');
    }

    public function testDenyDeletesTheEventAndAStubbornCalendarLeavesItPending(): void
    {
        $room = $this->room('Board Room', ['approval' => 'always', 'google_calendar_id' => 'board@example.test']);
        $day  = $this->workday(7);
        $rb   = $this->roomBookings();
        $id   = $rb->book($room, $this->me(), 28, "$day 09:00:00", "$day 10:00:00", '')['id'];

        $this->calendar->delete_answer = false;
        self::assertFalse($rb->deny($id, 40, 'Busy'));
        self::assertSame([['status' => 'pending']], $this->rows('SELECT status FROM spaces_bookings'));

        $this->calendar->delete_answer = true;
        self::assertTrue($rb->deny($id, 40, 'Busy'));
        self::assertSame([['status' => 'denied', 'google_event_id' => null]], $this->rows('SELECT status, google_event_id FROM spaces_bookings'));
    }

    /* ------------------------------------------------------------- reading */

    public function testPendingListsOldestStartFirstWithItsClashes(): void
    {
        $board = $this->room('Board Room', ['approval' => 'always']);
        $day   = $this->workday(7);
        $rb    = $this->roomBookings();

        $later   = $rb->book($board, $this->me(), 28, "$day 13:00:00", "$day 14:00:00", '')['id'];
        $earlier = $rb->book($board, $this->me(), 28, "$day 09:00:00", "$day 10:00:00", '')['id'];
        //an approver's own booking over the later one
        $this->db->exec("INSERT INTO spaces_bookings (spaces_id, user_id, submitter_user_id, starts_at, ends_at, status)
                         VALUES ({$board['spaces_id']}, 30, 30, '$day 13:30:00', '$day 14:30:00', 'booked')");

        $pending = $rb->pending();

        self::assertSame([$earlier, $later], array_map(static fn ($r) => (int) $r['spaces_bookings_id'], $pending));
        self::assertSame([0, 1], array_column($pending, 'clashes'));
        self::assertSame('Board Room', $pending[0]['name']);
    }

    public function testDayListsEachRoomsLiveBookingsWithAnEmptyListForAFreeRoom(): void
    {
        $a   = $this->room('A Room');
        $b   = $this->room('B Room');
        $day = $this->workday(7);
        $prev = date('Y-m-d', strtotime("$day -1 day"));
        $rb  = $this->roomBookings();

        $rb->book($a, $this->me(), 28, "$day 09:00:00", "$day 10:00:00", '');
        $rb->book($a, $this->me(), 28, "$prev 20:00:00", "$day 08:00:00", '');   //runs into the day
        $rb->book($a, $this->me(), 28, "$prev 08:00:00", "$prev 09:00:00", ''); //the day before

        $out = $rb->day([$a['spaces_id'], $b['spaces_id']], $day);

        self::assertSame([$a['spaces_id'], $b['spaces_id']], array_keys($out));
        self::assertSame(["$prev 20:00:00", "$day 09:00:00"], array_column($out[$a['spaces_id']], 'starts_at'));
        self::assertSame([], $out[$b['spaces_id']]);
    }

    public function testUpcomingIsMineAndMyGuestsSoonestFirst(): void
    {
        $this->db->exec("INSERT INTO users_external (users_external_id, username, user_email) VALUES (5, 'Jane Doe', 'jane@example.test')");
        $room = $this->room('Chesapeake Room');
        $day  = $this->workday(7);
        $rb   = $this->roomBookings();

        $rb->book($room, $this->me(), 28, "$day 13:00:00", "$day 14:00:00", '');
        $rb->book($room, ['user_id' => null, 'users_external_id' => 5], 28, "$day 09:00:00", "$day 10:00:00", '');
        $rb->book($room, ['user_id' => 30, 'users_external_id' => null], 30, "$day 15:00:00", "$day 16:00:00", '');
        $past = $rb->book($room, $this->me(), 28, "$day 07:00:00", "$day 08:00:00", '');
        self::assertTrue($past['ok']);

        $out = $rb->upcoming(28, 8, "$day 08:00:00");

        self::assertFalse($out['more']);
        self::assertSame(["$day 09:00:00", "$day 13:00:00"], array_column($out['rows'], 'starts_at'));
        self::assertSame(['Jane Doe', ''], array_column($out['rows'], 'guest'));
        self::assertSame('Chesapeake Room', $out['rows'][0]['name']);

        $one = $rb->upcoming(28, 1, "$day 08:00:00");
        self::assertTrue($one['more']);
        self::assertCount(1, $one['rows']);
    }

    public function testGetIsNullForADeskDay(): void
    {
        $desk = $this->desk('0101', 'A');
        $id   = $this->deskBooking($desk, 28, $this->workday(7));

        self::assertNull($this->roomBookings()->get($id));
        self::assertFalse($this->roomBookings()->cancel($id), 'a desk day is not a room booking to cancel');
    }
}
