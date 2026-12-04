<?php
declare(strict_types=1);

namespace estuaries_modules\Spaces\Tests;

use estuaries\Core;
use estuaries\Settings;
use estuaries_modules\Spaces\Importer;
use estuaries_modules\Spaces\Tests\Support\RecordingCalendar;
use estuaries_modules\Spaces\Tests\Support\SpacesHarness;
use estuaries_modules\Spaces\Tests\Support\SpacesSchema;
use PHPUnit\Framework\TestCase;

/**
 * The importer ("Bring in desks and rooms", Task 14): copies Desk
 * Reservations' desks, holidays, off-site days and bookings, and Checkout's
 * rooms and their bookings, into Spaces, recording every row it touches in
 * spaces_import_map so a second run only ever adds what is new and
 * Switchover (Task 15) can roll it back exactly.
 *
 * Every test uses SqliteDB (SpacesHarness), with SpacesSchema::sources()
 * adding the importer's source tables on top of Spaces' own. Nothing here
 * ever reaches Google — RecordingCalendar's own $calls stays empty, proving
 * the importer never calls it.
 */
final class ImporterTest extends TestCase
{
    use SpacesHarness;

    private RecordingCalendar $calendar;

    protected function setUp(): void
    {
        //Admin by default: run(), submit_import() and the import screen are
        //all admin-only, and that is what most of this file exercises. The
        //non-admin tests switch with actAs() AND set is_admin themselves —
        //the harness builds $this->spaces without a constructor, so
        //is_admin (unlike access()) is never computed on its own
        //(Tests/HolidayChoiceTest.php's reportFrom() does the same).
        $this->setUpSpaces(28, [3, 900]);
        $this->spaces->is_admin = true;
        SpacesSchema::sources($this->db);
        $this->calendar = $this->spaces->calendar_override;
    }

    protected function tearDown(): void
    {
        $this->tearDownSpaces();
    }

    private function importer(): Importer
    {
        return new Importer($this->core);
    }

    /**
     * submit_import() always calls Core::post_save_action() with a
     * redirect, and the real one does header()+exit() — fatal inside a
     * test. Swapped for a stub the same way Tests/HolidayChoiceTest.php's
     * reportFrom() does for generate_standard_holidays(): records the
     * message instead of leaving the process.
     *
     * @return array{result: bool, report: string}
     */
    private function callSubmitImport(array $post): array
    {
        $core = $this->createStub(Core::class);
        $core->db     = $this->db;
        $core->config = $this->core->config;
        $report = null;
        $core->method('post_save_action')->willReturnCallback(function ($ok, $error) use (&$report): void {
            $report = $ok ?? $error;
        });
        $this->spaces->core = $core;

        $result = $this->spaces->submit_import([], $post);

        return ['result' => $result, 'report' => (string) $report];
    }

    /* =====================================================================
     * SOURCE FIXTURES
     * ================================================================== */

    private function drDesk(int $id, string $room, string $desk, array $extra = []): void
    {
        $row = array_merge([
            'DeskReservations_desks_id' => $id,
            'room_number'               => $room,
            'desk_number'               => $desk,
            'standing_desk'             => 0,
            'number_of_monitors'        => 1,
            'has_desktop_computer'      => 0,
            'can_reserve_whole_office'  => 0,
            'comments'                  => null,
            'user_id'                   => 0,
            'deleted'                   => 0,
            'plan_x'                    => null,
            'plan_y'                    => null,
            'plan_w'                    => null,
            'plan_h'                    => null,
        ], $extra);

        $this->insertRow('DeskReservations_desks', $row);
    }

    private function drBooking(int $id, int $desk, int $user, string $date, array $extra = []): void
    {
        $row = array_merge([
            'DeskReservations_id'       => $id,
            'submitter_user_id'         => $user,
            'user_id'                   => $user,
            'users_external_id'         => null,
            'DeskReservations_desks_id' => $desk,
            'google_calendar_id'        => null,
            'date'                      => $date,
            'date_added'                => $date . ' 09:00:00',
        ], $extra);

        $this->insertRow('DeskReservations', $row);
    }

