<?php
declare(strict_types=1);

namespace estuaries_modules\Spaces\Tests;

use estuaries\Modules;
use estuaries\Settings;
use estuaries_modules\Spaces\Importer;
use estuaries_modules\Spaces\Switchover;
use estuaries_modules\Spaces\Tests\Support\SpacesHarness;
use estuaries_modules\Spaces\Tests\Support\SpacesSchema;
use PHPUnit\Framework\TestCase;

/**
 * Switchover (Task 15): live(), blockers(), switch() and rollback() — the
 * one-time move from Desk Reservations and Checkout's rooms to Spaces.
 *
 * Every test uses SqliteDB (SpacesHarness) with SpacesSchema::sources()
 * adding the importer's source tables, exactly as Tests/ImporterTest.php
 * does — switch() always re-runs the importer as its own first step.
 */
final class SwitchoverTest extends TestCase
{
    use SpacesHarness;

    protected function setUp(): void
    {
        $this->setUpSpaces(28, [3, 900]);
        $this->spaces->is_admin = true;
        SpacesSchema::sources($this->db);
        // 28 is a Super User in the database, which is what
        // Switchover::actorIsSiteAdmin() actually checks — never the
        // session's own roles, since Switchover is handed only a Core.
        $this->grant(28, 1);
    }

    protected function tearDown(): void
    {
        $this->tearDownSpaces();
    }

    private function switchover(): Switchover
    {
        return new Switchover($this->core, new Importer($this->core));
    }

    /** A room already brought in by an earlier importer run, mapped but otherwise bare. */
    private function importedRoom(int $old, int $new): void
    {
        $this->insertRow('spaces', ['spaces_id' => $new, 'kind' => 'room', 'name' => "Room {$new}"]);
        $this->insertRow('spaces_import_map', ['source' => 'room', 'old_id' => $old, 'new_id' => $new, 'imported_at' => date('Y-m-d H:i:s'), 'adopted' => 0]);
    }

