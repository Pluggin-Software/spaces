<?php
declare(strict_types=1);

namespace estuaries_modules\Spaces\Tests;

use estuaries_modules\Spaces\Tests\Support\SpacesHarness;
use PHPUnit\Framework\TestCase;

/**
 * The Rooms screen, guests and cancel-by-anyone-allowed (Task 10 of the
 * build plan, "The Rooms screen, guests and approvals with tasks and
 * emails"). Approvals themselves are ApprovalsTest's.
 */
final class RoomScreenTest extends TestCase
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

    private function window(): array
    {
        $day = $this->workday(3);

        return ['date_from' => $day, 'time_from' => '09:00', 'date_to' => $day, 'time_to' => '10:00'];
    }

    public function testASignedOutPostToSubmitRoomBookingWritesNothingAndAnswersTheSignInPrompt(): void
    {
        $room = $this->room('Board Room');
        $this->actAs(0, []);
        //login_prompt()'s truly-signed-out branch builds a full sign-in form
        //unless the request says ajax (OffSiteHandlersTest's own seam).
        $this->spaces->post = ['action' => 'ajax'];

        $answer = json_decode($this->spaces->submit_room_booking([], $this->window() + ['spaces_id' => $room['spaces_id']]), true);

        self::assertArrayHasKey('signed_out', $answer);
        self::assertSame([], $this->rows('SELECT * FROM spaces_bookings'));
    }

    public function testAPersonWithoutASpacesRoleGetsRefusedAndNothingWritten(): void
    {
        $room = $this->room('Board Room');
        $this->actAs(30, [3]);

        $answer = json_decode($this->spaces->submit_room_booking([], $this->window() + ['spaces_id' => $room['spaces_id']]), true);

        self::assertFalse($answer['ok']);
        self::assertSame('Rooms are for Spaces users.', $answer['message']);
        self::assertSame([], $this->rows('SELECT * FROM spaces_bookings'));
    }

    public function testABookingPostsOnceAndAppearsInAjaxRoomPicksAsBooked(): void
    {
        $room = $this->room('Board Room');
        $win  = $this->window();

        $answer = json_decode($this->spaces->submit_room_booking([], $win + ['spaces_id' => $room['spaces_id'], 'user_id' => 28]), true);

        self::assertTrue($answer['ok']);
        self::assertSame("Booked. It is in the room's calendar, and a confirmation is on its way to you.", $answer['message']);
        self::assertSame(1, count($this->rows('SELECT * FROM spaces_bookings')));

        $picks = json_decode($this->spaces->ajax_room_picks([], $win), true);

        self::assertStringContainsString('data-spaces-id="' . $room['spaces_id'] . '"', $picks['html']);
        self::assertMatchesRegularExpression(
            '#class="es_sp_room_pick is-off" data-spaces-id="' . $room['spaces_id'] . '"#',
            $picks['html']
        );
        self::assertStringNotContainsString('es_sp_room_book" data-spaces-id="' . $room['spaces_id'] . '"', $picks['html']);
    }

    public function testAGuestBookingCreatesOrReusesAUsersExternalRowAndStoresUserIdNull(): void
    {
        $room = $this->room('Board Room');
        $win  = $this->window();

        $answer = json_decode($this->spaces->submit_room_booking([], $win + [
            'spaces_id'         => $room['spaces_id'],
            'user_other_name'   => 'Jane Doe',
            'user_other_email'  => 'jane@example.org',
        ]), true);

        self::assertTrue($answer['ok']);

        $guest = $this->rows("SELECT users_external_id FROM users_external WHERE user_email = 'jane@example.org'");
        self::assertCount(1, $guest);

        $booking = $this->rows('SELECT user_id, users_external_id FROM spaces_bookings')[0];
        self::assertNull($booking['user_id']);
        self::assertSame((int) $guest[0]['users_external_id'], (int) $booking['users_external_id']);

        //a second booking for the same address reuses the row rather than making another
        $this->spaces->submit_room_booking([], $this->window() + [
            'date_from'        => $this->workday(4),
            'date_to'          => $this->workday(4),
            'spaces_id'        => $room['spaces_id'],
            'user_other_name'  => 'Jane Doe',
            'user_other_email' => 'jane@example.org',
        ]);
        self::assertCount(1, $this->rows("SELECT users_external_id FROM users_external WHERE user_email = 'jane@example.org'"));
    }

    public function testCancelBookingByNobodyAllowedIsRefusedAndNothingChanges(): void
    {
        $room = $this->room('Board Room');
        $win  = $this->window();
        $this->spaces->submit_room_booking([], $win + ['spaces_id' => $room['spaces_id'], 'user_id' => 28]);
        $id = (int) $this->rows('SELECT spaces_bookings_id FROM spaces_bookings')[0]['spaces_bookings_id'];

        $this->actAs(99, [3, 901]);
        $this->person(99, 'Someone', 'Else');

        $answer = json_decode($this->spaces->cancel_booking([], ['spaces_bookings_id' => $id]), true);

        self::assertFalse($answer['ok']);
        self::assertSame('booked', $this->rows('SELECT status FROM spaces_bookings')[0]['status']);
    }

    public function testCancelBookingByTheSubmitterSucceeds(): void
    {
        $room = $this->room('Board Room');
        $win  = $this->window();
        $this->spaces->submit_room_booking([], $win + ['spaces_id' => $room['spaces_id'], 'user_id' => 28]);
        $id = (int) $this->rows('SELECT spaces_bookings_id FROM spaces_bookings')[0]['spaces_bookings_id'];

        $answer = json_decode($this->spaces->cancel_booking([], ['spaces_bookings_id' => $id]), true);

        self::assertTrue($answer['ok']);
        self::assertSame('canceled', $this->rows('SELECT status FROM spaces_bookings')[0]['status']);
    }

    public function testCancelBookingByAnAdminSucceeds(): void
    {
        $room = $this->room('Board Room');
        $win  = $this->window();
        $this->spaces->submit_room_booking([], $win + ['spaces_id' => $room['spaces_id'], 'user_id' => 28]);
        $id = (int) $this->rows('SELECT spaces_bookings_id FROM spaces_bookings')[0]['spaces_bookings_id'];

        $this->actAs(2, [1]);
        $answer = json_decode($this->spaces->cancel_booking([], ['spaces_bookings_id' => $id]), true);

        self::assertTrue($answer['ok']);
        self::assertSame('canceled', $this->rows('SELECT status FROM spaces_bookings')[0]['status']);
    }

    public function testCancelBookingAlsoCancelsADeskBooking(): void
    {
        $desk = $this->desk('0101', 'A');
        $day  = $this->workday(2);
        $id   = $this->deskBooking($desk, 28, $day);

        $this->actAs(99, [3, 901]);
        $this->person(99, 'Someone', 'Else');
        $refused = json_decode($this->spaces->cancel_booking([], ['spaces_bookings_id' => $id]), true);
        self::assertFalse($refused['ok']);
        self::assertSame('booked', $this->rows('SELECT status FROM spaces_bookings')[0]['status']);

        $this->actAs(28, [3, 901]);
        $answer = json_decode($this->spaces->cancel_booking([], ['spaces_bookings_id' => $id]), true);
        self::assertTrue($answer['ok']);
        self::assertSame('canceled', $this->rows('SELECT status FROM spaces_bookings')[0]['status']);
    }

    public function testTheRoomsTemplateEscapesARoomNamedWithMarkup(): void
    {
        $this->room('<b>x</b>');
        $win = $this->window();

        $answer = json_decode($this->spaces->ajax_room_picks([], $win), true);

        self::assertStringNotContainsString('<b>x</b>', $answer['html']);
        self::assertStringContainsString('&lt;b&gt;x&lt;/b&gt;', $answer['html']);
    }

    public function testApproverWhoIsNotAnAdminStillSeesTheApprovalsLink(): void
    {
        $this->actAs(40, [3, 902]);
        $this->person(40, 'Ann', 'Approver');

        $out = $this->spaces->rout_rooms();

        self::assertStringContainsString('Approvals', $out);
        self::assertStringNotContainsString('>Manage<', $out);
    }

    public function testARoomNeedingApprovalIsMarkedInThePicks(): void
    {
        $this->room('Board Room', ['approval' => 'always']);
        $win = $this->window();

        $answer = json_decode($this->spaces->ajax_room_picks([], $win), true);

        self::assertStringContainsString('Needs approval', $answer['html']);
    }

    public function testRoutRoomsRendersTheFormAndThePicksForASignedInUser(): void
    {
        $this->room('Board Room');

        $out = $this->spaces->rout_rooms();

        self::assertStringContainsString('id="es_sp_room_form"', $out);
        self::assertStringContainsString('Board Room', $out);
    }

    public function testRoutRoomsPreselectsALiveRoomNamedByTheQueryString(): void
    {
        $room = $this->room('Board Room');

        $out = $this->spaces->rout_rooms(['space' => (string) $room['spaces_id']]);

        self::assertStringContainsString('data-preselect="' . $room['spaces_id'] . '"', $out);
    }

    public function testRoutRoomsIgnoresAnUnknownOrNonRoomPreselect(): void
    {
        $desk = $this->desk('0101', 'A');

        $out = $this->spaces->rout_rooms(['space' => (string) $desk['spaces_id']]);

        self::assertStringContainsString('data-preselect="0"', $out);

        $out2 = $this->spaces->rout_rooms(['space' => '999999']);
        self::assertStringContainsString('data-preselect="0"', $out2);
    }

    public function testRoutRoomsRefusesASignedOutVisitor(): void
    {
        $this->actAs(0, []);
        $this->spaces->post = ['action' => 'ajax'];

        self::assertStringContainsString('Sign in', $this->spaces->rout_rooms());
    }

    public function testRoutRoomsRefusesAPersonWithoutASpacesRole(): void
    {
        $this->actAs(30, [3]);
        $this->person(30, 'No', 'Role');

        self::assertStringContainsString('Rooms are for Spaces users.', $this->spaces->rout_rooms());
    }

    public function testAnOvernightBookingNeedsApprovalAndSaysSo(): void
    {
        $room = $this->room('Board Room', ['approval' => 'overnight']);
        $day  = $this->workday(5);
        $next = date('Y-m-d', strtotime("$day +1 day"));

        $answer = json_decode($this->spaces->submit_room_booking([], [
            'spaces_id' => $room['spaces_id'], 'date_from' => $day, 'time_from' => '17:00',
            'date_to' => $next, 'time_to' => '09:00', 'user_id' => 28,
        ]), true);

        self::assertTrue($answer['ok']);
        self::assertStringStartsWith('Booked, and waiting for approval: it runs overnight.', $answer['message']);
    }

    public function testAnAlwaysApprovalRoomSaysTheRoomItselfNeedsApproval(): void
    {
        $room = $this->room('Board Room', ['approval' => 'always']);
        $win  = $this->window();

        $answer = json_decode($this->spaces->submit_room_booking([], $win + ['spaces_id' => $room['spaces_id'], 'user_id' => 28]), true);

        self::assertTrue($answer['ok']);
        self::assertStringStartsWith('Booked, and waiting for approval: this room needs approval.', $answer['message']);
    }
}
