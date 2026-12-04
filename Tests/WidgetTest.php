<?php
declare(strict_types=1);

namespace estuaries_modules\Spaces\Tests;

use estuaries_modules\Spaces\Tests\Support\SpacesHarness;
use PHPUnit\Framework\TestCase;

/**
 * The dashboard widget (Task 11 of the build plan, "My bookings, the
 * dashboard widget and quick links"), moved from Desk Reservations' own
 * widget() and gaining rooms. The two off-site tests moved from Desk
 * Reservations' original OffSiteHandlersTest (Task 7's report, "the two
 * widget tests … wait for Task 11") are testAnOffSiteDaySitsAfterThatDays
 * Desk (the mixed-date-order one) and are covered here on the new shape.
 */
final class WidgetTest extends TestCase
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

    private function offsiteDay(string $date, string $location): void
    {
        $this->db->insert(
            'INSERT INTO spaces_offsite (user_id, submitter_user_id, date, location, deleted)
             VALUES (:user, :user, :date, :location, 0)',
            ['user' => 28, 'date' => $date, 'location' => $location]
        );
    }

    public function testAPersonWithoutASpacesRoleGetsAnEmptyString(): void
    {
        $this->actAs(30, [3]);
        $this->person(30, 'No', 'Role');

        self::assertSame('', $this->spaces->widget());
    }

    public function testAtMostSixRows(): void
    {
        for ($i = 1; $i <= 8; $i++) {
            $day  = $this->workday($i);
            $desk = $this->desk('0' . (100 + $i), 'A');
            $this->deskBooking($desk, 28, $day);
        }

        $html = $this->spaces->widget();

        self::assertSame(6, substr_count($html, 'class="es_sp_widget_when"'));
        self::assertStringContainsString('es_sp_widget_more', $html);
    }

    public function testAPendingRoomBookingSaysWaitingForApproval(): void
    {
        $room = $this->room('Board Room', ['approval' => 'always']);
        $day  = $this->workday(4);
        $this->roomBooking($room, "$day 09:00:00", "$day 10:00:00", ['status' => 'pending']);

        $html = $this->spaces->widget();

        self::assertStringContainsString('Board Room', $html);
        self::assertStringContainsString('Waiting for approval', $html);
    }

    public function testAnOffSiteDaySitsAfterThatDaysDesk(): void
    {
        $desk = $this->desk('0101', 'A');
        $day  = $this->workday(4);
        $this->deskBooking($desk, 28, $day);
        $this->offsiteDay($day, 'Working from the field station');

        $html = $this->spaces->widget();

        self::assertStringContainsString('0101-A', $html);
        self::assertStringContainsString('Off-site: Working from the field station', $html);
        self::assertLessThan(
            strpos($html, 'Off-site:'),
            strpos($html, '0101-A'),
            "that day's desk should list before that day's off-site entry"
        );
    }

    public function testAnEmptyWidgetOffersBothLinks(): void
    {
        $html = $this->spaces->widget();

        self::assertStringContainsString('Nothing booked.', $html);
        self::assertStringContainsString('Book a desk', $html);
        self::assertStringContainsString('a room', $html);
    }
}