    /** A room booking already brought in by an earlier importer run — only the map row matters to rewriteMeetings(). */
    private function importedRoomBooking(int $old, int $new): void
    {
        $this->insertRow('spaces_import_map', ['source' => 'room_booking', 'old_id' => $old, 'new_id' => $new, 'imported_at' => date('Y-m-d H:i:s'), 'adopted' => 0]);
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
     * live()
     * ================================================================== */

    public function testAFreshSiteIsLiveWithoutSwitching(): void
    {
        // Nothing on this site for Spaces to have moved from.
        $this->db->exec('DROP TABLE DeskReservations');
        $this->db->exec('DROP TABLE asset_checkout');

        self::assertTrue(Switchover::live($this->core));
    }

    public function testASiteWithSourcesToMoveIsNotLiveUntilSwitched(): void
    {
        $this->insertRow('DeskReservations_desks', ['room_number' => '101', 'desk_number' => 'A']);

        self::assertFalse(Switchover::live($this->core));

        Settings::set($this->core, Switchover::SWITCHED_AT, date('Y-m-d H:i:s'));
        Switchover::forget();

        self::assertTrue(Switchover::live($this->core));
    }

    public function testANonAdminBeforeTheSwitchSeesOnlyTheNote(): void
    {
        Switchover::$live_override = false;
        $this->actAs(30, [3, 901]);
        $this->spaces->is_admin = false;

        $html = $this->spaces->rout_index();

        self::assertStringContainsString('Spaces opens here soon', $html);
        self::assertStringNotContainsString('es_sp_tabbar', $html);
    }

    /* =====================================================================
     * blockers()
     * ================================================================== */

    public function testSwitchRefusesWhileMeetingsLacksItsColumns(): void
    {
        $this->page('/apps/spaces', 'Spaces');
        $this->db->exec('DROP TABLE meetings');
        $this->db->exec('CREATE TABLE meetings (meetings_id INTEGER PRIMARY KEY AUTOINCREMENT, room_assets_id INTEGER NULL, asset_checkout_id INTEGER NULL)');
        $this->switchModules(['Meetings' => true]);

        $result = $this->switchover()->switch(28);

        self::assertFalse($result['ok']);
        self::assertStringContainsString('Meetings', $result['message']);
        self::assertStringContainsString('1.5.0', $result['message']);
        self::assertSame(0, (int) $this->rows('SELECT COUNT(*) AS n FROM spaces_import_map')[0]['n']);
    }

    public function testSwitchRefusesWhileDeskReservationsStillDeclaresTheCamperFact(): void
    {
        $this->page('/apps/spaces', 'Spaces');
        mkdir($this->scratch . '/modules-added/DeskReservations', 0700, true);
        file_put_contents(
            $this->scratch . '/modules-added/DeskReservations/config.php',
            "<?php\n\$config = ['facts' => ['desk_lead_days' => ['label' => 'Furthest a desk is booked ahead']]];\n"
        );

        $result = $this->switchover()->switch(28);

        self::assertFalse($result['ok']);
        self::assertStringContainsString('Desk Reservations', $result['message']);
        self::assertStringContainsString('1.16.2', $result['message']);
        self::assertSame(0, (int) $this->rows('SELECT COUNT(*) AS n FROM spaces_import_map')[0]['n']);
    }

    public function testSwitchRefusesWithNoSpacesPage(): void
    {
        $result = $this->switchover()->switch(28);

        self::assertFalse($result['ok']);
        self::assertStringContainsString('Spaces has no page yet', $result['message']);
    }

    public function testSwitchRefusesWhenAlreadySwitched(): void
    {
        $this->page('/apps/spaces', 'Spaces');
        Settings::set($this->core, Switchover::SWITCHED_AT, date('Y-m-d H:i:s'));

        $result = $this->switchover()->switch(28);

        self::assertFalse($result['ok']);
        self::assertStringContainsString('already uses Spaces', $result['message']);
    }

    public function testOnlyASiteAdminMaySwitch(): void
    {
        $this->page('/apps/spaces', 'Spaces');
        // user 29 holds only [Spaces] Admin (900) — never a Super User or
        // Admin — which is what actorIsSiteAdmin() checks against the
        // database rather than a session.
        $this->grant(29, 900);

        $result = $this->switchover()->switch(29);

        self::assertFalse($result['ok']);
        self::assertSame(0, (int) $this->rows('SELECT COUNT(*) AS n FROM spaces_import_map')[0]['n']);
    }

    public function testOnlyASiteAdminMayRollBack(): void
    {
        $this->page('/apps/spaces', 'Spaces');
        $this->switchModules(['Spaces' => true]);
        self::assertTrue($this->switchover()->switch(28)['ok']);

        $this->grant(29, 900);
        $result = $this->switchover()->rollback(29);

        self::assertFalse($result['ok']);
        self::assertTrue(Switchover::live($this->core));
    }

    /* =====================================================================
     * switch()
     * ================================================================== */

    public function testSwitchMovesThePageAddsRedirectsAndTurnsDeskReservationsOff(): void
    {
        $dr = $this->page('/apps/desk-reservations', 'DeskReservations', roles: '51', parent: 4, order: 3);
        $sp = $this->page('/apps/spaces', 'Spaces', roles: '1,2,900', parent: 4, order: 9);
        $this->page('/apps/checkout', 'Checkout', roles: '3', parent: 4, order: 2);
        $this->switchModules(['DeskReservations' => true, 'Spaces' => true]);

        $result = $this->switchover()->switch(28);

        self::assertTrue($result['ok'], implode("\n", $result['steps']));

        $sp_row = $this->rows('SELECT parent_id, page_order, roles, is_published FROM core_pages WHERE core_pages_id = :id', ['id' => $sp])[0];
        self::assertSame(4, (int) $sp_row['parent_id']);
        self::assertSame(3, (int) $sp_row['page_order']);
        self::assertSame('51', (string) $sp_row['roles']);
        self::assertSame(1, (int) $sp_row['is_published']);

        self::assertSame(0, (int) $this->rows('SELECT is_published FROM core_pages WHERE core_pages_id = :id', ['id' => $dr])[0]['is_published']);

        $redirects = array_map(static fn (array $r): array => [
            'url_from'    => (string) $r['url_from'],
            'url_to'      => (string) $r['url_to'],
            'match_type'  => (string) $r['match_type'],
            'status_code' => (int) $r['status_code'],
        ], $this->rows('SELECT url_from, url_to, match_type, status_code FROM core_redirects WHERE deleted = 0'));

        self::assertEqualsCanonicalizing(
            [
                ['url_from' => '/apps/desk-reservations', 'url_to' => '/apps/spaces', 'match_type' => 'prefix', 'status_code' => 302],
                ['url_from' => '/apps/checkout/m~/room/reservation/addnew', 'url_to' => '/apps/spaces/m~/rooms', 'match_type' => 'exact', 'status_code' => 302],
            ],
            $redirects
        );

        self::assertFalse(Modules::is_enabled($this->core, 'DeskReservations'));
        self::assertTrue(Switchover::live($this->core));
    }

    public function testSwitchOpensTheSpacesPageToEveryoneWithNoDeskReservationsPage(): void
    {
        $sp = $this->page('/apps/spaces', 'Spaces', roles: '1,2,900');
        $this->switchModules(['Spaces' => true]);

        $result = $this->switchover()->switch(28);

        self::assertTrue($result['ok'], implode("\n", $result['steps']));
        self::assertSame('3', (string) $this->rows('SELECT roles FROM core_pages WHERE core_pages_id = :id', ['id' => $sp])[0]['roles']);
    }

    public function testSwitchGivesEveryoneSpacesUserAndGrantsRecordTheirOwnMapRows(): void
    {
        $this->page('/apps/desk-reservations', 'DeskReservations', roles: '3');
        $this->page('/apps/spaces', 'Spaces');
        $this->switchModules(['DeskReservations' => true, 'Spaces' => true]);
        $this->person(41, 'Jamie', 'Lee');

        $result = $this->switchover()->switch(28);

        self::assertTrue($result['ok'], implode("\n", $result['steps']));
        self::assertTrue($this->holds(41, 901));

        $map = $this->rows("SELECT old_id, new_id, adopted FROM spaces_import_map WHERE source = 'role_grant_switch'");
        self::assertNotEmpty($map);
        foreach ($map as $row) {
            self::assertSame(901, (int) $row['new_id']);
            self::assertSame(0, (int) $row['adopted']);
        }
    }

    private function holds(int $user_id, int $role_id): bool
    {
        return (bool) $this->db->select(
            'SELECT 1 FROM user_roles_lu WHERE user_id = :u AND user_roles_id = :r',
            ['u' => $user_id, 'r' => $role_id],
            true
        );
    }

    public function testSwitchRewritesMeetingsRoomBookingsThroughTheMapAndKeepsTheOldIds(): void
    {
        $this->page('/apps/spaces', 'Spaces');
        $this->switchModules(['Spaces' => true]);

        $this->importedRoom(old: 7, new: 70);
        $this->importedRoomBooking(old: 100, new: 1000);
        $this->db->exec('INSERT INTO meetings (meetings_id, room_assets_id, asset_checkout_id) VALUES (1, 7, 100), (2, 7, 999)');
        $this->db->exec('INSERT INTO meeting_occurrences (meeting_occurrences_id, meetings_id, room_assets_id, asset_checkout_id) VALUES (5, 1, 7, 100)');

        $result = $this->switchover()->switch(28);
        self::assertTrue($result['ok'], implode("\n", $result['steps']));

        $rows = array_map(static fn (array $r): array => [
            'meetings_id'       => (int) $r['meetings_id'],
            'room_spaces_id'    => $r['room_spaces_id'] !== null ? (int) $r['room_spaces_id'] : null,
            'spaces_booking_id' => $r['spaces_booking_id'] !== null ? (int) $r['spaces_booking_id'] : null,
            'asset_checkout_id' => (int) $r['asset_checkout_id'],
        ], $this->rows('SELECT meetings_id, room_spaces_id, spaces_booking_id, asset_checkout_id FROM meetings ORDER BY meetings_id'));

        self::assertSame(
            [
                ['meetings_id' => 1, 'room_spaces_id' => 70, 'spaces_booking_id' => 1000, 'asset_checkout_id' => 100],
                ['meetings_id' => 2, 'room_spaces_id' => 70, 'spaces_booking_id' => null, 'asset_checkout_id' => 999],
            ],
            $rows
        );
        self::assertSame(1000, (int) $this->rows('SELECT spaces_booking_id FROM meeting_occurrences')[0]['spaces_booking_id']);
    }

    /* =====================================================================
     * rollback()
     * ================================================================== */

    public function testRollbackPutsEverythingBack(): void
    {
        $this->page('/apps/desk-reservations', 'DeskReservations', roles: '51', parent: 4, order: 3);
        $this->page('/apps/spaces', 'Spaces', roles: '1,2,900', parent: 4, order: 9);
        $this->page('/apps/checkout', 'Checkout', roles: '3', parent: 4, order: 2);
        $this->switchModules(['DeskReservations' => true, 'Spaces' => true]);

        $this->insertRow('Dashboard_widgets', ['widget_id' => 1, 'widget_name' => 'Desk Reservations', 'use_class' => 'estuaries_modules\\DeskReservations', 'use_method' => 'widget', 'deleted' => 0]);
        $this->insertRow('Dashboard_widgets', ['widget_id' => 2, 'widget_name' => 'Spaces', 'use_class' => 'estuaries_modules\\Spaces\\Spaces', 'use_method' => 'widget', 'deleted' => 0]);
        $this->insertRow('Dashboard', ['Dashboard_id' => 1, 'user_id' => 28, 'widget_id' => 1, 'section' => 'a', 'sort_order' => 1]);
        $this->insertRow('core_quicklinks_hidden', ['user_id' => 28, 'link_key' => 'action:DeskReservations:index', 'date_hidden' => date('Y-m-d H:i:s')]);

        $tables = ['core_pages', 'core_nav_items', 'Dashboard', 'core_quicklinks_hidden', 'core_quicklinks', 'core_quicklinks_mine', 'core_modules'];
        $before = $this->snapshot($tables);

        $switch_result = $this->switchover()->switch(28);
        self::assertTrue($switch_result['ok'], implode("\n", $switch_result['steps']));

        $rollback_result = $this->switchover()->rollback(28);
        self::assertTrue($rollback_result['ok'], implode("\n", $rollback_result['steps']));

        self::assertSame($before, $this->snapshot($tables));
        self::assertSame([], $this->rows('SELECT 1 FROM core_redirects WHERE deleted = 0'));
        self::assertFalse(Switchover::live($this->core));
    }

    public function testRollbackNamesWhatWasBookedInSpacesMeanwhile(): void
    {
        $this->page('/apps/spaces', 'Spaces');
        $this->switchModules(['Spaces' => true]);

        $switch_result = $this->switchover()->switch(28);
        self::assertTrue($switch_result['ok'], implode("\n", $switch_result['steps']));

        // A desk booked through Spaces itself after the switch — never
        // through Desk Reservations, so it carries no desk_booking map row.
        $desk = $this->desk('A', '1');
        $this->deskBooking($desk, 28, $this->workday(5), ['date_added' => date('Y-m-d H:i:s')]);

        $rollback_result = $this->switchover()->rollback(28);
        self::assertTrue($rollback_result['ok'], implode("\n", $rollback_result['steps']));

        self::assertSame(['desk' => 1, 'room' => 0, 'meetings' => 0], $rollback_result['made_since']);
    }

    public function testRollbackRefusesWithoutAnActiveSwitch(): void
    {
        $result = $this->switchover()->rollback(28);

        self::assertFalse($result['ok']);
    }

    public function testSwitchThenRollbackLeavesTheImportersOwnRowsAlone(): void
    {
        $this->page('/apps/spaces', 'Spaces');
        $this->switchModules(['DeskReservations' => true, 'Spaces' => true]);
        $this->insertRow('DeskReservations_desks', ['room_number' => '101', 'desk_number' => 'A']);

        self::assertTrue($this->switchover()->switch(28)['ok']);
        self::assertSame(1, (int) $this->rows("SELECT COUNT(*) AS n FROM spaces WHERE kind = 'desk'")[0]['n']);

        self::assertTrue($this->switchover()->rollback(28)['ok']);

        // the importer's own desk row and its map entry are untouched by rollback()
        self::assertSame(1, (int) $this->rows("SELECT COUNT(*) AS n FROM spaces WHERE kind = 'desk'")[0]['n']);
        self::assertSame(1, (int) $this->rows("SELECT COUNT(*) AS n FROM spaces_import_map WHERE source = 'desk'")[0]['n']);
    }

    /**
     * A failed LAST step (turning Desk Reservations off) stops the whole
     * Switch there — SWITCHED_AT is never set — but everything the five
     * earlier steps already committed (and recorded in the map) stays, and
     * rollback() can still undo exactly that, reading the map alone, with
     * no SWITCHED_AT to go by.
     */
    public function testAFailedStepStopsTheSwitchButRollbackStillUndoesWhatDidHappen(): void
    {
        $this->expects_db_errors = true;

        $this->page('/apps/desk-reservations', 'DeskReservations', roles: '51', parent: 4, order: 3);
        $sp = $this->page('/apps/spaces', 'Spaces', roles: '1,2,900');
        $this->switchModules(['DeskReservations' => true, 'Spaces' => true]);

        $this->db->exec(
            "CREATE TRIGGER fail_core_modules_desk_reservations
             BEFORE INSERT ON core_modules
             WHEN NEW.module_name = 'DeskReservations'
             BEGIN SELECT RAISE(ABORT, 'simulated failure'); END"
        );

        $result = $this->switchover()->switch(28);

        self::assertFalse($result['ok']);
        self::assertStringContainsString('Desk Reservations off', $result['message']);
        self::assertNull(Settings::get($this->core, Switchover::SWITCHED_AT));
        // the page move (and its redirect) already committed before the failed step
        self::assertSame(1, (int) $this->rows("SELECT COUNT(*) AS n FROM spaces_import_map WHERE source = 'page'")[0]['n']);
        self::assertSame(4, (int) $this->rows('SELECT parent_id FROM core_pages WHERE core_pages_id = :id', ['id' => $sp])[0]['parent_id']);

        $this->db->exec('DROP TRIGGER fail_core_modules_desk_reservations');

        $rollback_result = $this->switchover()->rollback(28);

        self::assertTrue($rollback_result['ok'], implode("\n", $rollback_result['steps']));
        self::assertSame(0, (int) $this->rows('SELECT COUNT(*) AS n FROM spaces_import_map')[0]['n']);
        self::assertSame(0, (int) $this->rows('SELECT parent_id FROM core_pages WHERE core_pages_id = :id', ['id' => $sp])[0]['parent_id']);
        self::assertSame([], $this->rows('SELECT 1 FROM core_redirects WHERE deleted = 0'));
        self::assertFalse(Switchover::live($this->core));
    }

    /* =====================================================================
     * import screen / handlers once live
     * ================================================================== */

    public function testRoutImportShowsTheRollbackPanelOnceLive(): void
    {
        $this->page('/apps/spaces', 'Spaces');
        $this->switchModules(['Spaces' => true]);
        self::assertTrue($this->switchover()->switch(28)['ok']);

        $html = $this->spaces->rout_import();

        self::assertStringContainsString('Switch and rollback', $html);
        self::assertStringContainsString('submit_rollback', $html);
        self::assertStringNotContainsString('submit_import', $html);
    }

    public function testSubmitImportRefusesOnceLive(): void
    {
        $this->page('/apps/spaces', 'Spaces');
        $this->switchModules(['Spaces' => true]);
        self::assertTrue($this->switchover()->switch(28)['ok']);

        $core = $this->createStub(\estuaries\Core::class);
        $core->db     = $this->db;
        $core->config = $this->core->config;
        $report = null;
        $core->method('post_save_action')->willReturnCallback(function ($ok, $error) use (&$report): void {
            $report = $ok ?? $error;
        });
        $this->spaces->core = $core;

        $result = $this->spaces->submit_import([], []);

        self::assertFalse($result);
        self::assertStringContainsString('nothing left to bring in', (string) $report);
    }
}
