<?php
declare(strict_types=1);

namespace estuaries_modules\Spaces\Tests;

use estuaries_modules\Spaces\DeskBookings;
use estuaries_modules\Spaces\OffSite;
use estuaries_modules\Spaces\Tests\Support\RecordingCalendar;
use estuaries_modules\Spaces\Tests\Support\SpacesHarness;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A click on a desk, and the rules and claim behind it (Task 5), moved from
 * Desk Reservations: the booking half of DayFormAndBookingTest, the four
 * booking tests of CalendarSettingTest, and the booking tests of
 * OffSiteHandlersTest that drive add_room_reservation().
 *
 * Every fixture is a real row in the harness's SQLite database, so what
 * Desk Reservations pinned as SQL text against FakeDB is pinned here as
 * the rows that end up in spaces_bookings. The calendar is the harness's
 * RecordingCalendar throughout: nothing here can reach Google.
 */
final class DeskBookingTest extends TestCase
{
    use SpacesHarness;

    private RecordingCalendar $calendar;

    protected function setUp(): void
    {
        $this->setUpSpaces(28, [3, 901]);
        $this->person(28, 'Kevin', 'Bruce');
        $this->person(30, 'Ada', 'Lovelace');

        //A desk calendar is set, so a booking makes an event; with none
        //(testWithNoCalendar…) Google is never asked.
        $this->core->config['api']['reservations_calendar_id'] = 'cal-test';

        $calendar = $this->spaces->calendar_override;
        self::assertInstanceOf(RecordingCalendar::class, $calendar);
        $this->calendar = $calendar;
    }

    protected function tearDown(): void
    {
        $this->tearDownSpaces();
    }

    /* -------------------------------------------------------------- booking */

    public function testABookingClaimsTheDeskThenRecordsItsEvent(): void
    {
        $desk = $this->desk('0101', 'A');
        $day  = $this->workday(5);
        $this->calendar->next_create = 'ev-new';

        $out = $this->spaces->add_desk_booking([], ['spaces_id' => $desk['spaces_id'], 'date' => $day, 'add_reservation' => '1', 'user_id' => 28]);

        self::assertStringContainsString('Reservation Saved', $out);
        self::assertSame(
            [['spaces_id' => $desk['spaces_id'], 'user_id' => 28, 'status' => 'booked', 'slot_key' => $desk['spaces_id'] . ':' . $day,
              'google_event_id' => 'ev-new', 'starts_at' => "$day 00:00:00", 'ends_at' => date('Y-m-d', strtotime("$day +1 day")) . ' 00:00:00']],
            $this->rows('SELECT spaces_id, user_id, status, slot_key, google_event_id, starts_at, ends_at FROM spaces_bookings')
        );
    }

    public function testTheEventIsAnAllDayEventOnTheDeskCalendarNamedForThePerson(): void
    {
        $desk = $this->desk('0101', 'A');
        $day  = $this->workday(5);

        $this->book($desk, $day);

        self::assertSame(
            [['action' => 'create', 'args' => ['cal-test', 'Kevin B at desk 0101-A', $day, $day, '', true]]],
            $this->calendar->calls
        );
    }

    public function testTheSecondOfTwoClaimsOnOneDeskLoses(): void
    {
        $desk = $this->desk('0101', 'A');
        $day  = $this->workday(5);
        $bookings = $this->deskBookings();

        $first  = $bookings->claim($desk, ['user_id' => 28, 'users_external_id' => null], 28, $day);
        $second = $bookings->claim($desk, ['user_id' => 30, 'users_external_id' => null], 30, $day);

        self::assertIsInt($first);
        self::assertFalse($second);
        self::assertNull($this->db->error_array ?? null, 'INSERT IGNORE must not record a duplicate-key error');
    }

    public function testACanceledDayCanBeBookedAgain(): void
    {
        $desk = $this->desk('0101', 'A');
        $day  = $this->workday(5);
        $bookings = $this->deskBookings();
        $id = $bookings->claim($desk, ['user_id' => 28, 'users_external_id' => null], 28, $day);
        self::assertTrue($bookings->cancel($id));
        self::assertIsInt($bookings->claim($desk, ['user_id' => 30, 'users_external_id' => null], 30, $day));
    }

