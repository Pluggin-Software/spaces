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
        $tasks->expects(self::once())->method('add_task_programatical');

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