    private function drOffsite(int $id, int $user, string $date, string $location, array $extra = []): void
    {
        $row = array_merge([
            'DeskReservations_offsite_id' => $id,
            'user_id'                     => $user,
            'submitter_user_id'           => $user,
            'date'                        => $date,
            'location'                    => $location,
            'desk_from'                   => null,
            'desk_to'                     => null,
            'deleted'                     => 0,
            'date_added'                  => $date . ' 08:00:00',
            'date_updated'                => null,
        ], $extra);

        $this->insertRow('DeskReservations_offsite', $row);
    }

    private function drHoliday(int $id, string $date, array $extra = []): void
    {
        $row = array_merge([
            'Deskreservations_holidays_id' => $id,
            'date'                         => $date,
            'deleted'                      => 0,
        ], $extra);

        $this->insertRow('Deskreservations_holidays', $row);
    }

    private function assetType(int $id, string $title): void
    {
        $this->insertRow('asset_types', ['asset_types_id' => $id, 'title' => $title, 'deleted' => 0]);
    }

    private function asset(int $id, int $type_id, string $title, array $extra = []): void
    {
        $row = array_merge([
            'assets_id'        => $id,
            'asset_types_id'   => $type_id,
            'user_id'          => 0,
            'title'            => $title,
            'can_checkout'     => 1,
            'requires_auth'    => 0,
            'mdsg_accounts_id' => 0,
            'date_ordered'     => '2026-01-01 00:00:00',
            'is_active'        => 1,
            'date_added'       => '2026-01-01 00:00:00',
            'date_updated'     => '2026-01-01 00:00:00',
            'deleted'          => 0,
        ], $extra);

        $this->insertRow('assets', $row);
    }

    private function checkoutRow(
        int $id,
        int $assets,
        string $from,
        ?string $to,
        ?string $event = null,
        int $requires_auth = 0,
        int $authorized = 0,
        ?string $deny = null,
        int $deleted = 0
    ): void {
        $row = [
            'asset_checkout_id'  => $id,
            'assets_id'          => $assets,
            'submitter_user_id'  => 28,
            'user_id'            => 28,
            'users_external_id'  => 0,
            'from_date'          => $from,
            'to_date'            => $to,
            'indefinite_lease'   => $to === null ? 1 : 0,
            'checkout_reason'    => 'Meeting',
            'requires_auth'      => $requires_auth,
            'authorized_user_id' => $authorized,
            'deny_reason'        => $deny,
            'mdsg_accounts_id'   => 0,
            'google_calendar_id' => $event,
            'date_added'         => $from,
            'date_updated'       => $from,
            'deleted'            => $deleted,
        ];

        $this->insertRow('asset_checkout', $row);
    }

    private function drRoles(): void
    {
        $this->insertRow('user_roles', ['user_roles_id' => 50, 'role_name' => '[Desk Reservations] Admin', 'app_owner' => 'DeskReservations', 'deleted' => 0]);
        $this->insertRow('user_roles', ['user_roles_id' => 51, 'role_name' => '[Desk Reservations] User', 'app_owner' => 'DeskReservations', 'deleted' => 0]);
        $this->insertRow('user_roles', ['user_roles_id' => 60, 'role_name' => '[Car & Room] Checkout Approver', 'app_owner' => 'Checkout', 'deleted' => 0]);
    }

    private function drPage(string $roles): void
    {
        $this->insertRow('core_pages', ['core_sites_id' => 1, 'module_id' => 'DeskReservations', 'roles' => $roles, 'deleted' => 0]);
    }

