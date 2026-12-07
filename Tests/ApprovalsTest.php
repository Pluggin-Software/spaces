<?php
declare(strict_types=1);

namespace estuaries_modules\Spaces\Tests;

use estuaries_modules\Spaces\Tests\Support\SpacesHarness;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Tests\Support\RecordingProgrammaticTasks;

/**
 * Who approves ([Spaces] Approver, by name, plus admins), the task and the
 * emails (Task 10 of the build plan, "The Rooms screen, guests and
 * approvals with tasks and emails"), following Checkout's own approval
 * flow (web/modules/Checkout/Checkout.php: add_task_programatical(),
 * create_task_token(), Mailer::sendmailtoroles()) for tokens and wording.
 */
final class ApprovalsTest extends TestCase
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

    public function testAnOvernightBookingWaitsAndEmailsTheApprovers(): void
    {
        $room = $this->room('Board Room', ['approval' => 'overnight']);
        $day  = $this->workday(7);
        $next = date('Y-m-d', strtotime("$day +1 day"));
        $mail = []; $this->spaces->mailer_override = function (string $kind, array $to, string $subject) use (&$mail) { $mail[] = [$kind, $to, $subject]; return true; };
        $this->spaces->tasks_override = $tasks = $this->createMock(\estuaries\CoreTasks::class);
        $tasks->method('create_task_token')->willReturn('es_spaces_approve_1_approver');
        $this->person(40, 'Ann', 'Approver'); $this->grant(40, 902);
        //Fix round 1, finding 10: the assignee is the grant above (40), and
        //application_id is the literal lower-case string (root CLAUDE.md,
        //"Conventions") — not Spaces::APPLICATION_ID itself, so a typo'd
        //constant could not silently keep this test green.
        $tasks->expects(self::once())->method('add_task_programatical')->with(
            self::anything(), self::anything(), 40, self::anything(), self::anything(),
            'spaces', self::anything()
        );

        $answer = json_decode($this->spaces->submit_room_booking([], ['spaces_id' => $room['spaces_id'],
            'date_from' => $day, 'time_from' => '17:00', 'date_to' => $next, 'time_to' => '09:00', 'user_id' => 28]), true);

        self::assertStringStartsWith('Booked, and waiting for approval: it runs overnight.', $answer['message']);
        self::assertSame('pending', $this->rows('SELECT status FROM spaces_bookings')[0]['status']);
        self::assertSame('roles', $mail[0][0]);
    }

    public function testOnlyAnApproverMayApprove(): void
    {
        $id = $this->pendingBooking();
        $this->actAs(30, [3, 901]);
        $this->spaces->approval_approve([], ['spaces_bookings_id' => $id]);
        self::assertSame('pending', $this->rows('SELECT status FROM spaces_bookings')[0]['status']);
        $this->actAs(40, [3, 902]);
        $this->spaces->approval_approve([], ['spaces_bookings_id' => $id]);
        self::assertSame('booked', $this->rows('SELECT status FROM spaces_bookings')[0]['status']);
    }

    public function testApprovingSendsTheApprovedReceiptToThePerson(): void
    {
        $id = $this->pendingBooking();
        $mail = [];
        $this->spaces->mailer_override = function (string $kind, array $to, string $subject, string $html = '') use (&$mail) {
            $mail[] = [$kind, $to, $subject, $html];

            return true;
        };
        $this->actAs(40, [3, 902]);
        $this->person(40, 'Ann', 'Approver');

        $this->spaces->approval_approve([], ['spaces_bookings_id' => $id]);

        self::assertSame('direct', $mail[0][0]);
        self::assertSame(['kevin.bruce@example.com'], $mail[0][1]);
        self::assertStringContainsString('Approved', $mail[0][2]);
    }

    public function testDenyStoresTheReasonAndEmailsThePerson(): void
    {
        $id = $this->pendingBooking();
        $mail = [];
        $this->spaces->mailer_override = function (string $kind, array $to, string $subject, string $html = '') use (&$mail) {
            $mail[] = [$kind, $to, $subject, $html];

            return true;
        };
        $this->actAs(40, [3, 902]);
        $this->person(40, 'Ann', 'Approver');

        $this->spaces->approval_deny([], ['spaces_bookings_id' => $id, 'deny_reason' => 'Room needed for maintenance.']);

        $row = $this->rows('SELECT status, deny_reason FROM spaces_bookings')[0];
        self::assertSame('denied', $row['status']);
        self::assertSame('Room needed for maintenance.', $row['deny_reason']);
        self::assertSame('direct', $mail[0][0]);
        self::assertStringContainsString('Not approved', $mail[0][2]);
        self::assertStringContainsString('Room needed for maintenance.', $mail[0][3]);
    }

    public function testAnAdminMayApproveWithoutTheApproverRole(): void
    {
        $id = $this->pendingBooking();
        $this->actAs(2, [1]);

        $this->spaces->approval_approve([], ['spaces_bookings_id' => $id]);

        self::assertSame('booked', $this->rows('SELECT status FROM spaces_bookings')[0]['status']);
    }

    public function testTheApprovalsTableSortFallsBackToWhenOnAnUnknownColumn(): void
    {
        $room = $this->room('Board Room', ['approval' => 'always']);
        $this->pendingBooking($room, [
            'starts_at' => $this->workday(1) . ' 09:00:00', 'ends_at' => $this->workday(1) . ' 10:00:00', 'reason' => 'Earlier booking',
        ]);
        $this->pendingBooking($room, [
            'starts_at' => $this->workday(2) . ' 09:00:00', 'ends_at' => $this->workday(2) . ' 10:00:00', 'reason' => 'Later booking',
        ]);

        $html = $this->spaces->approvals_table(['sort' => 'bogus']);

        self::assertNotFalse(strpos($html, 'Earlier booking'));
        self::assertNotFalse(strpos($html, 'Later booking'));
        self::assertLessThan(strpos($html, 'Later booking'), strpos($html, 'Earlier booking'));
    }

    /**
     * Minor 1 (final review): the Deny form had no method attribute, so it
     * defaulted to GET while still carrying {{ csrf_field }} — a token
     * that would land in the URL if the page's own .ajax_form handler ever
     * failed to intercept the submit.
     */
    public function testTheDenyFormPostsRatherThanDefaultingToGet(): void
    {
        $room = $this->room('Board Room', ['approval' => 'always']);
        $this->pendingBooking($room);

        $html = $this->spaces->approvals_table([]);

        self::assertMatchesRegularExpression('/<form\b[^>]*\bclass="ajax_form es_sp_deny_form"[^>]*>/', $html);
        preg_match('/<form\b[^>]*\bclass="ajax_form es_sp_deny_form"[^>]*>/', $html, $match);
        self::assertStringContainsString('method="post"', $match[0] ?? '');
    }

    public function testTheApprovalsTableSearchesTheRoomAndThePersonsName(): void
    {
        $room = $this->room('Board Room', ['approval' => 'always']);
        $this->pendingBooking($room);
        $other = $this->room('Chesapeake Room', ['approval' => 'always']);
        $this->pendingBooking($other);

        $html = $this->spaces->approvals_table(['value' => 'Chesapeake']);

        self::assertStringContainsString('Chesapeake Room', $html);
        self::assertStringNotContainsString('Board Room', $html);
    }

    public function testApprovingClosesTheApproversOwnTaskAndFiresTheDoneHookOnce(): void
    {
        $room = $this->room('Board Room', ['approval' => 'always']);
        $id   = $this->pendingBooking($room);

        $tasks = (new ReflectionClass(SpacesApproverTasks::class))->newInstanceWithoutConstructor();
        $tasks->set_tokenprefix('es_spaces');
        $tasks->task = ['core_tasks_id' => 501, 'status' => 1];
        $this->spaces->tasks_override = $tasks;

        $this->actAs(40, [3, 902]);
        $this->person(40, 'Ann', 'Approver');

        $this->spaces->approval_approve([], ['spaces_bookings_id' => $id]);

        $token = "es_spaces-approve-approver-{$id}";
        self::assertSame([$token], $tasks->cleared_tokens);
        self::assertSame([['token' => $token, 'user' => 40]], $tasks->completed);
        self::assertCount(1, $tasks->done_hooks);
        self::assertSame(501, $tasks->done_hooks[0]['core_tasks_id']);
        self::assertSame(40, $tasks->done_hooks[0]['user_id']);
    }

    public function testADeniedTaskIsAlsoClosedAndTheHookFiresOnce(): void
    {
        $room = $this->room('Board Room', ['approval' => 'always']);
        $id   = $this->pendingBooking($room);

        $tasks = (new ReflectionClass(SpacesApproverTasks::class))->newInstanceWithoutConstructor();
        $tasks->set_tokenprefix('es_spaces');
        $tasks->task = ['core_tasks_id' => 502, 'status' => 1];
        $this->spaces->tasks_override = $tasks;

        $this->actAs(40, [3, 902]);
        $this->person(40, 'Ann', 'Approver');

        $this->spaces->approval_deny([], ['spaces_bookings_id' => $id, 'deny_reason' => 'No longer needed.']);

        self::assertCount(1, $tasks->done_hooks);
        self::assertStringContainsString('Denied', (string) ($tasks->done_hooks[0]['summary'] ?? ''));
    }

    /* ------------------------------------------------- Fix round 1 ------------------------------------------------- */

    /** Fix round 1, finding 3: nobody holds [Spaces] Approver, so [Spaces] Admin answers instead — for both the task and the email. */
    public function testFallbackToAdminHolderWhenNoApproverHolderExists(): void
    {
        $room = $this->room('Board Room', ['approval' => 'always']);
        $this->person(50, 'Amy', 'Admin');
        $this->grant(50, 900); // [Spaces] Admin
        $mail = []; $this->spaces->mailer_override = function (string $kind, array $to, string $subject) use (&$mail) { $mail[] = [$kind, $to, $subject]; return true; };
        $this->spaces->tasks_override = $tasks = $this->createMock(\estuaries\CoreTasks::class);
        $tasks->method('create_task_token')->willReturn('token');
        $tasks->expects(self::once())->method('add_task_programatical')->with(
            self::anything(), self::anything(), 50, self::anything(), self::anything(), 'spaces', self::anything()
        );

        $win = ['date_from' => $this->workday(3), 'time_from' => '09:00', 'date_to' => $this->workday(3), 'time_to' => '10:00'];
        $answer = json_decode($this->spaces->submit_room_booking([], $win + ['spaces_id' => $room['spaces_id'], 'user_id' => 28]), true);

        self::assertTrue($answer['ok']);
        self::assertSame('roles', $mail[0][0]);
    }

    /** Fix round 1, finding 3: nobody holds either Spaces role, so core role 2 (Admin) answers — a request always reaches someone. */
    public function testFallbackToCoreAdminRoleWhenNeitherApproverNorSpacesAdminHolderExists(): void
    {
        $room = $this->room('Board Room', ['approval' => 'always']);
        $this->person(51, 'Sam', 'SuperAdmin');
        $this->grant(51, 2); // core role 2: Admin
        $mail = []; $this->spaces->mailer_override = function (string $kind, array $to, string $subject) use (&$mail) { $mail[] = [$kind, $to, $subject]; return true; };
        $this->spaces->tasks_override = $tasks = $this->createMock(\estuaries\CoreTasks::class);
        $tasks->method('create_task_token')->willReturn('token');
        $tasks->expects(self::once())->method('add_task_programatical')->with(
            self::anything(), self::anything(), 51, self::anything(), self::anything(), 'spaces', self::anything()
        );

        $win = ['date_from' => $this->workday(3), 'time_from' => '09:00', 'date_to' => $this->workday(3), 'time_to' => '10:00'];
        $answer = json_decode($this->spaces->submit_room_booking([], $win + ['spaces_id' => $room['spaces_id'], 'user_id' => 28]), true);

        self::assertTrue($answer['ok']);
        self::assertSame('roles', $mail[0][0]);
    }

    /** Fix round 1, finding 2: the booking being withdrawn is also off the approvers' task lists — including the deciding approver's own. */
    public function testCancelingAPendingBookingWithdrawsTheApproversTask(): void
    {
        $room = $this->room('Board Room', ['approval' => 'always']);
        $id   = $this->pendingBooking($room);

        $tasks = (new ReflectionClass(SpacesApproverTasks::class))->newInstanceWithoutConstructor();
        $tasks->set_tokenprefix('es_spaces');
        $this->spaces->tasks_override = $tasks;

        $answer = json_decode($this->spaces->cancel_booking([], ['spaces_bookings_id' => $id]), true);

        self::assertTrue($answer['ok']);
        self::assertSame(["es_spaces-approve-approver-{$id}"], $tasks->cleared_tokens);
    }

    /** Cancelling a booked (not pending) room never touches the task list — there is nothing waiting on it. */
    public function testCancelingAnAlreadyBookedRoomTouchesNoTask(): void
    {
        $room = $this->room('Board Room');
        $win  = ['date_from' => $this->workday(3), 'time_from' => '09:00', 'date_to' => $this->workday(3), 'time_to' => '10:00'];
        $this->spaces->submit_room_booking([], $win + ['spaces_id' => $room['spaces_id'], 'user_id' => 28]);
        $id = (int) $this->rows('SELECT spaces_bookings_id FROM spaces_bookings')[0]['spaces_bookings_id'];

        $tasks = (new ReflectionClass(SpacesApproverTasks::class))->newInstanceWithoutConstructor();
        $tasks->set_tokenprefix('es_spaces');
        $this->spaces->tasks_override = $tasks;

        $this->spaces->cancel_booking([], ['spaces_bookings_id' => $id]);

        self::assertSame([], $tasks->cleared_tokens);
    }

    /** Fix round 1, finding 8: an approve that loses to a clash since the booking was raised says so, visibly, rather than failing silently. */
    public function testApprovingThatWouldDoubleBookShowsAVisibleNotice(): void
    {
        $room = $this->room('Board Room', ['approval' => 'always']);
        $day  = $this->workday(6);
        $id   = $this->pendingBooking($room, ['starts_at' => "$day 09:00:00", 'ends_at' => "$day 10:00:00"]);
        //another booking landed over the same window while this one waited —
        //inserted directly, as a race or an import would leave it, not
        //through book()'s own busy() guard
        $this->pendingBooking($room, ['starts_at' => "$day 09:30:00", 'ends_at' => "$day 10:30:00", 'status' => 'booked']);

        $this->actAs(40, [3, 902]);
        $this->person(40, 'Ann', 'Approver');

        $html = $this->spaces->approval_approve([], ['spaces_bookings_id' => $id]);

        self::assertSame('pending', $this->rows('SELECT status FROM spaces_bookings WHERE spaces_bookings_id = ' . $id)[0]['status']);
        self::assertStringContainsString('Could not approve', $html);
        self::assertStringContainsString('es_sp_message_error', $html);
    }

    /** Fix round 1, finding 7: a guest's for_label in the approvals table says "(guest)", as the desk grid marks one. */
    public function testAGuestsForLabelInTheApprovalsTableSaysGuest(): void
    {
        $room = $this->room('Board Room', ['approval' => 'always']);
        $win  = ['date_from' => $this->workday(3), 'time_from' => '09:00', 'date_to' => $this->workday(3), 'time_to' => '10:00'];
        $this->spaces->submit_room_booking([], $win + [
            'spaces_id' => $room['spaces_id'], 'user_other_name' => 'Jane Doe', 'user_other_email' => 'jane@example.org',
        ]);

        $html = $this->spaces->approvals_table([]);

        self::assertStringContainsString('Jane Doe (guest)', $html);
    }

    /**
     * Fix round 1, finding 9: tasks() is cached for the request, not
     * rebuilt on every call. The harness's own default tasks_override
     * (NoOpTasks) is cleared first — returning an override trivially
     * "caches" itself, telling us nothing about the real build-once path.
     */
    public function testTasksIsCachedForTheRequest(): void
    {
        $this->spaces->tasks_override = null;

        $method = new \ReflectionMethod($this->spaces, 'tasks');
        $method->setAccessible(true);

        self::assertSame($method->invoke($this->spaces), $method->invoke($this->spaces));
    }
}

/** Checkout's own ApproverTasks (ApprovalLogsWorkTest), copied: a canned get_programmatic_task() and delete answer. */
final class SpacesApproverTasks extends RecordingProgrammaticTasks
{
    public array|false $task = false;

    public bool $cleared = true;

    public function get_programmatic_task(string $token, mixed $user_id): array|false
    {
        return $this->task;
    }

    public function delete_programmatic_tasks_by_token(string $create_task_token, mixed $except_with_user_id = null): bool
    {
        $this->cleared_tokens[] = $create_task_token;

        return $this->cleared;
    }
}
