<?php
declare(strict_types=1);

namespace estuaries_modules\Spaces\Tests;

use estuaries_modules\Spaces\Tests\Support\SpacesHarness;
use PHPUnit\Framework\TestCase;

/**
 * My bookings (Task 11 of the build plan, "My bookings, the dashboard
 * widget and quick links"): one list of the signed-in person's desk days
 * and room bookings, their own plus any guest they booked.
 */
final class MineTest extends TestCase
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

    public function testASignedOutRequestGetsTheSignInPrompt(): void
    {
        $this->actAs(0, []);
        $this->spaces->post = ['action' => 'ajax'];

        self::assertStringContainsString('Sign in', $this->spaces->rout_mine());
    }

    public function testANoRoleRequestGetsTheRefusal(): void
    {
        $this->actAs(30, [3]);

        self::assertStringContainsString('My bookings is for Spaces users.', $this->spaces->rout_mine());
    }

    public function testADeskDayAndARoomBookingBothAppearSoonestFirst(): void
    {
        $desk = $this->desk('0101', 'A');
        $room = $this->room('Board Room');

        $later  = $this->workday(10);
        $sooner = $this->workday(3);

        $this->deskBooking($desk, 28, $later);
        $this->roomBooking($room, "$sooner 09:00:00", "$sooner 10:00:00");

        $html = $this->spaces->mine_table([]);

        self::assertStringContainsString('Board Room', $html);
        self::assertStringContainsString('0101-A', $html);
        self::assertLessThan(
            strpos($html, '0101-A'),
            strpos($html, 'Board Room'),
            'the sooner room booking should list before the later desk day'
        );
    }

    public function testAnotherPersonsBookingsNeverAppear(): void
    {
        $desk = $this->desk('0101', 'A');
        $day  = $this->workday(3);
        $this->person(30, 'Someone', 'Else');
        $this->deskBooking($desk, 30, $day);

        $html = $this->spaces->mine_table([]);

        self::assertStringNotContainsString('0101-A', $html);
        self::assertStringContainsString('Nothing booked', $html);
    }

    public function testAGuestIBookedAppearsWithTheirName(): void
    {
        $room  = $this->room('Chesapeake Room');
        $day   = $this->workday(4);
        $guest = $this->guest('Jane Visitor', 'jane@example.com');

        $this->roomBooking($room, "$day 13:00:00", "$day 14:00:00", [
            'user_id'           => null,
            'users_external_id' => $guest['users_external_id'],
        ]);

        $html = $this->spaces->mine_table([]);

        self::assertStringContainsString('Chesapeake Room', $html);
        self::assertStringContainsString('Jane Visitor', $html);
    }

    public function testPastShowsACanceledBookingAsCanceled(): void
    {
        $room = $this->room('Board Room');
        $day  = $this->workday(5);
        $this->roomBooking($room, "$day 09:00:00", "$day 10:00:00", ['status' => 'canceled']);

        $upcoming = $this->spaces->mine_table(['tab' => 'upcoming']);
        $past     = $this->spaces->mine_table(['tab' => 'past']);

        self::assertStringNotContainsString('Board Room', $upcoming);
        self::assertStringContainsString('Board Room', $past);
        self::assertStringContainsString('Canceled', $past);
    }

    public function testAPendingRoomBookingShowsWaitingForApproval(): void
    {
        $room = $this->room('Board Room', ['approval' => 'always']);
        $day  = $this->workday(5);
        $this->roomBooking($room, "$day 09:00:00", "$day 10:00:00", ['status' => 'pending']);

        $html = $this->spaces->mine_table([]);

        self::assertStringContainsString('Waiting for approval', $html);
    }

    public function testADeniedRoomBookingShowsTheReason(): void
    {
        $room = $this->room('Board Room');
        $day  = $this->workday(5);
        $this->roomBooking($room, "$day 09:00:00", "$day 10:00:00", [
            'status'      => 'denied',
            'deny_reason' => 'Already in use for a tour.',
        ]);

        //Denied but still in the future: it has not happened and is not
        //canceled, so mine_where() keeps it on the Upcoming tab until its
        //own window passes.
        $html = $this->spaces->mine_table([]);

        self::assertStringContainsString('Denied: Already in use for a tour.', $html);
        //A denied booking is already decided; there is nothing left to cancel.
        self::assertStringNotContainsString('es_sp_row_menu', $html);
    }

    public function testTheSortWhitelistRejectsAnUnknownColumn(): void
    {
        $roomA = $this->room('Alpha Room');
        $roomB = $this->room('Zed Room');
        $sooner = $this->workday(2);
        $later  = $this->workday(9);
        $this->roomBooking($roomA, "$sooner 09:00:00", "$sooner 10:00:00");
        $this->roomBooking($roomB, "$later 09:00:00", "$later 10:00:00");

        //No column named spaces_bookings_id is in the whitelist; a request
        //naming one must not reach the database as an ORDER BY clause, and
        //the list falls back to its default order (soonest first) rather
        //than erroring.
        $html = $this->spaces->mine_table(['sort' => 'spaces_bookings_id', 'dir' => 'desc']);

        self::assertLessThan(
            strpos($html, 'Zed Room'),
            strpos($html, 'Alpha Room'),
            'an unknown sort column should fall back to the default (when, ascending)'
        );
    }
}