    private function holds(int $user_id, int $role_id): bool
    {
        return (bool) $this->db->select(
            'SELECT 1 FROM user_roles_lu WHERE user_id = :u AND user_roles_id = :r',
            ['u' => $user_id, 'r' => $role_id],
            true
        );
    }

    /** @param array<string,mixed> $row */
    private function insertRow(string $table, array $row): void
    {
        $columns = array_keys($row);
        $this->db->insert(
            "INSERT INTO {$table} (" . implode(', ', $columns) . ') VALUES ('
                . implode(', ', array_map(static fn (string $c): string => ':' . $c, $columns)) . ')',
            $row
        );
    }

    /* =====================================================================
     * TESTS
     * ================================================================== */

    public function testASecondRunBringsOnlyWhatIsNew(): void
    {
        $this->drDesk(1, '0101', 'A');
        $this->drBooking(10, desk: 1, user: 28, date: $this->workday(3));

        $first = $this->importer()->run(null, '');
        self::assertSame(['desk' => 1, 'desk_booking' => 1], array_filter($first['added']));

        $this->drBooking(11, desk: 1, user: 30, date: $this->workday(4));

        $second = $this->importer()->run(null, '');
        self::assertSame(['desk_booking' => 1], array_filter($second['added']));
        self::assertSame(2, $second['total']['desk_booking']);
        self::assertSame(1, (int) $this->rows("SELECT COUNT(*) AS n FROM spaces WHERE kind = 'desk'")[0]['n']);
    }

    public function testARoomBookingKeepsItsGoogleEventAndApprovalState(): void
    {
        $this->assetType(3, 'Conference Rooms');
        $this->asset(7, 3, 'Board Room');
        $day  = $this->workday(6);
        $next = date('Y-m-d', strtotime("$day +1 day"));

        $this->checkoutRow(100, assets: 7, from: "$day 09:00:00", to: "$day 10:00:00", event: 'g-evt-1');
        $this->checkoutRow(101, assets: 7, from: "$day 17:00:00", to: "$next 09:00:00",
            event: 'g-evt-2', requires_auth: 1, authorized: 0);
        $this->checkoutRow(102, assets: 7, from: "$day 11:00:00", to: "$day 12:00:00", event: 'g-evt-3', deny: 'No');

        $this->importer()->run(3, 'rooms@example.test');

        self::assertSame(
            [
                ['google_event_id' => 'g-evt-1', 'status' => 'booked'],
                ['google_event_id' => 'g-evt-2', 'status' => 'pending'],
                ['google_event_id' => 'g-evt-3', 'status' => 'denied'],
            ],
            $this->rows('SELECT google_event_id, status FROM spaces_bookings ORDER BY google_event_id')
        );
        self::assertSame('rooms@example.test', $this->rows("SELECT google_calendar_id FROM spaces WHERE kind = 'room'")[0]['google_calendar_id']);
        self::assertSame([], $this->calendar->calls, 'importing never touches Google');
    }

    public function testAClaimTokenIsNotCarriedAsAnEvent(): void
    {
        $this->drDesk(1, '0101', 'A');
        $date = $this->workday(2);
        $this->drBooking(10, desk: 1, user: 28, date: $date, extra: ['google_calendar_id' => 'claim:ab12']);

        $this->importer()->run(null, '');

        self::assertNull($this->rows('SELECT google_event_id FROM spaces_bookings')[0]['google_event_id']);
    }

    public function testRolesAreMapped(): void
    {
        $this->drRoles();
        $this->grant(41, 50);
        $this->grant(42, 60);
        $this->drPage('51');

        $this->importer()->run(null, '');

        self::assertTrue($this->holds(41, 900), 'DR Admin holder becomes Spaces Admin');
        self::assertTrue($this->holds(42, 902), 'Checkout Approver holder becomes Spaces Approver');
        self::assertTrue($this->holds(42, 901) && $this->holds(41, 901), 'both become Spaces User too');

        self::assertSame(0, $this->importer()->run(null, '')['roles'], 'a second run grants nothing twice');
    }

