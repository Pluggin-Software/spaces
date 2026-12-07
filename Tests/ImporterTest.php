<?php
declare(strict_types=1);

namespace estuaries_modules\Spaces\Tests;

use estuaries\Core;
use estuaries\Settings;
use estuaries_modules\Spaces\DeskBookings;
use estuaries_modules\Spaces\Importer;
use estuaries_modules\Spaces\Tests\Support\RecordingCalendar;
use estuaries_modules\Spaces\Tests\Support\SpacesHarness;
use estuaries_modules\Spaces\Tests\Support\SpacesSchema;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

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
     * Makes the next, and every subsequent, insert into $table whose
     * $column equals $sentinel fail — a genuine SQLite trigger abort,
     * caught by DB::query() exactly as a real constraint violation or a
     * full disk would be (root CLAUDE.md, "DB does not throw on bad SQL"),
     * for C1's fix-round tests. SqliteDB is final (cannot be subclassed
     * into a decorating test double), so the failure is injected at the
     * database level instead: the fixture row this test wants to fail
     * carries $sentinel in $column, and every other row is untouched.
     */
    private function failInsertsInto(string $table, string $column, string $sentinel): void
    {
        $this->db->exec(
            "CREATE TRIGGER fail_{$table}_{$column}
             BEFORE INSERT ON {$table}
             WHEN NEW.{$column} = '{$sentinel}'
             BEGIN SELECT RAISE(ABORT, 'simulated failure'); END"
        );
    }

    /** Lifts an earlier failInsertsInto(), for a test whose second run must succeed. */
    private function stopFailingInsertsInto(string $table, string $column): void
    {
        $this->db->exec("DROP TRIGGER IF EXISTS fail_{$table}_{$column}");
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
        int $deleted = 0,
        ?int $indefinite_lease = null
    ): void {
        $row = [
            'asset_checkout_id'  => $id,
            'assets_id'          => $assets,
            'submitter_user_id'  => 28,
            'user_id'            => 28,
            'users_external_id'  => 0,
            'from_date'          => $from,
            'to_date'            => $to,
            // AssetManager's unassign_asset() ENDS an indefinite lease by
            // setting to_date and leaving indefinite_lease at 1 — a real
            // row can therefore have both a to_date AND indefinite_lease
            // = 1 (Fix round 1 finding I1), which $indefinite_lease lets a
            // test build directly rather than only through $to === null.
            'indefinite_lease'   => $indefinite_lease ?? ($to === null ? 1 : 0),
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

    /** A live Desk Reservations page, published by default — pass published: false for Fix round 2's N7 test. */
    private function drPage(string $roles, bool $published = true): void
    {
        $this->insertRow('core_pages', [
            'core_sites_id' => 1,
            'module_id'     => 'DeskReservations',
            'roles'         => $roles,
            'is_published'  => $published ? 1 : 0,
            'deleted'       => 0,
        ]);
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

    /**
     * Fix round 1, finding I3 (decided): run() grants ONLY [Spaces] Admin
     * and [Spaces] Approver — [Spaces] User waits for Switchover's own
     * Switch (Task 15), which will call user_grantees() rather than this.
     */
    public function testADeskReservationsAdminHolderGetsOnlySpacesAdmin(): void
    {
        $this->drRoles();
        $this->grant(41, 50);

        $result = $this->importer()->run(null, '');

        self::assertTrue($this->holds(41, 900), 'DR Admin holder becomes Spaces Admin');
        self::assertFalse($this->holds(41, 901), 'the importer no longer grants Spaces User itself');
        self::assertFalse($this->holds(41, 902));
        self::assertSame(1, $result['roles']);
    }

    public function testACheckoutApproverHolderGetsOnlySpacesApprover(): void
    {
        $this->drRoles();
        $this->grant(42, 60);

        $result = $this->importer()->run(null, '');

        self::assertTrue($this->holds(42, 902), 'Checkout Approver holder becomes Spaces Approver');
        self::assertFalse($this->holds(42, 900));
        self::assertFalse($this->holds(42, 901), 'the importer no longer grants Spaces User itself');
        self::assertSame(1, $result['roles']);
    }

    public function testADeskReservationsUserHolderGetsNothingFromRunButIsAGrantee(): void
    {
        $this->drRoles();
        $this->grant(43, 51); // [Desk Reservations] User

        $result = $this->importer()->run(null, '');

        self::assertFalse($this->holds(43, 900));
        self::assertFalse($this->holds(43, 901));
        self::assertFalse($this->holds(43, 902));
        self::assertSame(0, $result['roles']);
        self::assertContains(43, $this->importer()->user_grantees());
    }

    public function testASecondRunGrantsNothingTwice(): void
    {
        $this->drRoles();
        $this->grant(41, 50);
        $this->grant(42, 60);

        $first = $this->importer()->run(null, '');
        self::assertSame(2, $first['roles']);

        $second = $this->importer()->run(null, '');
        self::assertSame(0, $second['roles'], 'a second run grants nothing twice');
    }

    /** Fix round 1: "holders of each listed role" is exercised with someone actually holding a role the page lists (not blank, not '3'). */
    public function testUserGranteesIncludesHoldersOfARoleNamedOnThePage(): void
    {
        $this->drRoles();
        $this->drPage('51');
        $this->grant(46, 51); // holds [Desk Reservations] User, which the page also names

        self::assertContains(46, $this->importer()->user_grantees());
    }

    /** Fix round 1: a blank page roles means every active, not-deleted account — exercised against user_grantees(), never run() (I3 decision). */
    public function testUserGranteesIncludesEveryoneWhenTheOldPageWasOpenToEveryone(): void
    {
        $this->drPage('');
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

        $grantees = $this->importer()->user_grantees();

        self::assertContains(71, $grantees);
        self::assertContains(72, $grantees);
        self::assertNotContains(73, $grantees, 'an inactive account is not a grantee');

        self::assertSame(0, $this->importer()->run(null, '')['roles'], 'run() grants nothing from the old page');
    }

    /** Fix round 1: '3' (Authenticated User) listed among other roles also means everyone, same as a blank list. */
    public function testUserGranteesTreatsRoleThreeTheSameAsBlank(): void
    {
        $this->drPage('3');
        $this->db->insert(
            'INSERT INTO user_registry (user_id, username, user_email, active, deleted) VALUES (71, \'one\', \'one@example.com\', 1, 0)'
        );

        self::assertContains(71, $this->importer()->user_grantees());
    }

    /**
     * Fix round 1: grantFromOldPage()/oldPageUserIds() must union EVERY
     * live Desk Reservations page, not just one. Role 70 is named on the
     * deleted page ONLY — unlike 50/51/60, it is none of the four roles
     * user_grantees() also unions directly, so the only way holder 48
     * could become a grantee is through that page, and it must not.
     */
    public function testUserGranteesUnionsEveryLiveDeskReservationsPage(): void
    {
        $this->drRoles();
        $this->insertRow('user_roles', ['user_roles_id' => 70, 'role_name' => '[Some Dept] Staff', 'app_owner' => 'DeskReservations', 'deleted' => 0]);

        $this->insertRow('core_pages', ['core_sites_id' => 1, 'module_id' => 'DeskReservations', 'roles' => '51', 'is_published' => 1, 'deleted' => 0]);
        $this->insertRow('core_pages', ['core_sites_id' => 1, 'module_id' => 'DeskReservations', 'roles' => '60', 'is_published' => 1, 'deleted' => 0]);
        $this->insertRow('core_pages', ['core_sites_id' => 1, 'module_id' => 'DeskReservations', 'roles' => '70', 'is_published' => 1, 'deleted' => 1]); // deleted: must not count

        $this->grant(46, 51);
        $this->grant(47, 60);
        $this->grant(48, 70);

        $grantees = $this->importer()->user_grantees();

        self::assertContains(46, $grantees, 'page 1 role');
        self::assertContains(47, $grantees, 'page 2 role');
        self::assertNotContains(48, $grantees, 'a deleted page never counts');
    }

    /** Fix round 2, finding N7: an unpublished page never contributes grantees, even with blank roles — which would otherwise mean everyone. */
    public function testAnUnpublishedPageWithBlankRolesGrantsNobody(): void
    {
        $this->drPage('', published: false);
        $this->db->insert(
            'INSERT INTO user_registry (user_id, username, user_email, active, deleted) VALUES (:id, :u, :e, 1, 0)',
            ['id' => 81, 'u' => 'x', 'e' => 'x@example.com']
        );

        self::assertSame([], $this->importer()->user_grantees());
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
                'added'        => ['desk_booking' => 0],
                'total'        => ['desk' => 19, 'room' => 2, 'desk_booking' => 1000, 'room_booking' => 204],
                'roles'        => 0,
                'problems'     => [],
                // only a run AFTER the first says "since last time" (Fix round 1 minor).
                'had_previous' => true,
            ])
        );
    }

    /** Fix round 1 minor: on the very first run ever (nothing was ever mapped before it), there is no "last time" to refer to. */
    public function testTheSummaryOmitsTheNothingNewClauseOnTheVeryFirstRun(): void
    {
        self::assertSame(
            '0 desks, 0 rooms, 0 bookings.',
            Importer::summary([
                'added'        => [],
                'total'        => [],
                'roles'        => 0,
                'problems'     => [],
                'had_previous' => false,
            ])
        );
    }

    /** Fix round 1 minor: "N new" counts only desks, rooms and bookings — never holidays or off-site days, which the sentence itself never mentions. */
    public function testTheSummaryCountsOnlyDesksRoomsAndBookingsAsNew(): void
    {
        self::assertSame(
            '0 desks, 0 rooms, 0 bookings, and nothing new since last time.',
            Importer::summary([
                'added'        => ['holiday' => 5, 'offsite' => 3],
                'total'        => [],
                'roles'        => 0,
                'problems'     => [],
                'had_previous' => true,
            ])
        );
    }

    public function testHadPreviousIsFalseOnTheFirstRunAndTrueAfter(): void
    {
        $this->drDesk(1, '0101', 'A');

        $first = $this->importer()->run(null, '');
        self::assertFalse($first['had_previous']);

        $second = $this->importer()->run(null, '');
        self::assertTrue($second['had_previous']);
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

    /**
     * Fix round 1, finding I1: AssetManager's unassign_asset() ENDS an
     * indefinite lease by setting to_date and leaving indefinite_lease at
     * 1 — a row with a real to_date is still an owner assignment, not a
     * booking, and must be skipped and reported the same as an open one.
     */
    public function testAnEndedIndefiniteLeaseWithAToDateIsReportedNotImported(): void
    {
        $this->assetType(3, 'Conference Rooms');
        $this->asset(7, 3, 'Board Room');
        $this->checkoutRow(
            100,
            assets: 7,
            from: $this->workday(2) . ' 09:00:00',
            to: $this->workday(2) . ' 17:00:00',
            indefinite_lease: 1
        );

        $result = $this->importer()->run(3, '');

        self::assertCount(1, $result['problems']);
        self::assertStringContainsString('owner assignment', $result['problems'][0]);
        self::assertSame(0, (int) $this->rows('SELECT COUNT(*) AS n FROM spaces_bookings')[0]['n']);
    }

    /** Fix round 1 minor: several owner assignments on the same room total into one problem line, not one per row. */
    public function testOwnerAssignmentProblemsAreTotaledPerRoom(): void
    {
        $this->assetType(3, 'Conference Rooms');
        $this->asset(7, 3, 'Board Room');
        $this->checkoutRow(100, assets: 7, from: $this->workday(2) . ' 09:00:00', to: null);
        $this->checkoutRow(101, assets: 7, from: $this->workday(3) . ' 09:00:00', to: null);

        $result = $this->importer()->run(3, '');

        self::assertCount(1, $result['problems']);
        self::assertStringContainsString('Board Room', $result['problems'][0]);
        self::assertStringContainsString('2 owner assignments', $result['problems'][0]);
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

    /** Fix round 1, finding I2: choosing "None" must be remembered, not re-guessed from a type named like a room next time. */
    public function testChoosingNoneIsRememberedAcrossRuns(): void
    {
        $this->assetType(3, 'Conference Rooms');

        $this->importer()->run(null, '');

        self::assertNull($this->importer()->default_room_type(), 'an explicit None must stick, even though a matching type exists');
    }

    /** Fix round 1, finding I2: a saved room type that no longer names a live asset type also gives null, not a fallback guess. */
    public function testASavedRoomTypeNoLongerPresentGivesNull(): void
    {
        $this->assetType(3, 'Conference Rooms');
        $this->importer()->run(3, '');

        $this->db->delete('DELETE FROM asset_types WHERE asset_types_id = 3', []);

        self::assertNull($this->importer()->default_room_type());
    }

    /** Fix round 1, finding I2: with nothing ever saved, the calendar picker falls back to Checkout's own default. */
    public function testDefaultRoomCalendarFallsBackToCheckoutBeforeAnyRun(): void
    {
        self::assertSame('c_3lgbs09h8hif6bhcn4jr7pjae4@group.calendar.google.com', $this->importer()->default_room_calendar());
    }

    /** Fix round 1, finding I2: an explicit blank calendar must stay blank, with no fallback to Checkout's, once a run has saved it. */
    public function testASavedBlankRoomCalendarStaysBlankAfterARun(): void
    {
        $this->importer()->run(null, '');

        self::assertSame('', $this->importer()->default_room_calendar());
    }

    public function testASavedRoomCalendarIsRememberedAfterARun(): void
    {
        $this->importer()->run(null, 'rooms@example.test');

        self::assertSame('rooms@example.test', $this->importer()->default_room_calendar());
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

    /** Fix round 1 minor: a posted room_type_id that is not in room_types() (stale page, a tampered request) is treated as None. */
    public function testSubmitImportTreatsAnUnknownRoomTypeAsNone(): void
    {
        $this->assetType(3, 'Conference Rooms');
        $this->drDesk(1, '0101', 'A');

        $out = $this->callSubmitImport(['room_type_id' => '999', 'room_calendar' => '']);

        self::assertTrue($out['result']);
        self::assertSame(0, (int) $this->rows("SELECT COUNT(*) AS n FROM spaces WHERE kind = 'room'")[0]['n']);
    }

    /* =====================================================================
     * FIX ROUND 1, FINDING C1: THE MAP IS ATOMIC WITH THE ROW IT MAPS
     * ================================================================== */

    /** C1: a genuine insert failure leaves the row unmapped and reported, and imports none of its bookings. */
    public function testAFailedInsertLeavesTheRowUnmappedAndReportedAndSkipsItsBookings(): void
    {
        $this->expects_db_errors = true; // the trigger-forced insert failure is genuine (Fix round 2, N5).
        $this->failInsertsInto('spaces', 'room_number', 'FAILME');
        $this->drDesk(1, 'FAILME', 'A');
        $this->drBooking(10, desk: 1, user: 28, date: $this->workday(3));

        $result = $this->importer()->run(null, '');

        self::assertSame(0, $result['added']['desk']);
        self::assertSame(0, $result['added']['desk_booking'], 'the desk never got mapped, so its booking is skipped too');
        self::assertSame(0, (int) $this->rows('SELECT COUNT(*) AS n FROM spaces')[0]['n']);
        self::assertSame(0, (int) $this->rows('SELECT COUNT(*) AS n FROM spaces_bookings')[0]['n']);
        self::assertSame(0, (int) $this->rows("SELECT COUNT(*) AS n FROM spaces_import_map WHERE source = 'desk'")[0]['n'], 'a failed insert must leave no orphan map row');
        self::assertNotEmpty($result['problems']);
    }

    /**
     * C1/N1: a map row already claimed (new_id 0, simulating a leftover
     * claim) makes the step skip, with no duplicate — and, since Fix round
     * 2 finding N1, is reported by name rather than silently skipped, so a
     * stuck row is never invisible.
     */
    public function testAMapRowAlreadyClaimedAtNewIdZeroIsSkippedWithNoDuplicate(): void
    {
        $this->expects_db_errors = true; // the claim's own UNIQUE collision is genuine (Fix round 2, N5).
        $this->drDesk(1, '0101', 'A');
        $this->insertRow('spaces_import_map', [
            'source'      => 'desk',
            'old_id'      => 1,
            'new_id'      => 0,
            'imported_at' => '2026-01-01 00:00:00',
            'adopted'     => 0,
        ]);

        $result = $this->importer()->run(null, '');

        self::assertSame(0, $result['added']['desk']);
        self::assertSame(0, (int) $this->rows('SELECT COUNT(*) AS n FROM spaces')[0]['n']);
        self::assertSame(1, (int) $this->rows("SELECT COUNT(*) AS n FROM spaces_import_map WHERE source = 'desk' AND old_id = 1")[0]['n'], 'no duplicate claim row');
        self::assertNotEmpty($result['problems'], 'Fix round 2, N1: a stuck claim is reported, not silently skipped');
        self::assertStringContainsString('claimed by an earlier run that never finished', $result['problems'][0]);
    }

    /** C1: a failed run halfway, followed by a second run, gives exactly one copy of each row. */
    public function testAFailedRunHalfwayThenASecondRunGivesExactlyOneCopyOfEachRow(): void
    {
        $this->expects_db_errors = true; // the trigger-forced insert failure is genuine (Fix round 2, N5).
        $this->failInsertsInto('spaces', 'room_number', 'FAILME');
        $this->drDesk(1, 'FAILME', 'A');
        $this->drDesk(2, '0102', 'B');

        $first = $this->importer()->run(null, '');
        self::assertSame(1, $first['added']['desk'], 'the FAILME desk fails on this run; the other succeeds');

        $this->stopFailingInsertsInto('spaces', 'room_number');

        $second = $this->importer()->run(null, '');
        self::assertSame(1, $second['added']['desk'], 'the one that failed is retried, not stuck');

        self::assertSame(2, (int) $this->rows("SELECT COUNT(*) AS n FROM spaces WHERE kind = 'desk'")[0]['n'], 'exactly one copy of each desk, no duplicates');
    }

    /** N1: the UPDATE that records new_id/adopted failing rolls the WHOLE claim back — the row's own insert (already made by $make()) goes with it, not just the map row. */
    public function testAFailedMapUpdateRollsBackTheWholeClaimAndReportsIt(): void
    {
        $this->expects_db_errors = true; // the trigger-forced UPDATE failure is genuine (Fix round 2, N5).
        $this->drDesk(1, '0101', 'A');
        $this->db->exec(
            "CREATE TRIGGER fail_update_spaces_import_map
             BEFORE UPDATE ON spaces_import_map
             WHEN NEW.source = 'desk' AND NEW.old_id = 1
             BEGIN SELECT RAISE(ABORT, 'simulated failure'); END"
        );

        $result = $this->importer()->run(null, '');

        self::assertSame(0, $result['added']['desk']);
        self::assertSame(0, (int) $this->rows('SELECT COUNT(*) AS n FROM spaces')[0]['n'], 'the desk insert rolls back too, since the update failed in the same transaction');
        self::assertSame(0, (int) $this->rows("SELECT COUNT(*) AS n FROM spaces_import_map WHERE source = 'desk' AND old_id = 1")[0]['n'], 'the claim rolls back too, so the next run can retry');
        self::assertNotEmpty($result['problems']);
    }

    /** N3: begin_transaction() returning false (another transaction already open) is reported once, not once per row, and nothing is written. */
    public function testABeginTransactionFailureReportsOnceAndWritesNothing(): void
    {
        $this->drDesk(1, '0101', 'A');
        $this->drDesk(2, '0102', 'B');
        $this->drRoles();
        $this->grant(41, 50); // [Desk Reservations] Admin holder, so grantOne() hits the same path.
        self::assertTrue($this->db->begin_transaction(), 'opens the OUTER transaction every claim then nests into');

        $result = $this->importer()->run(null, '');

        $this->db->roll_back();

        self::assertSame(0, $result['added']['desk']);
        self::assertSame(0, $result['roles']);
        self::assertSame(0, (int) $this->rows('SELECT COUNT(*) AS n FROM spaces')[0]['n']);
        $matches = array_filter(
            $result['problems'],
            static fn (string $p): bool => str_contains($p, 'could not start a transaction')
        );
        self::assertCount(1, $matches, 'the message is reported once, not once per row or per grant');
    }

    /* =====================================================================
     * FIX ROUND 2, FINDING N4: THE role_grant MAP ROWS
     * ================================================================== */

    /** N4: run() writes one role_grant map row per grant: old_id the new user_roles_lu row's own id, new_id the role id, adopted 0. */
    public function testARoleGrantWritesItsOwnRoleGrantMapRow(): void
    {
        $this->drRoles();
        $this->grant(41, 50); // [Desk Reservations] Admin holder -> [Spaces] Admin (900)

        $this->importer()->run(null, '');

        $urlu = (int) $this->rows(
            'SELECT urlu_id FROM user_roles_lu WHERE user_id = 41 AND user_roles_id = 900'
        )[0]['urlu_id'];
        $map = $this->rows("SELECT old_id, new_id, adopted FROM spaces_import_map WHERE source = 'role_grant'");

        self::assertCount(1, $map);
        self::assertSame($urlu, (int) $map[0]['old_id']);
        self::assertSame(900, (int) $map[0]['new_id']);
        self::assertSame(0, (int) $map[0]['adopted']);
    }

    /** N4: a grant whose own role_grant map row fails to insert is rolled back entirely — no user_roles_lu row is left, and it is not counted. */
    public function testARoleGrantWhoseMapInsertFailsRollsBackTheGrantToo(): void
    {
        $this->expects_db_errors = true; // the trigger-forced map insert failure is genuine (Fix round 2, N5).
        $this->drRoles();
        $this->grant(41, 50); // [Desk Reservations] Admin holder
        $this->failInsertsInto('spaces_import_map', 'source', 'role_grant');

        $result = $this->importer()->run(null, '');

        self::assertSame(0, $result['roles']);
        self::assertFalse($this->holds(41, 900), 'the grant rolls back when its own map row fails to insert');
        self::assertSame(0, (int) $this->rows("SELECT COUNT(*) AS n FROM spaces_import_map WHERE source = 'role_grant'")[0]['n']);
    }

    /**
     * Important 4 (final review): a role grant whose own map row fails to
     * insert used to roll back with no problem line at all. It must now
     * report a plain line AND count as a hard failure, so Switchover can
     * tell a genuine failure apart from a merely informational line.
     */
    public function testARoleGrantFailureReportsAProblemAndCountsAsAHardFailure(): void
    {
        $this->expects_db_errors = true;
        $this->drRoles();
        $this->grant(41, 50); // [Desk Reservations] Admin holder
        $this->failInsertsInto('spaces_import_map', 'source', 'role_grant');

        $result = $this->importer()->run(null, '');

        self::assertNotEmpty(array_filter(
            $result['problems'],
            static fn (string $p): bool => str_contains($p, 'Could not grant a Spaces role')
        ));
        self::assertNotEmpty(array_filter(
            $result['hard_failures'],
            static fn (string $p): bool => str_contains($p, 'Could not grant a Spaces role')
        ));
    }

    /** A claimed-but-stuck row (an earlier run that never finished) must count as a hard failure, not merely a problem line. */
    public function testAClaimStuckByAnEarlierRunCountsAsAHardFailure(): void
    {
        $this->expects_db_errors = true;
        $this->insertRow('DeskReservations_desks', ['DeskReservations_desks_id' => 1, 'room_number' => '0101', 'desk_number' => 'A']);
        $this->insertRow('spaces_import_map', ['source' => 'desk', 'old_id' => 1, 'new_id' => 0, 'imported_at' => date('Y-m-d H:i:s'), 'adopted' => 0]);

        $result = $this->importer()->run(null, '');

        self::assertNotEmpty(array_filter(
            $result['hard_failures'],
            static fn (string $p): bool => str_contains($p, 'claimed by an earlier run that never finished')
        ));
    }

    /** A plain informational line (a collision imported as canceled) must never count as a hard failure. */
    public function testACollisionProblemIsNotAHardFailure(): void
    {
        $this->drDesk(1, '0101', 'A');
        $this->importer()->run(null, '');
        $new_desk_id = $this->importer()->mapped('desk', 1);

        $date = $this->workday(5);
        [$starts_at, $ends_at] = DeskBookings::day_bounds($date);
        $this->db->insert(
            'INSERT INTO spaces_bookings (spaces_id, submitter_user_id, starts_at, ends_at, status, slot_key)
             VALUES (:id, 28, :s, :e, \'booked\', :slot)',
            ['id' => $new_desk_id, 's' => $starts_at, 'e' => $ends_at, 'slot' => DeskBookings::slot_key($new_desk_id, $date)]
        );
        $this->drBooking(10, desk: 1, user: 28, date: $date);

        $result = $this->importer()->run(null, '');

        self::assertNotEmpty($result['problems']);
        self::assertSame([], $result['hard_failures']);
    }

    /* =====================================================================
     * FIX ROUND 1, FINDING I4: THE MISSING TESTS
     * ================================================================== */

    public function testASlotKeyCollisionImportsAsCanceledWithAProblemLine(): void
    {
        $this->drDesk(1, '0101', 'A');
        $this->importer()->run(null, '');
        $new_desk_id = $this->importer()->mapped('desk', 1);
        self::assertNotNull($new_desk_id);

        $date = $this->workday(5);
        [$starts_at, $ends_at] = DeskBookings::day_bounds($date);
        $this->db->insert(
            'INSERT INTO spaces_bookings (spaces_id, submitter_user_id, starts_at, ends_at, status, slot_key)
             VALUES (:id, 28, :s, :e, \'booked\', :slot)',
            ['id' => $new_desk_id, 's' => $starts_at, 'e' => $ends_at, 'slot' => DeskBookings::slot_key($new_desk_id, $date)]
        );

        $this->drBooking(10, desk: 1, user: 28, date: $date);

        $result = $this->importer()->run(null, '');

        $rows = $this->rows(
            'SELECT status, slot_key FROM spaces_bookings WHERE spaces_id = :id AND status = \'canceled\'',
            ['id' => $new_desk_id]
        );
        self::assertCount(1, $rows);
        self::assertNull($rows[0]['slot_key']);
        self::assertNotEmpty($result['problems']);
        self::assertStringContainsString('already held in Spaces', $result['problems'][0]);
    }

    public function testStatusPrefersCanceledOverDeniedWhenBothApply(): void
    {
        $this->assetType(3, 'Conference Rooms');
        $this->asset(7, 3, 'Board Room');
        $this->checkoutRow(
            100,
            assets: 7,
            from: $this->workday(2) . ' 09:00:00',
            to: $this->workday(2) . ' 10:00:00',
            deny: 'No',
            deleted: 1
        );

        $this->importer()->run(3, '');

        self::assertSame('canceled', $this->rows('SELECT status FROM spaces_bookings')[0]['status']);
    }

    public function testApprovedByIsCopiedAndZeroBecomesNull(): void
    {
        $this->assetType(3, 'Conference Rooms');
        $this->asset(7, 3, 'Board Room');
        $this->checkoutRow(100, assets: 7, from: $this->workday(2) . ' 09:00:00', to: $this->workday(2) . ' 10:00:00', requires_auth: 1, authorized: 55);
        $this->checkoutRow(101, assets: 7, from: $this->workday(3) . ' 09:00:00', to: $this->workday(3) . ' 10:00:00', requires_auth: 0, authorized: 0);

        $this->importer()->run(3, '');

        $rows = $this->rows('SELECT approved_by FROM spaces_bookings ORDER BY spaces_bookings_id');
        self::assertSame(55, (int) $rows[0]['approved_by']);
        self::assertNull($rows[1]['approved_by']);
    }

    public function testUserIdAndExternalIdZeroBecomeNullOnDeskBookings(): void
    {
        $this->drDesk(1, '0101', 'A');
        $this->drBooking(10, desk: 1, user: 0, date: $this->workday(2), extra: ['users_external_id' => 0, 'submitter_user_id' => 28]);

        $this->importer()->run(null, '');

        $row = $this->rows('SELECT user_id, users_external_id FROM spaces_bookings')[0];
        self::assertNull($row['user_id']);
        self::assertNull($row['users_external_id']);
    }

    public function testUserIdAndExternalIdZeroBecomeNullOnRoomBookings(): void
    {
        $this->assetType(3, 'Conference Rooms');
        $this->asset(7, 3, 'Board Room');
        $day = $this->workday(2);
        $this->insertRow('asset_checkout', [
            'asset_checkout_id'  => 100,
            'assets_id'          => 7,
            'submitter_user_id'  => 0,
            'user_id'            => 0,
            'users_external_id'  => 0,
            'from_date'          => "$day 09:00:00",
            'to_date'            => "$day 10:00:00",
            'indefinite_lease'   => 0,
            'checkout_reason'    => 'Meeting',
            'requires_auth'      => 0,
            'authorized_user_id' => 0,
            'deny_reason'        => null,
            'mdsg_accounts_id'   => 0,
            'google_calendar_id' => null,
            'date_added'         => "$day 09:00:00",
            'date_updated'       => "$day 09:00:00",
            'deleted'            => 0,
        ]);

        $this->importer()->run(3, '');

        $row = $this->rows('SELECT user_id, users_external_id FROM spaces_bookings')[0];
        self::assertNull($row['user_id']);
        self::assertNull($row['users_external_id']);
    }

    public function testADeletedDeskIsStillImported(): void
    {
        $this->drDesk(1, '0101', 'A', ['deleted' => 1]);

        $this->importer()->run(null, '');

        self::assertSame(1, (int) $this->rows("SELECT COUNT(*) AS n FROM spaces WHERE kind = 'desk' AND deleted = 1")[0]['n']);
    }

    public function testADeletedRoomIsStillImported(): void
    {
        $this->assetType(3, 'Conference Rooms');
        $this->asset(7, 3, 'Board Room', ['deleted' => 1]);

        $this->importer()->run(3, '');

        self::assertSame(1, (int) $this->rows("SELECT COUNT(*) AS n FROM spaces WHERE kind = 'room' AND deleted = 1")[0]['n']);
    }

    public function testAHolidayAdoptedOntoAnExistingRowIsMarkedAdopted(): void
    {
        $date = $this->workday(10);
        $this->db->insert('INSERT INTO spaces_holidays (date, deleted) VALUES (:d, 0)', ['d' => $date]);
        $this->drHoliday(1, $date);

        $this->importer()->run(null, '');

        self::assertSame(1, (int) $this->rows("SELECT adopted FROM spaces_import_map WHERE source = 'holiday' AND old_id = 1")[0]['adopted']);
    }

    public function testAnOffsiteRowAdoptedOntoAnExistingRowIsMarkedAdopted(): void
    {
        $date = $this->workday(11);
        $this->db->insert(
            "INSERT INTO spaces_offsite (user_id, submitter_user_id, date, location, deleted) VALUES (28, 28, :d, 'Home', 0)",
            ['d' => $date]
        );
        $this->drOffsite(1, 28, $date, 'Home');

        $this->importer()->run(null, '');

        self::assertSame(1, (int) $this->rows("SELECT adopted FROM spaces_import_map WHERE source = 'offsite' AND old_id = 1")[0]['adopted']);
    }

    public function testAFreshlyCreatedDeskIsNotAdopted(): void
    {
        $this->drDesk(1, '0101', 'A');

        $this->importer()->run(null, '');

        self::assertSame(0, (int) $this->rows("SELECT adopted FROM spaces_import_map WHERE source = 'desk' AND old_id = 1")[0]['adopted']);
    }

    public function testTheDeskCalendarFallsBackToConfigWhenNoSettingIsSaved(): void
    {
        $this->core->config['api']['reservations_calendar_id'] = 'fallback@example.test';

        $this->importer()->run(null, '');

        self::assertSame('fallback@example.test', Settings::get($this->core, \estuaries_modules\Spaces\Spaces::DESK_CALENDAR));
    }

    public function testRoomTypeAndCalendarSettingsAreSaved(): void
    {
        $this->assetType(3, 'Conference Rooms');

        $this->importer()->run(3, 'rooms@example.test');

        self::assertSame('3', Settings::get($this->core, Importer::ROOM_TYPE_SETTING));
        self::assertSame('rooms@example.test', Settings::get($this->core, Importer::ROOM_CALENDAR_SETTING));
    }

    public function testADeskBookingBelongingToNobodyIsSkipped(): void
    {
        $this->drDesk(1, '0101', 'A');
        $this->drBooking(10, desk: 1, user: 0, date: $this->workday(2), extra: ['submitter_user_id' => 0, 'users_external_id' => 0]);

        $result = $this->importer()->run(null, '');

        self::assertSame(0, $result['added']['desk_booking']);
        self::assertSame(0, (int) $this->rows('SELECT COUNT(*) AS n FROM spaces_bookings')[0]['n']);
    }

    /* =====================================================================
     * RECONCILIATION (Important 2, final review): a row already mapped is
     * reconciled against its current source on every run, since Desk
     * Reservations and Checkout stay the live record until Switch.
     * ================================================================== */

    public function testReconcileCancelsADeskBookingHardDeletedAtTheSource(): void
    {
        $this->drDesk(1, '0101', 'A');
        $this->drBooking(10, desk: 1, user: 28, date: $this->workday(3));
        $this->importer()->run(null, '');

        $new_id = (int) $this->rows("SELECT new_id FROM spaces_import_map WHERE source = 'desk_booking' AND old_id = 10")[0]['new_id'];
        self::assertSame('booked', $this->rows("SELECT status FROM spaces_bookings WHERE spaces_bookings_id = {$new_id}")[0]['status']);

        //canceled at the source: DeskReservations has no deleted column, so
        //cancelling there is a hard DELETE.
        $this->db->delete('DELETE FROM DeskReservations WHERE DeskReservations_id = :id', ['id' => 10]);

        $second = $this->importer()->run(null, '');

        self::assertSame(1, $second['reconciled']['desk_booking']);
        $row = $this->rows("SELECT status, slot_key FROM spaces_bookings WHERE spaces_bookings_id = {$new_id}")[0];
        self::assertSame('canceled', $row['status']);
        self::assertNull($row['slot_key']);
        self::assertStringContainsString('Updated 1 booking that changed since the last run.', implode(' ', $second['problems']));
    }

    public function testReconcileTakesANewTimeForARoomBookingMovedAtTheSource(): void
    {
        $this->assetType(3, 'Conference Rooms');
        $this->asset(7, 3, 'Board Room');
        $day = $this->workday(6);
        $this->checkoutRow(100, assets: 7, from: "$day 09:00:00", to: "$day 10:00:00");
        $this->importer()->run(3, '');

        $new_id = (int) $this->rows("SELECT new_id FROM spaces_import_map WHERE source = 'room_booking' AND old_id = 100")[0]['new_id'];

        //moved at the source, in Checkout.
        $this->db->update(
            'UPDATE asset_checkout SET from_date = :f, to_date = :t WHERE asset_checkout_id = 100',
            ['f' => "$day 13:00:00", 't' => "$day 14:00:00"]
        );

        $second = $this->importer()->run(3, '');

        self::assertSame(1, $second['reconciled']['room_booking']);
        $row = $this->rows("SELECT starts_at, ends_at, status FROM spaces_bookings WHERE spaces_bookings_id = {$new_id}")[0];
        self::assertSame("$day 13:00:00", $row['starts_at']);
        self::assertSame("$day 14:00:00", $row['ends_at']);
        self::assertSame('booked', $row['status']);
    }

    public function testReconcileCancelsARoomBookingCanceledAtTheSource(): void
    {
        $this->assetType(3, 'Conference Rooms');
        $this->asset(7, 3, 'Board Room');
        $day = $this->workday(6);
        $this->checkoutRow(100, assets: 7, from: "$day 09:00:00", to: "$day 10:00:00");
        $this->importer()->run(3, '');

        $new_id = (int) $this->rows("SELECT new_id FROM spaces_import_map WHERE source = 'room_booking' AND old_id = 100")[0]['new_id'];

        //canceled at the source, in Checkout: deleted = 1.
        $this->db->update('UPDATE asset_checkout SET deleted = 1 WHERE asset_checkout_id = 100', []);

        $second = $this->importer()->run(3, '');

        self::assertSame(1, $second['reconciled']['room_booking']);
        self::assertSame('canceled', $this->rows("SELECT status FROM spaces_bookings WHERE spaces_bookings_id = {$new_id}")[0]['status']);
    }

    /** An adopted row (never one the importer created) must never be reconciled, even if its source looks gone. */
    public function testReconcileLeavesAnAdoptedRowUntouched(): void
    {
        $new_id = (int) $this->db->insert(
            "INSERT INTO spaces (kind, name, approval, plan_id, deleted) VALUES ('desk', '', 'never', 1, 0)",
            [],
            true
        );
        $booking_id = (int) $this->db->insert(
            "INSERT INTO spaces_bookings (spaces_id, user_id, submitter_user_id, starts_at, ends_at, status, deleted)
             VALUES (:spaces_id, 28, 28, '2026-01-01 00:00:00', '2026-01-01 23:59:00', 'booked', 0)",
            ['spaces_id' => $new_id],
            true
        );
        $this->insertRow('spaces_import_map', [
            'source'      => 'desk_booking',
            'old_id'      => 999,
            'new_id'      => $booking_id,
            'imported_at' => '2026-01-01 00:00:00',
            'adopted'     => 1,
        ]);
        // old_id 999 does not exist in DeskReservations — "gone", exactly
        // like a hard-deleted booking, but this map row is adopted.

        $result = $this->importer()->run(null, '');

        self::assertSame(0, $result['reconciled']['desk_booking']);
        self::assertSame('booked', $this->rows("SELECT status FROM spaces_bookings WHERE spaces_bookings_id = {$booking_id}")[0]['status']);
    }

    /** A booking made natively in Spaces (no map row at all) is never read, let alone written, by reconcile(). */
    public function testReconcileLeavesASpacesNativeBookingUntouched(): void
    {
        $spaces_id = (int) $this->db->insert(
            "INSERT INTO spaces (kind, name, approval, plan_id, deleted) VALUES ('room', 'Native Room', 'overnight', 1, 0)",
            [],
            true
        );
        $booking_id = (int) $this->db->insert(
            "INSERT INTO spaces_bookings (spaces_id, user_id, submitter_user_id, starts_at, ends_at, status, deleted)
             VALUES (:spaces_id, 28, 28, '2026-01-01 09:00:00', '2026-01-01 10:00:00', 'booked', 0)",
            ['spaces_id' => $spaces_id],
            true
        );

        $result = $this->importer()->run(null, '');

        self::assertSame(0, $result['reconciled']['room_booking']);
        self::assertSame('booked', $this->rows("SELECT status FROM spaces_bookings WHERE spaces_bookings_id = {$booking_id}")[0]['status']);
    }

    /* =====================================================================
     * RECONCILE, FIX ROUND 4 (re-review): a failed read must never cancel
     * or change anything (Important 1); a failed write is a hard failure,
     * not a silent skip (Important 2); room reconcile refreshes spaces_id,
     * approved_by and deleted, and never writes a NULL ends_at for a row
     * that became an owner assignment (Important 3); every read is bulked,
     * never two SELECTs per already-mapped row (Important 4).
     * ================================================================== */

    /**
     * Important 1: DB::select() answers [] on a genuine statement error the
     * same way it does for "no rows" — reconcile must tell the two apart
     * rather than reading a failed read as "the DeskReservations row is
     * gone" and cancelling a booking it never actually looked at.
     */
    public function testReconcileNeverCancelsADeskBookingWhenTheSourceReadFails(): void
    {
        $this->drDesk(1, '0101', 'A');
        $this->drBooking(10, desk: 1, user: 28, date: $this->workday(3));
        $importer = $this->importer();
        $importer->run(null, '');

        $new_id = (int) $this->rows("SELECT new_id FROM spaces_import_map WHERE source = 'desk_booking' AND old_id = 10")[0]['new_id'];

        //the source row really is gone now too — a correct read would
        //cancel this booking, but the read itself must fail first.
        $this->db->delete('DELETE FROM DeskReservations WHERE DeskReservations_id = :id', ['id' => 10]);

        $this->expects_db_errors = true;
        $this->db->exec('ALTER TABLE DeskReservations RENAME COLUMN DeskReservations_id TO DeskReservations_id_renamed');

        $method = new ReflectionMethod(Importer::class, 'reconcileDeskBookings');
        $method->setAccessible(true);
        $problems = [];
        $count = $method->invokeArgs($importer, [&$problems]);

        self::assertSame(0, $count);
        self::assertNotEmpty($importer->hardFailures());
        self::assertSame('booked', $this->rows("SELECT status FROM spaces_bookings WHERE spaces_bookings_id = {$new_id}")[0]['status']);
    }

    /** Important 1, the room side: the same failed-read guard against asset_checkout. */
    public function testReconcileNeverCancelsARoomBookingWhenTheSourceReadFails(): void
    {
        $this->assetType(3, 'Conference Rooms');
        $this->asset(7, 3, 'Board Room');
        $day = $this->workday(6);
        $this->checkoutRow(100, assets: 7, from: "$day 09:00:00", to: "$day 10:00:00");
        $importer = $this->importer();
        $importer->run(3, '');

        $new_id = (int) $this->rows("SELECT new_id FROM spaces_import_map WHERE source = 'room_booking' AND old_id = 100")[0]['new_id'];

        //canceled at the source too — a correct read would cancel this
        //booking, but the read itself must fail first.
        $this->db->update('UPDATE asset_checkout SET deleted = 1 WHERE asset_checkout_id = 100', []);

        $this->expects_db_errors = true;
        $this->db->exec('ALTER TABLE asset_checkout RENAME COLUMN assets_id TO assets_id_renamed');

        $method = new ReflectionMethod(Importer::class, 'reconcileRoomBookings');
        $method->setAccessible(true);
        $problems = [];
        $count = $method->invokeArgs($importer, [&$problems]);

        self::assertSame(0, $count);
        self::assertNotEmpty($importer->hardFailures());
        self::assertSame('booked', $this->rows("SELECT status FROM spaces_bookings WHERE spaces_bookings_id = {$new_id}")[0]['status']);
    }

    /** Important 2: a failed UPDATE must be reported and counted as a hard failure, not a silent skip. */
    public function testReconcileReportsAFailedDeskCancelAsAHardFailure(): void
    {
        $this->drDesk(1, '0101', 'A');
        $this->drBooking(10, desk: 1, user: 28, date: $this->workday(3));
        $this->importer()->run(null, '');

        $new_id = (int) $this->rows("SELECT new_id FROM spaces_import_map WHERE source = 'desk_booking' AND old_id = 10")[0]['new_id'];
        $this->db->delete('DELETE FROM DeskReservations WHERE DeskReservations_id = :id', ['id' => 10]);

        $this->expects_db_errors = true;
        $this->db->exec(
            "CREATE TRIGGER fail_desk_cancel
             BEFORE UPDATE ON spaces_bookings
             WHEN NEW.status = 'canceled'
             BEGIN SELECT RAISE(ABORT, 'simulated failure'); END"
        );

        $second = $this->importer()->run(null, '');

        self::assertSame(0, $second['reconciled']['desk_booking']);
        self::assertNotEmpty($second['hard_failures']);
        self::assertSame('booked', $this->rows("SELECT status FROM spaces_bookings WHERE spaces_bookings_id = {$new_id}")[0]['status']);
    }

    /** Important 3: a room moved at the source is moved in Spaces too, through the room map — not left pointing at its old room forever. */
    public function testReconcileMovesARoomBookingToItsNewRoomAfterAMoveAtTheSource(): void
    {
        $this->assetType(3, 'Conference Rooms');
        $this->asset(7, 3, 'Board Room');
        $this->asset(8, 3, 'Harbor Room');
        $day = $this->workday(6);
        $this->checkoutRow(100, assets: 7, from: "$day 09:00:00", to: "$day 10:00:00");
        $this->importer()->run(3, '');

        $new_id = (int) $this->rows("SELECT new_id FROM spaces_import_map WHERE source = 'room_booking' AND old_id = 100")[0]['new_id'];
        $old_room_spaces_id = (int) $this->rows("SELECT spaces_id FROM spaces_bookings WHERE spaces_bookings_id = {$new_id}")[0]['spaces_id'];
        $new_room_spaces_id = (int) $this->rows("SELECT new_id FROM spaces_import_map WHERE source = 'room' AND old_id = 8")[0]['new_id'];
        self::assertNotSame($old_room_spaces_id, $new_room_spaces_id);

        //moved to a different room at the source, in Checkout.
        $this->db->update('UPDATE asset_checkout SET assets_id = 8 WHERE asset_checkout_id = 100', []);

        $second = $this->importer()->run(3, '');

        self::assertSame(1, $second['reconciled']['room_booking']);
        self::assertSame($new_room_spaces_id, (int) $this->rows("SELECT spaces_id FROM spaces_bookings WHERE spaces_bookings_id = {$new_id}")[0]['spaces_id']);
    }

    /** Important 3: a room moved to an asset never imported into Spaces is left pointing at its current (stale) room — never a guess, never a NULL on a NOT NULL column. */
    public function testReconcileLeavesSpacesIdAloneWhenTheNewRoomIsNotMappedIntoSpaces(): void
    {
        $this->assetType(3, 'Conference Rooms');
        $this->assetType(5, 'Vehicles');
        $this->asset(7, 3, 'Board Room');
        $this->asset(9, 5, 'Van 1');
        $day = $this->workday(6);
        $this->checkoutRow(100, assets: 7, from: "$day 09:00:00", to: "$day 10:00:00");
        $this->importer()->run(3, '');

        $new_id = (int) $this->rows("SELECT new_id FROM spaces_import_map WHERE source = 'room_booking' AND old_id = 100")[0]['new_id'];
        $old_room_spaces_id = (int) $this->rows("SELECT spaces_id FROM spaces_bookings WHERE spaces_bookings_id = {$new_id}")[0]['spaces_id'];

        //moved to an asset never imported into Spaces at all (a different type, never a room here).
        $this->db->update('UPDATE asset_checkout SET assets_id = 9 WHERE asset_checkout_id = 100', []);

        $this->importer()->run(3, '');

        self::assertSame($old_room_spaces_id, (int) $this->rows("SELECT spaces_id FROM spaces_bookings WHERE spaces_bookings_id = {$new_id}")[0]['spaces_id']);
    }

    /** Important 3: approval at the source (requires_auth stays 1; only authorized_user_id changes, Checkout's own approval_approve()) copies approved_by and moves status from pending to booked. */
    public function testReconcileCopiesTheApprovalOntoTheSpacesBooking(): void
    {
        $this->assetType(3, 'Conference Rooms');
        $this->asset(7, 3, 'Board Room');
        $day = $this->workday(6);
        $this->checkoutRow(100, assets: 7, from: "$day 09:00:00", to: "$day 22:00:00", requires_auth: 1);
        $this->importer()->run(3, '');

        $new_id = (int) $this->rows("SELECT new_id FROM spaces_import_map WHERE source = 'room_booking' AND old_id = 100")[0]['new_id'];
        self::assertSame('pending', $this->rows("SELECT status FROM spaces_bookings WHERE spaces_bookings_id = {$new_id}")[0]['status']);

        $this->db->update('UPDATE asset_checkout SET authorized_user_id = 29 WHERE asset_checkout_id = 100', []);

        $second = $this->importer()->run(3, '');

        self::assertSame(1, $second['reconciled']['room_booking']);
        $row = $this->rows("SELECT status, approved_by FROM spaces_bookings WHERE spaces_bookings_id = {$new_id}")[0];
        self::assertSame('booked', $row['status']);
        self::assertSame(29, (int) $row['approved_by']);
    }

    /** Important 3: deleted at the source refreshes spaces_bookings' own deleted column, not only its status. */
    public function testReconcileRefreshesTheDeletedColumnOnARoomBooking(): void
    {
        $this->assetType(3, 'Conference Rooms');
        $this->asset(7, 3, 'Board Room');
        $day = $this->workday(6);
        $this->checkoutRow(100, assets: 7, from: "$day 09:00:00", to: "$day 10:00:00");
        $this->importer()->run(3, '');

        $new_id = (int) $this->rows("SELECT new_id FROM spaces_import_map WHERE source = 'room_booking' AND old_id = 100")[0]['new_id'];
        self::assertSame(0, (int) $this->rows("SELECT deleted FROM spaces_bookings WHERE spaces_bookings_id = {$new_id}")[0]['deleted']);

        $this->db->update('UPDATE asset_checkout SET deleted = 1 WHERE asset_checkout_id = 100', []);

        $this->importer()->run(3, '');

        self::assertSame(1, (int) $this->rows("SELECT deleted FROM spaces_bookings WHERE spaces_bookings_id = {$new_id}")[0]['deleted']);
    }

    /** Important 3: a row that became an owner assignment (to_date blank or indefinite_lease) is left exactly as it is — never a NULL ends_at, which spaces_bookings' own NOT NULL column would refuse. */
    public function testReconcileNeverWritesANullEndsAtForARowThatBecameAnOwnerAssignment(): void
    {
        $this->assetType(3, 'Conference Rooms');
        $this->asset(7, 3, 'Board Room');
        $day = $this->workday(6);
        $this->checkoutRow(100, assets: 7, from: "$day 09:00:00", to: "$day 10:00:00");
        $this->importer()->run(3, '');

        $new_id = (int) $this->rows("SELECT new_id FROM spaces_import_map WHERE source = 'room_booking' AND old_id = 100")[0]['new_id'];
        $before = $this->rows("SELECT starts_at, ends_at, status FROM spaces_bookings WHERE spaces_bookings_id = {$new_id}")[0];

        //became an owner assignment at the source (AssetManager's own shape).
        $this->db->update('UPDATE asset_checkout SET to_date = NULL, indefinite_lease = 1 WHERE asset_checkout_id = 100', []);

        $second = $this->importer()->run(3, '');

        self::assertSame(0, $second['reconciled']['room_booking']);
        self::assertSame($before, $this->rows("SELECT starts_at, ends_at, status FROM spaces_bookings WHERE spaces_bookings_id = {$new_id}")[0]);
    }

    /**
     * Important 4: "about 12,000 queries per run" — two SELECTs per
     * already-mapped row would be well over 100 queries for 60 rows; bulk,
     * chunked reads keep reconcile() to a small, row-count-independent
     * handful regardless.
     */
    public function testReconcileReadsSourceTablesInBulkRatherThanPerRow(): void
    {
        $this->drDesk(1, '0101', 'A');
        $this->assetType(3, 'Conference Rooms');
        $this->asset(7, 3, 'Board Room');

        $n = 30;
        for ($i = 1; $i <= $n; $i++) {
            $this->drBooking(100 + $i, desk: 1, user: 28, date: $this->workday($i));
        }
        for ($i = 1; $i <= $n; $i++) {
            $day = $this->workday($i + 60);
            $this->checkoutRow(200 + $i, assets: 7, from: "$day 09:00:00", to: "$day 10:00:00");
        }

        $importer = $this->importer();
        $importer->run(3, '');

        $method = new ReflectionMethod(Importer::class, 'reconcile');
        $method->setAccessible(true);

        $before = $_SESSION['db_hits'];
        $problems = [];
        $method->invokeArgs($importer, [&$problems]);
        $hits = $_SESSION['db_hits'] - $before;

        self::assertLessThan(20, $hits, 'reconcile() must read each source table in one or a few chunked queries, not two per already-mapped row');
    }

    /** Fix round 1 minor: the room-type picker's count names what it counts ("assets"), not "rooms" on every type regardless of what it turns out to hold. */
    public function testRoutImportPickerLabelsCountAssetsNotRooms(): void
    {
        $this->assetType(3, 'Conference Rooms');
        $this->asset(7, 3, 'Board Room');
        $this->drDesk(1, '0101', 'A');

        $out = $this->spaces->rout_import();

        self::assertStringContainsString('1 asset', $out);
        self::assertStringNotContainsString('1 room)', $out);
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