    public function testACalendarRefusalOnCancelChangesNothing(): void
    {
        $desk = $this->desk('0101', 'A');
        $day  = $this->workday(5);
        $bookings = $this->deskBookings();
        $id = $bookings->claim($desk, ['user_id' => 28, 'users_external_id' => null], 28, $day);
        $bookings->attach_event($id, 'ev-9');
        $this->calendar->delete_answer = false;
        self::assertFalse($bookings->cancel($id));
        self::assertSame('booked', $this->rows('SELECT status FROM spaces_bookings')[0]['status']);
    }

    /**
     * The race the polling could never close: both screens showed the desk
     * free, both clicked, the database kept the other claim. The loser gets
     * no calendar event and keeps whatever they had. The other claim is
     * simulated by a trigger that drops this one, as INSERT IGNORE would.
     */
    public function testALostClaimMakesNoEventAndKeepsTheOldBooking(): void
    {
        $a = $this->desk('0101', 'A');
        $b = $this->desk('0101', 'B');
        $day = $this->workday(5);
        $old = $this->deskBooking($b, 28, $day);
        $this->db->exec("CREATE TRIGGER lose_the_claim BEFORE INSERT ON spaces_bookings
                         WHEN NEW.google_event_id LIKE 'claim:%' BEGIN SELECT RAISE(IGNORE); END");

        $out = $this->book($a, $day);

        self::assertSame('Someone else booked that desk a moment ago. Pick another one.', $out['message']['text']);
        self::assertSame([], $this->calendar->calls);
        self::assertSame([['spaces_bookings_id' => $old, 'status' => 'booked']], $this->rows('SELECT spaces_bookings_id, status FROM spaces_bookings'));
    }

    public function testACalendarThatRefusesGivesTheDeskBack(): void
    {
        $desk = $this->desk('0101', 'A');
        $day  = $this->workday(5);
        $this->calendar->next_create = false;

        $out = $this->book($desk, $day);

        self::assertStringStartsWith('Reservation Failed', $out['message']['text']);
        self::assertSame(
            [['status' => 'canceled', 'slot_key' => null, 'google_event_id' => null]],
            $this->rows('SELECT status, slot_key, google_event_id FROM spaces_bookings'),
            'the claimed row is released'
        );
        self::assertNull($this->deskBookings()->refusal($desk, ['user_id' => 30], $day), 'and the desk is free again');
    }

    /**
     * Moving desks: the new one is claimed first, so a failure to release the
     * old one is undone rather than leaving two desks held.
     */
    public function testAMoveWhoseOldBookingCannotBeReleasedUndoesTheNewOne(): void
    {
        $a = $this->desk('0101', 'A');
        $b = $this->desk('0202', 'B');
        $day = $this->workday(5);
        $old = $this->deskBooking($b, 28, $day);
        $this->calendar->next_create = 'ev-new';
        $this->calendar->delete_answer = false;

        $out = $this->book($a, $day);

        self::assertStringStartsWith('Nothing Changed', $out['message']['text']);
        self::assertSame(
            [
                ['spaces_bookings_id' => $old, 'status' => 'booked'],
                ['spaces_bookings_id' => $old + 1, 'status' => 'canceled'],
            ],
            $this->rows('SELECT spaces_bookings_id, status FROM spaces_bookings ORDER BY spaces_bookings_id'),
            'only the new claim is released; the old booking stands'
        );

        //The new event would not go either: it is logged, not lost.
        $logged = $this->rows('SELECT message FROM core_logger');
        self::assertCount(1, $logged);
        self::assertSame(['Spaces' => 'release_claim', 'orphaned_calendar_event' => 'ev-new'], unserialize($logged[0]['message']));
    }

    public function testAMoveReleasesTheOldBooking(): void
    {
        $a = $this->desk('0101', 'A');
        $b = $this->desk('0202', 'B');
        $day = $this->workday(5);
        $old = $this->deskBooking($b, 28, $day, ['google_event_id' => 'ev-old']);

        $out = $this->book($a, $day);

        self::assertSame('Reservation Saved', $out['message']['text']);
        self::assertContains(['action' => 'delete', 'args' => ['cal-test', 'ev-old']], $this->calendar->calls);
        self::assertSame('canceled', $this->rows('SELECT status FROM spaces_bookings WHERE spaces_bookings_id = :id', ['id' => $old])[0]['status']);
    }

    public function testANewDeskReplacesTheDaysOtherBookingExceptTheWholeOfficesOtherDesk(): void
    {
        $a     = $this->desk('0101', 'A', ['can_reserve_whole_office' => 1]);
        $b     = $this->desk('0101', 'B', ['can_reserve_whole_office' => 1]);
        $other = $this->desk('0202', 'C');
        $day   = $this->workday(5);
        $kept  = $this->deskBooking($b, 28, $day);
        $moved = $this->deskBooking($other, 28, $day, ['google_event_id' => 'ev-other']);

        $out = $this->book($a, $day);

        self::assertSame('Reservation Saved', $out['message']['text']);
        self::assertSame(
            [
                ['spaces_bookings_id' => $kept, 'status' => 'booked'],
                ['spaces_bookings_id' => $moved, 'status' => 'canceled'],
                ['spaces_bookings_id' => $moved + 1, 'status' => 'booked'],
            ],
            $this->rows('SELECT spaces_bookings_id, status FROM spaces_bookings ORDER BY spaces_bookings_id')
        );
    }

    /* ------------------------------------------------------------- refusals */

    public function testAPastDayIsRefused(): void
    {
        $desk = $this->desk('0101', 'A');
        $yesterday = date('Y-m-d', strtotime('-1 day'));
        $held = $this->deskBooking($desk, 28, $yesterday);

        foreach ([true, false] as $add) {
            $out = $this->book($desk, $yesterday, $add);

            self::assertSame('That day has passed, so its bookings can no longer be changed.', $out['message']['text']);
        }

        self::assertSame([], $this->calendar->calls);
        self::assertSame([['spaces_bookings_id' => $held, 'status' => 'booked']], $this->rows('SELECT spaces_bookings_id, status FROM spaces_bookings'));
    }

    public function testAHolidayIsRefused(): void
    {
        $desk = $this->desk('0101', 'A');
        $day  = $this->workday(5);
        $this->db->insert('INSERT INTO spaces_holidays (date, deleted) VALUES (:d, 0)', ['d' => $day]);

        $this->assertRefusedAndNothingChanged($desk, $day, 'The office is closed that day.');
    }

    public function testSomeoneElsesAssignedDeskIsRefused(): void
    {
        $desk = $this->desk('0101', 'A', ['user_id' => 30]);

        $this->assertRefusedAndNothingChanged($desk, $this->workday(5), 'That desk is assigned to someone else.');
    }

    public function testSomeoneWithAnAssignedDeskBooksThatOne(): void
    {
        $theirs = $this->desk('0101', 'A', ['user_id' => 28]);
        $other  = $this->desk('0101', 'B');
        $day    = $this->workday(5);

        $this->assertRefusedAndNothingChanged($other, $day, 'They have an assigned desk, so that is the one to book.');

        self::assertSame('Reservation Saved', $this->book($theirs, $day)['message']['text']);
    }

    /**
     * Each of these is a desk the page draws greyed out. A refusal changes
     * nothing: no claim, no event, no booking released.
     *
     * @return array<string, array{\Closure, string}>
     */
    public static function refusals(): array
    {
        return [
            'already taken'       => [fn (self $t, array $desk, string $day) => $t->deskBooking($desk, 30, $day), 'Someone else booked that desk a moment ago. Pick another one.'],
            'a removed desk'      => [fn (self $t, array $desk) => $t->db->update('UPDATE spaces SET deleted = 1 WHERE spaces_id = :id', ['id' => $desk['spaces_id']]), 'That desk is no longer in use.'],
            'a role they lack'    => [fn (self $t, array $desk) => $t->db->update("UPDATE spaces SET roles = '900' WHERE spaces_id = :id", ['id' => $desk['spaces_id']]), "That desk isn't one you can book."],
        ];
    }

    #[DataProvider('refusals')]
    public function testARefusedBookingChangesNothing(\Closure $arrange, string $says): void
    {
        $desk = $this->desk('0101', 'A');
        $day  = $this->workday(5);
        $arrange($this, $desk, $day);

        $this->assertRefusedAndNothingChanged($desk, $day, $says);
    }

    public function testADeskAlreadyTheirsIsLeftAlone(): void
    {
        $desk = $this->desk('0101', 'A');
        $day  = $this->workday(5);
        $this->deskBooking($desk, 28, $day);

        $out = $this->book($desk, $day);

        self::assertSame('That desk is already booked for them.', $out['message']['text']);
        self::assertSame([], $this->calendar->calls);
        self::assertCount(1, $this->rows('SELECT 1 FROM spaces_bookings'));
    }

    public function testAnUnknownDeskSaysSo(): void
    {
        $room = $this->room('Board room');

        foreach ([['spaces_id' => 999], ['spaces_id' => $room['spaces_id']]] as $post) {
            $out = json_decode($this->spaces->add_desk_booking([], $post + ['date' => $this->workday(5), 'add_reservation' => '1', 'user_id' => 28]), true);

            self::assertSame('That desk could not be found. Reload the page and try again.', $out['message']['text']);
        }
    }

    /** may_use() is the gate: signed in but holding none of Spaces' roles books nothing. */
    public function testSomeoneWhoMayNotUseSpacesIsToldAndNothingIsWritten(): void
    {
        $desk = $this->desk('0101', 'A');
        $this->actAs(28, [3]);

        $out = json_decode($this->spaces->add_desk_booking([], ['spaces_id' => $desk['spaces_id'], 'date' => $this->workday(5), 'add_reservation' => '1', 'user_id' => 28]), true);

        self::assertArrayHasKey('signed_out', $out);
        self::assertStringContainsString('ask an administrator to grant it', $out['signed_out']);
        self::assertSame([], $this->rows('SELECT 1 FROM spaces_bookings'));
    }

    /* ----------------------------------------------------------- canceling */

    public function testACancelTheCalendarRefusesSaysSoAndKeepsTheRow(): void
    {
        $desk = $this->desk('0101', 'A');
        $day  = $this->workday(5);
        $this->deskBooking($desk, 28, $day);
        $this->calendar->delete_answer = false;

        $out = $this->book($desk, $day, false);

        self::assertSame('Reservation Not Removed: the desk calendar did not respond. Try again in a minute.', $out['message']['text']);
        self::assertSame([['status' => 'booked']], $this->rows('SELECT status FROM spaces_bookings'));
    }

    /** 164 Desk Reservations bookings from 2021-24 carry no event id; there is nothing to wait for. */
    public function testABookingWithNoEventIdCanStillBeCanceled(): void
    {
        $desk = $this->desk('0101', 'A');
        $day  = $this->workday(5);
        $this->deskBooking($desk, 28, $day, ['google_event_id' => null]);

        $out = $this->book($desk, $day, false);

        self::assertSame('Reservation Removed', $out['message']['text']);
        self::assertSame([], $this->calendar->calls);
        self::assertSame([['status' => 'canceled', 'slot_key' => null]], $this->rows('SELECT status, slot_key FROM spaces_bookings'));
    }

    /** A request that died between claim and event leaves a token, not an event. */
    public function testABookingLeftHoldingAClaimTokenCanBeCanceled(): void
    {
        $desk = $this->desk('0101', 'A');
        $day  = $this->workday(5);
        $this->deskBooking($desk, 28, $day, ['google_event_id' => 'claim:0123456789abcdef']);

        self::assertSame('Reservation Removed', $this->book($desk, $day, false)['message']['text']);
        self::assertSame([], $this->calendar->calls);
    }

    public function testACancelOfSomethingAlreadyGoneSaysSo(): void
    {
        $desk = $this->desk('0101', 'A');

        self::assertSame('That booking had already been removed.', $this->book($desk, $this->workday(5), false)['message']['text']);
    }

    /** Minor 5 (final review, Kevin 12-07): cancel is for the booking's own person, its submitter, or an admin. */
    public function testCancelingSomeoneElsesBookingLeavesItAlone(): void
    {
        $desk = $this->desk('0101', 'A');
        $day  = $this->workday(5);
        $this->deskBooking($desk, 30, $day);

        $out = $this->book($desk, $day, false, ['user_id' => 30]);

        self::assertSame('error', $out['message']['type']);
        self::assertSame([], $this->calendar->calls, 'nothing was released');
        self::assertSame([['status' => 'booked']], $this->rows('SELECT status FROM spaces_bookings'));
    }

    /** An admin may still cancel a colleague's booking (Minor 5). */
    public function testAnAdminMayStillCancelSomeoneElsesBooking(): void
    {
        $this->actAs(28, [3, 900]); // [Spaces] Admin
        $desk = $this->desk('0101', 'A');
        $day  = $this->workday(5);
        $this->deskBooking($desk, 30, $day, ['google_event_id' => null]);

        $out = $this->book($desk, $day, false, ['user_id' => 30]);

        self::assertSame('Reservation Removed', $out['message']['text']);
        self::assertSame([['status' => 'canceled', 'slot_key' => null]], $this->rows('SELECT status, slot_key FROM spaces_bookings'));
    }

    /** The strip's Cancel can be for a desk an admin has since removed. */
    public function testABookingOnARemovedDeskCanStillBeCanceled(): void
    {
        $desk = $this->desk('0101', 'A');
        $day  = $this->workday(5);
        $this->deskBooking($desk, 28, $day);
        $this->db->update('UPDATE spaces SET deleted = 1 WHERE spaces_id = :id', ['id' => $desk['spaces_id']]);

        self::assertSame('Reservation Removed', $this->book($desk, $day, false)['message']['text']);
    }

    /* ------------------------------------------------- nobody picked, guests */

    /**
     * A cleared "Who is this reservation for?" posts user_id ''. Desk
     * Reservations once saved that as user_id 0, a desk held by nobody; it
     * is the booker's.
     */
    public function testABookingForNobodyGoesToWhoeverMadeIt(): void
    {
        $desk = $this->desk('0101', 'A');

        $this->book($desk, $this->workday(5), true, ['user_id' => '']);

        self::assertSame([['user_id' => 28, 'submitter_user_id' => 28]], $this->rows('SELECT user_id, submitter_user_id FROM spaces_bookings'));
    }

    public function testAGuestBookingHasNoUserId(): void
    {
        $desk = $this->desk('0101', 'A');
        $day  = $this->workday(5);

        $out = $this->book($desk, $day, true, [
            'user_id'          => '',
            'user_other_email' => 'guest@example.org',
            'user_other_name'  => 'A Guest',
        ]);

        self::assertSame('Reservation Saved', $out['message']['text']);
        $guest = (int) $this->rows("SELECT users_external_id FROM users_external WHERE user_email = 'guest@example.org'")[0]['users_external_id'];
        self::assertSame(
            [['user_id' => null, 'users_external_id' => $guest, 'submitter_user_id' => 28]],
            $this->rows('SELECT user_id, users_external_id, submitter_user_id FROM spaces_bookings')
        );
        self::assertSame('A Guest (guest) at desk 0101-A', $this->calendar->calls[0]['args'][1]);
    }

    /* --------------------------------------------------------------- answer */

    /** A click answers JSON: what happened, on which day (the week itself comes with Task 6). */
    public function testAClickAnswersWithTheOutcomeAndTheDate(): void
    {
        $desk = $this->desk('0101', 'A');
        $day  = $this->workday(5);

        $answer = $this->book($desk, $day);

        self::assertSame(['text' => 'Reservation Saved', 'type' => 'success'], $answer['message']);
        self::assertSame($day, $answer['date']);
        self::assertArrayHasKey('table', $answer);
        self::assertArrayHasKey('strip', $answer);
    }

    /* ----------------------------------------------------- no calendar set */

    public function testWithNoCalendarABookingIsSavedWithNoEvent(): void
    {
        unset($this->core->config['api']);
        $desk = $this->desk('0101', 'A');

        $out = $this->book($desk, $this->workday(5));

        self::assertSame('Reservation Saved', $out['message']['text']);
        self::assertSame([], $this->calendar->calls);
        self::assertSame([['status' => 'booked', 'google_event_id' => null]], $this->rows('SELECT status, google_event_id FROM spaces_bookings'));
    }

    public function testWithNoCalendarACancelNeverAsksGoogle(): void
    {
        unset($this->core->config['api']);
        $desk = $this->desk('0101', 'A');
        $id   = $this->deskBooking($desk, 28, $this->workday(5), ['google_event_id' => 'abc']);

        self::assertTrue($this->deskBookings()->cancel($id));
        self::assertSame([], $this->calendar->calls);
    }

    public function testWithNoCalendarAClaimReleasedAfterARefusalAsksGoogleNothing(): void
    {
        unset($this->core->config['api']);
        $desk = $this->desk('0101', 'A');
        $bookings = $this->deskBookings();
        $id = $bookings->claim($desk, ['user_id' => 28], 28, $this->workday(5));

        $bookings->release_claim((int) $id, 'ev-left-behind');

        self::assertSame([], $this->calendar->calls);
        self::assertSame([], $this->rows('SELECT 1 FROM core_logger'), 'nothing to orphan with no calendar');
    }

    /* -------------------------------------------- off-site that day (1.14.0) */

    public function testBookingWhileOffSiteAsksForTheHoursFirstAndClaimsNothing(): void
    {
        $desk = $this->desk('0101', 'A');
        $day  = $this->workday(5);
        (new OffSite($this->db))->save(28, 28, $day, 'Annapolis', null, null);

        $answer = $this->book($desk, $day);

        self::assertArrayHasKey('need_hours', $answer);
        self::assertStringContainsString('id="es_sp_hours_form"', $answer['need_hours']);
        self::assertStringContainsString('value="08:00"', $answer['need_hours']);
        self::assertStringContainsString('data-spaces-id="' . $desk['spaces_id'] . '"', $answer['need_hours']);
        self::assertStringContainsString('Desk 0101-A', $answer['need_hours']);
        self::assertMatchesRegularExpression('/<form id="es_sp_hours_form"[^>]*\bmethod="post"/', $answer['need_hours']);
        self::assertSame([], $this->rows('SELECT 1 FROM spaces_bookings'));
    }

    public function testBadHoursAskAgainWithTheReason(): void
    {
        $desk = $this->desk('0101', 'A');
        $day  = $this->workday(5);
        (new OffSite($this->db))->save(28, 28, $day, 'Annapolis', null, null);

        $answer = $this->book($desk, $day, true, ['desk_from' => '17:00', 'desk_to' => '08:00']);

        self::assertStringContainsString('earlier', $answer['need_hours']);
    }

    public function testGoodHoursBookAndAreWrittenOntoTheEntry(): void
    {
        $desk = $this->desk('0101', 'A');
        $day  = $this->workday(5);
        (new OffSite($this->db))->save(28, 28, $day, 'Annapolis', null, null);

        $answer = $this->book($desk, $day, true, ['desk_from' => '13:00', 'desk_to' => '16:30']);

        self::assertSame('success', $answer['message']['type']);
        self::assertSame(['desk_from' => '13:00', 'desk_to' => '16:30'], $this->hours($day));
    }

    /**
     * Moving to a new desk while off-site with hours already saved books at
     * once, with no need_hours step, and keeps the saved hours (Kevin,
     * 2026-11-20).
     */
    public function testMovingDesksWhileOffSiteWithSavedHoursBooksWithoutAsking(): void
    {
        $a = $this->desk('0101', 'A');
        $b = $this->desk('0102', 'B');
        $day = $this->workday(5);
        (new OffSite($this->db))->save(28, 28, $day, 'Annapolis', '13:00', '16:30');
        $this->deskBooking($b, 28, $day);

        $answer = $this->book($a, $day);

        self::assertArrayNotHasKey('need_hours', $answer);
        self::assertSame('success', $answer['message']['type']);
        self::assertSame(['desk_from' => '13:00', 'desk_to' => '16:30'], $this->hours($day));
    }

    public function testTakingTheSecondDeskOfAWholeOfficeWhileOffSiteKeepsSavedHours(): void
    {
        $a = $this->desk('0101', 'A', ['can_reserve_whole_office' => 1]);
        $b = $this->desk('0101', 'B', ['can_reserve_whole_office' => 1]);
        $day = $this->workday(5);
        (new OffSite($this->db))->save(28, 28, $day, 'Annapolis', '13:00', '16:30');
        $first = $this->deskBooking($b, 28, $day);

        $answer = $this->book($a, $day);

        self::assertArrayNotHasKey('need_hours', $answer);
        self::assertSame('success', $answer['message']['type']);
        self::assertSame('booked', $this->rows('SELECT status FROM spaces_bookings WHERE spaces_bookings_id = :id', ['id' => $first])[0]['status'], 'the whole-office desk is kept');
        self::assertSame(['desk_from' => '13:00', 'desk_to' => '16:30'], $this->hours($day));
    }

    public function testPostedHoursOverrideSavedOnesWhenMovingDesks(): void
    {
        $a = $this->desk('0101', 'A');
        $b = $this->desk('0102', 'B');
        $day = $this->workday(5);
        (new OffSite($this->db))->save(28, 28, $day, 'Annapolis', '13:00', '16:30');
        $this->deskBooking($b, 28, $day);

        $answer = $this->book($a, $day, true, ['desk_from' => '09:00', 'desk_to' => '12:00']);

        self::assertArrayNotHasKey('need_hours', $answer);
        self::assertSame(['desk_from' => '09:00', 'desk_to' => '12:00'], $this->hours($day));
    }

    public function testBookingWhenNotOffSiteIsUnchanged(): void
    {
        $answer = $this->book($this->desk('0101', 'A'), $this->workday(5));

        self::assertArrayNotHasKey('need_hours', $answer);
        self::assertSame('success', $answer['message']['type']);
        self::assertSame([], $this->rows('SELECT 1 FROM spaces_offsite'));
    }

    public function testCancelingTheDeskClearsTheHoursAndKeepsTheEntry(): void
    {
        $desk = $this->desk('0101', 'A');
        $day  = $this->workday(5);
        (new OffSite($this->db))->save(28, 28, $day, 'Annapolis', '13:00', '16:30');
        $this->deskBooking($desk, 28, $day);

        $this->book($desk, $day, false);

        self::assertSame(
            [['deleted' => 0, 'desk_from' => null, 'desk_to' => null]],
            $this->rows('SELECT deleted, desk_from, desk_to FROM spaces_offsite'),
            'the entry stays, without its hours'
        );
    }

    /* ------------------------------------------------------------- reading */

    public function testBetweenListsLiveDeskDaysOnlyOldestBookingFirst(): void
    {
        $a = $this->desk('0101', 'A');
        $b = $this->desk('0101', 'B');
        $d1 = $this->workday(5);
        $d2 = $this->workday(6);
        $first  = $this->deskBooking($a, 28, $d1);
        $second = $this->deskBooking($b, 30, $d2);
        $this->deskBooking($a, 30, $d2, ['status' => 'canceled', 'slot_key' => null]);
        $this->deskBooking($b, 0, $d1, ['submitter_user_id' => 0]);

        self::assertSame(
            [
                ['spaces_bookings_id' => $first, 'spaces_id' => $a['spaces_id'], 'user_id' => 28, 'users_external_id' => null, 'submitter_user_id' => 28, 'date' => $d1],
                ['spaces_bookings_id' => $second, 'spaces_id' => $b['spaces_id'], 'user_id' => 30, 'users_external_id' => null, 'submitter_user_id' => 30, 'date' => $d2],
            ],
            $this->deskBookings()->between($d1, $d2),
            'not the canceled row, and not the one that belongs to nobody'
        );
    }

    public function testForPersonOnCarriesTheDesksColumns(): void
    {
        $a = $this->desk('0101', 'A', ['can_reserve_whole_office' => 1]);
        $day = $this->workday(5);
        $id = $this->deskBooking($a, 28, $day);
        $this->deskBooking($this->desk('0101', 'B'), 30, $day);

        $mine = $this->deskBookings()->for_person_on($day, ['user_id' => 28, 'users_external_id' => null]);

        self::assertCount(1, $mine);
        self::assertSame($id, (int) $mine[0]['spaces_bookings_id']);
        self::assertSame(['0101', 'A', 1], [$mine[0]['room_number'], $mine[0]['desk_number'], (int) $mine[0]['can_reserve_whole_office']]);
        self::assertSame([], $this->deskBookings()->for_person_on($day, ['user_id' => null, 'users_external_id' => null]), 'nobody holds nothing');
    }

    public function testUpcomingIsTodayOnwardForThatPersonSoonestFirst(): void
    {
        $a = $this->desk('0101', 'A');
        $b = $this->desk('0202', 'B<x>');
        $this->deskBooking($a, 28, $this->workday(6));
        $this->deskBooking($b, 28, $this->workday(5));
        $this->deskBooking($a, 28, date('Y-m-d', strtotime('-3 days')));
        $this->deskBooking($a, 30, $this->workday(5));

        $list = $this->deskBookings()->upcoming(['type' => 'internal', 'id' => 28]);

        self::assertFalse($list['more']);
        self::assertSame([$this->workday(5), $this->workday(6)], array_column($list['rows'], 'date'));
        self::assertSame('0202-B&lt;x&gt;', $list['rows'][0]['desk'], 'escaped, as before');
        self::assertSame($b['spaces_id'], $list['rows'][0]['spaces_id']);
        self::assertSame($list['rows'], $this->deskBookings()->upcoming(['user_id' => 28, 'users_external_id' => null])['rows'], 'either shape of $who');
    }

    public function testUpcomingCanAddTheGuestsTheyBookedAndSaysWhenThereAreMore(): void
    {
        $a = $this->desk('0101', 'A');
        $this->db->insert("INSERT INTO users_external (users_external_id, username, user_email) VALUES (5, 'A Guest', 'g@example.org')");
        $this->deskBooking($a, 28, $this->workday(5));
        $this->deskBooking($a, 0, $this->workday(6), ['users_external_id' => 5, 'submitter_user_id' => 28]);

        self::assertCount(1, $this->deskBookings()->upcoming(['type' => 'internal', 'id' => 28])['rows']);

        $with = $this->deskBookings()->upcoming(['type' => 'internal', 'id' => 28], true);
        self::assertSame(['', 'A Guest'], array_column($with['rows'], 'guest'));

        $one = $this->deskBookings()->upcoming(['type' => 'internal', 'id' => 28], true, 1);
        self::assertCount(1, $one['rows']);
        self::assertTrue($one['more']);

        self::assertSame([$this->workday(6)], array_column($this->deskBookings()->upcoming(['type' => 'external', 'id' => 5])['rows'], 'date'), "a guest's own");
        self::assertSame(['rows' => [], 'more' => false], $this->deskBookings()->upcoming(['type' => 'internal', 'id' => 0]));
    }

    public function testTheTitleMarksAGuestAndNotStaff(): void
    {
        $desk = $this->desk('0101', 'A');
        $this->db->insert("INSERT INTO users_external (users_external_id, username, user_email) VALUES (5, 'Jane Doe', 'jane@example.org')");
        $bookings = $this->deskBookings();

        self::assertSame('Jane Doe (guest) at desk 0101-A', $bookings->title($desk, ['user_id' => null, 'users_external_id' => 5]));
        self::assertSame('Kevin B at desk 0101-A', $bookings->title($desk, ['user_id' => 28, 'users_external_id' => null]));
    }

    public function testUpcomingMarksTodayByTheDateItIsGiven(): void
    {
        $a = $this->desk('0101', 'A');
        $this->deskBooking($a, 28, $this->workday(5));
        $this->deskBooking($a, 28, $this->workday(6));

        $rows = $this->deskBookings()->upcoming(['type' => 'internal', 'id' => 28], false, 8, $this->workday(6))['rows'];

        self::assertSame([[$this->workday(6), true]], array_map(static fn (array $r): array => [$r['date'], $r['today']], $rows));
    }

    /* ------------------------------------------------------------- helpers */

    /** @return array<string,mixed> the decoded JSON answer to a click on $desk */
    private function book(array $desk, string $day, bool $add = true, array $extra = []): array
    {
        return (array) json_decode($this->spaces->add_desk_booking([], $extra + [
            'spaces_id'       => $desk['spaces_id'],
            'date'            => $day,
            'user_id'         => 28,
            'add_reservation' => $add ? 'add_reservation' : '',
        ]), true);
    }

    private function assertRefusedAndNothingChanged(array $desk, string $day, string $says): void
    {
        $before = $this->rows('SELECT * FROM spaces_bookings ORDER BY spaces_bookings_id');

        $out = $this->book($desk, $day);

        self::assertSame(['text' => $says, 'type' => 'error'], $out['message']);
        self::assertSame([], $this->calendar->calls, 'no event, none removed');
        self::assertSame($before, $this->rows('SELECT * FROM spaces_bookings ORDER BY spaces_bookings_id'), 'no claim, nothing released');
    }

    /** @return array{desk_from: ?string, desk_to: ?string} */
    private function hours(string $day): array
    {
        $entry = (new OffSite($this->db))->entry(28, $day);

        return ['desk_from' => $entry['desk_from'] ?? null, 'desk_to' => $entry['desk_to'] ?? null];
    }
}