    public function testEveryoneSignedInBecomesAUserWhenTheOldPageWasOpenToEveryone(): void
    {
        $this->drPage('3');
        $this->db->insert(
            'INSERT INTO user_registry (user_id, username, user_email, active, deleted) VALUES (:id, :u, :e, 1, 0)',
            ['id' => 71, 'u' => 'one', 'e' => 'one@example.com']
        );
        $this->db->insert(
            'INSERT INTO user_registry (user_id, username, user_email, active, deleted) VALUES (:id, :u, :e, 1, 0)',
            ['id' => 72, 'u' => 'two', 'e' => 'two@example.com']
        );
        $this->db->insert(
            'INSERT INTO user_registry (user_id, username, user_email, active, deleted) VALUES (:id, :u, :e, 0, 0)',
            ['id' => 73, 'u' => 'three', 'e' => 'three@example.com']
        );

        $result = $this->importer()->run(null, '');

        self::assertSame(2, $result['roles']);
        self::assertTrue($this->holds(71, 901));
        self::assertTrue($this->holds(72, 901));
        self::assertFalse($this->holds(73, 901), 'an inactive account is not granted');
    }

    public function testTheSummaryReadsLikeASentence(): void
    {
        self::assertSame(
            '19 desks, 2 rooms, 1,204 bookings, 3 new since last time.',
            Importer::summary([
                'added'    => ['desk_booking' => 3],
                'total'    => ['desk' => 19, 'room' => 2, 'desk_booking' => 1000, 'room_booking' => 204],
                'roles'    => 0,
                'problems' => [],
            ])
        );
    }

    public function testTheSummarySaysNothingNewOnARunThatFoundNothing(): void
    {
        self::assertSame(
            '19 desks, 2 rooms, 1,204 bookings, and nothing new since last time.',
            Importer::summary([
                'added'    => ['desk_booking' => 0],
                'total'    => ['desk' => 19, 'room' => 2, 'desk_booking' => 1000, 'room_booking' => 204],
                'roles'    => 0,
                'problems' => [],
            ])
        );
    }

    public function testSettingsCopyOnceAndNeverOverwriteSpaces(): void
    {
        Settings::set($this->core, 'desk_plan_caption', 'A');

        $this->importer()->run(null, '');
        self::assertSame('A', Settings::get($this->core, 'spaces_plan_caption'));

        Settings::set($this->core, 'spaces_plan_caption', 'B');
        Settings::set($this->core, 'desk_plan_caption', 'C');

        $this->importer()->run(null, '');
        self::assertSame('B', Settings::get($this->core, 'spaces_plan_caption'));
    }

    public function testSourceRowsAreNeverChanged(): void
    {
        $this->drDesk(1, '0101', 'A');
        $this->drBooking(10, desk: 1, user: 28, date: $this->workday(1));
        $this->drHoliday(1, $this->workday(10));
        $this->drOffsite(1, 28, $this->workday(1), 'Home');
        $this->assetType(3, 'Conference Rooms');
        $this->asset(7, 3, 'Board Room');
        $this->checkoutRow(100, assets: 7, from: $this->workday(2) . ' 09:00:00', to: $this->workday(2) . ' 10:00:00', event: 'g-evt-1');

        $before = [
            $this->rows('SELECT * FROM DeskReservations_desks'),
            $this->rows('SELECT * FROM DeskReservations'),
            $this->rows('SELECT * FROM Deskreservations_holidays'),
            $this->rows('SELECT * FROM DeskReservations_offsite'),
            $this->rows('SELECT * FROM assets'),
            $this->rows('SELECT * FROM asset_checkout'),
        ];

        $this->importer()->run(3, '');

        $after = [
            $this->rows('SELECT * FROM DeskReservations_desks'),
            $this->rows('SELECT * FROM DeskReservations'),
            $this->rows('SELECT * FROM Deskreservations_holidays'),
            $this->rows('SELECT * FROM DeskReservations_offsite'),
            $this->rows('SELECT * FROM assets'),
            $this->rows('SELECT * FROM asset_checkout'),
        ];

        self::assertSame($before, $after);
    }

    public function testAnIndefiniteCheckoutRowIsReportedNotImported(): void
    {
        $this->assetType(3, 'Conference Rooms');
        $this->asset(7, 3, 'Board Room');
        $this->checkoutRow(100, assets: 7, from: $this->workday(2) . ' 09:00:00', to: null);

        $result = $this->importer()->run(3, '');

        self::assertCount(1, $result['problems']);
        self::assertSame(0, (int) $this->rows('SELECT COUNT(*) AS n FROM spaces_bookings')[0]['n']);
    }

    public function testDefaultRoomTypePicksConferenceRoomsOverRooms(): void
    {
        $this->assetType(1, 'Rooms');
        $this->assetType(2, 'Conference Rooms');

        self::assertSame(2, $this->importer()->default_room_type());
    }

    public function testDefaultRoomTypeIsNullWithNeither(): void
    {
        $this->assetType(1, 'Vehicles');

        self::assertNull($this->importer()->default_room_type());
    }

    public function testSubmitImportRefusesANonAdminWithNothingWritten(): void
    {
        $this->actAs(99, [3, 901]);
        $this->spaces->is_admin = false;
        $this->drDesk(1, '0101', 'A');

        $out = $this->callSubmitImport(['room_type_id' => '', 'room_calendar' => '']);

        self::assertFalse($out['result']);
        self::assertSame(0, (int) $this->rows('SELECT COUNT(*) AS n FROM spaces')[0]['n']);
    }

    public function testSubmitImportByAnAdminRunsIt(): void
    {
        $this->drDesk(1, '0101', 'A');

        $out = $this->callSubmitImport(['room_type_id' => '', 'room_calendar' => '']);

        self::assertTrue($out['result']);
        self::assertSame(1, (int) $this->rows('SELECT COUNT(*) AS n FROM spaces')[0]['n']);
        self::assertStringContainsString('1 desk', $out['report']);
    }

    /* =====================================================================
     * THE IMPORT LINK AND SCREEN
     * ================================================================== */

    public function testTheImportLinkShowsOnlyBeforeTheSwitchWithSomethingToImport(): void
    {
        $this->person(28, 'Kevin', 'Bruce');
        $this->drDesk(1, '0101', 'A');
        $this->spaces->spaces_live_override = false;

        self::assertStringContainsString('href="/apps/spaces/m~/import"', $this->spaces->rout_rooms());

        $this->spaces->spaces_live_override = true;
        self::assertStringNotContainsString('href="/apps/spaces/m~/import"', $this->spaces->rout_rooms());
    }

    public function testSourcesPresentChecksForDeskReservations(): void
    {
        $db = new \Tests\Support\SqliteDB();
        SpacesSchema::create($db);
        $core = (new \ReflectionClass(\estuaries\Core::class))->newInstanceWithoutConstructor();
        $core->db = $db;

        self::assertFalse(Importer::sources_present($core), 'neither table exists yet');

        SpacesSchema::sources($db);
        self::assertTrue(Importer::sources_present($core), 'the DeskReservations table alone is enough');
    }

    public function testRoutImportShowsTheFormToAnAdmin(): void
    {
        $this->drDesk(1, '0101', 'A');

        $out = $this->spaces->rout_import();

        self::assertStringContainsString('room_type_id', $out);
        self::assertStringContainsString('Bring them in', $out);
    }

    public function testRoutImportRefusesANonAdmin(): void
    {
        $this->actAs(99, [3, 901]);
        $this->spaces->is_admin = false;
        $this->drDesk(1, '0101', 'A');

        self::assertStringContainsString('Spaces admins', $this->spaces->rout_import());
    }
}
