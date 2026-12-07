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
use ReflectionMethod;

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
        // 28 holds role 1 (Super User) both in the session and in the
        // database: Switchover::actorIsSiteAdmin() checks the database
        // (never a session, since Switchover is handed only a Core), but
        // rout_import()/tools_html()'s own can_switch/site_admin checks
        // read the SESSION (Authentication::is_allowed($this->session[...)),
        // and 28 is meant to be a genuine site admin either way (Fix round
        // 1, M3's screen-gating tests use a SEPARATE, Spaces-admin-only
        // session via actAs()).
        $this->setUpSpaces(28, [1, 3, 900]);
        $this->spaces->is_admin = true;
        SpacesSchema::sources($this->db);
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

    /** A live Checkout booking of asset $assets_id, as Checkout writes it (asset_checkout). */
    private function checkoutHold(int $id, int $assets_id, string $from, string $to, int $deleted = 0): void
    {
        $now = date('Y-m-d H:i:s');
        $this->insertRow('asset_checkout', [
            'asset_checkout_id' => $id, 'assets_id' => $assets_id, 'submitter_user_id' => 41, 'user_id' => 41,
            'from_date' => $from, 'to_date' => $to, 'date_added' => $now, 'date_updated' => $now, 'deleted' => $deleted,
        ]);
    }

    /**
     * snapshot(), with core_settings' own 'startup_stamp' row dropped:
     * every Settings::set() (and Modules::set_enabled()'s own write) bumps
     * it to a fresh random value through StartupCache::bump(), so a
     * before/after comparison across any write would otherwise never
     * match on that one row alone — noise that has nothing to do with
     * whether a switch+rollback round trip restored everything else.
     */
    private function snapshotWithoutStartupStamp(array $tables): array
    {
        $snapshot = $this->snapshot($tables);

        if (isset($snapshot['core_settings'])) {
            $snapshot['core_settings'] = array_values(array_filter(
                $snapshot['core_settings'],
                static fn (array $row): bool => ($row['setting_key'] ?? null) !== 'startup_stamp'
            ));
        }

        return $snapshot;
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
        // I5 (decided): the union of Desk Reservations' own roles ('51')
        // and the three [Spaces] role ids, stable order (config.php's own
        // Admin, Approver, User) — 900 Admin, 902 Approver, 901 User, per
        // SpacesHarness::setUpSpaces().
        self::assertSame('51,900,902,901', (string) $sp_row['roles']);
        self::assertSame(1, (int) $sp_row['is_published']);

        self::assertSame(0, (int) $this->rows('SELECT is_published FROM core_pages WHERE core_pages_id = :id', ['id' => $dr])[0]['is_published']);

        // M7: SWITCHED_AT comes from the database's own clock, in the same
        // 'Y-m-d H:i:s' shape date_added already is.
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', (string) Settings::get($this->core, Switchover::SWITCHED_AT));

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
        // I5 (decided), rooms-only site: keeps today's "open to everyone"
        // ('3'), unioned with the three [Spaces] role ids (900 Admin, 902
        // Approver, 901 User).
        self::assertSame('3,900,902,901', (string) $this->rows('SELECT roles FROM core_pages WHERE core_pages_id = :id', ['id' => $sp])[0]['roles']);
    }

    public function testUnionRolesKeepsDeskReservationsRolesAndAppendsOnlyTheMissingSpacesOnes(): void
    {
        // Desk Reservations' own page already carries roles 1, 2 and a
        // foreign role (51) — the union must keep every one of them,
        // never drop 1/2, and append only the Spaces role ids that are
        // not already there (none of 900/902/901 are, here).
        $this->page('/apps/desk-reservations', 'DeskReservations', roles: '1,2,51');
        $sp = $this->page('/apps/spaces', 'Spaces');
        $this->switchModules(['DeskReservations' => true, 'Spaces' => true]);

        $result = $this->switchover()->switch(28);

        self::assertTrue($result['ok'], implode("\n", $result['steps']));
        self::assertSame('1,2,51,900,902,901', (string) $this->rows('SELECT roles FROM core_pages WHERE core_pages_id = :id', ['id' => $sp])[0]['roles']);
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

    /**
     * Review follow-up: a room with no match in the import map is reported
     * (unmatched_rooms, its own step sentence) and never falls back to the
     * Checkout column — room_spaces_id stays NULL, so that date shows as
     * online in Meetings until its room is set again (root CLAUDE.md's
     * "never fall back" rule; the module's own CLAUDE.md names this as an
     * accepted consequence).
     */
    public function testSwitchReportsUnmatchedRoomsAndNeverFallsBackToCheckout(): void
    {
        $this->page('/apps/spaces', 'Spaces');
        $this->switchModules(['Spaces' => true]);

        // Room 7 was never imported — no 'room' map row at all.
        $this->db->exec('INSERT INTO meetings (meetings_id, room_assets_id, asset_checkout_id) VALUES (1, 7, NULL)');
        $this->db->exec('INSERT INTO meeting_occurrences (meeting_occurrences_id, meetings_id, room_assets_id, asset_checkout_id) VALUES (5, 1, 7, NULL)');

        $result = $this->switchover()->switch(28);
        self::assertTrue($result['ok'], implode("\n", $result['steps']));

        self::assertNull($this->rows('SELECT room_spaces_id FROM meetings WHERE meetings_id = 1')[0]['room_spaces_id']);
        self::assertNull($this->rows('SELECT room_spaces_id FROM meeting_occurrences WHERE meeting_occurrences_id = 5')[0]['room_spaces_id']);

        $found = array_filter(
            $result['steps'],
            static fn (string $s): bool => str_contains($s, 'meeting room') && str_contains($s, 'no match') && str_contains($s, 'online')
        );
        self::assertNotEmpty($found);
    }

    /**
     * Important 3 (final review): rewriteMeetings() used to fill only a
     * NULL spaces_booking_id, so after Rollback -> re-booked in Checkout
     * -> Switch again, a meeting kept pointing at its STALE, pre-rollback
     * Spaces copy. It must re-derive spaces_booking_id from the row's
     * CURRENT asset_checkout_id via the map on every Switch.
     */
    public function testSwitchAfterRollbackRePointsAMeetingAtItsNewCheckoutBooking(): void
    {
        $this->page('/apps/spaces', 'Spaces');
        $this->switchModules(['Spaces' => true]);

        $this->importedRoom(old: 7, new: 70);
        $this->importedRoomBooking(old: 100, new: 1000);
        $this->db->exec('INSERT INTO meetings (meetings_id, room_assets_id, asset_checkout_id) VALUES (1, 7, 100)');

        $first = $this->switchover()->switch(28);
        self::assertTrue($first['ok'], implode("\n", $first['steps']));
        self::assertSame(1000, (int) $this->rows('SELECT spaces_booking_id FROM meetings WHERE meetings_id = 1')[0]['spaces_booking_id']);

        $rollback = $this->switchover()->rollback(28);
        self::assertTrue($rollback['ok'], implode("\n", $rollback['steps']));

        // Re-booked in Checkout while Checkout was live again (Rollback
        // never clears the stale spaces_booking_id — "the Meetings
        // rewrite has no map row and no rollback" stays true).
        $this->db->update('UPDATE meetings SET asset_checkout_id = 200 WHERE meetings_id = 1', []);
        $this->importedRoomBooking(old: 200, new: 2000);

        $second = $this->switchover()->switch(28);
        self::assertTrue($second['ok'], implode("\n", $second['steps']));

        $row = $this->rows('SELECT spaces_booking_id, asset_checkout_id FROM meetings WHERE meetings_id = 1')[0];
        self::assertSame(200, (int) $row['asset_checkout_id']);
        self::assertSame(2000, (int) $row['spaces_booking_id'], "must point at the new booking's Spaces copy, not the stale one");
    }

    /* =====================================================================
     * rollback()
     * ================================================================== */

    public function testRollbackPutsEverythingBack(): void
    {
        $dr = $this->page('/apps/desk-reservations', 'DeskReservations', roles: '51', parent: 4, order: 3);
        $this->page('/apps/spaces', 'Spaces', roles: '1,2,900', parent: 4, order: 9);
        $this->page('/apps/checkout', 'Checkout', roles: '3', parent: 4, order: 2);
        $this->switchModules(['DeskReservations' => true, 'Spaces' => true]);

        // M2: settle the settings keys Switch/rollback and the importer's
        // own saved choice write through estuaries\Settings BEFORE this
        // test's own "before" snapshot. Settings::set(..., null) upserts a
        // NULL-valued row rather than deleting it, and the importer saves
        // its room-type/calendar choice on every run (including switch()'s
        // own first step) — so the very first switch+rollback would
        // otherwise show new rows in core_settings that have nothing to do
        // with whether THIS round trip restored everything. Priming each
        // key to the same stable value a run always leaves it at removes
        // that noise.
        $importer = new Importer($this->core);
        $importer->run($importer->default_room_type(), $importer->default_room_calendar());
        Settings::set($this->core, Switchover::SWITCHED_AT, null);
        Settings::set($this->core, Switchover::PAGE_BEFORE, null);

        $this->insertRow('Dashboard_widgets', ['widget_id' => 1, 'widget_name' => 'Desk Reservations', 'use_class' => 'estuaries_modules\\DeskReservations', 'use_method' => 'widget', 'deleted' => 0]);
        $this->insertRow('Dashboard_widgets', ['widget_id' => 2, 'widget_name' => 'Spaces', 'use_class' => 'estuaries_modules\\Spaces\\Spaces', 'use_method' => 'widget', 'deleted' => 0]);
        $this->insertRow('Dashboard', ['Dashboard_id' => 1, 'user_id' => 28, 'widget_id' => 1, 'section' => 'a', 'sort_order' => 1]);
        $this->insertRow('core_quicklinks_hidden', ['user_id' => 28, 'link_key' => 'action:DeskReservations:index', 'date_hidden' => date('Y-m-d H:i:s')]);

        // M2: a person-made nav item pointing at P_dr, and Desk
        // Reservations' own synced one (module_link_page_id = P_dr).
        $this->insertRow('core_nav_items', [
            'core_sites_id' => 1, 'menu' => 'main', 'parent_id' => 0, 'sort_order' => 1,
            'label' => 'Desk Reservations', 'core_pages_id' => $dr, 'module_link_key' => null,
            'module_link_page_id' => null, 'is_active' => 1, 'deleted' => 0,
        ]);
        $this->insertRow('core_nav_items', [
            'core_sites_id' => 1, 'menu' => 'main', 'parent_id' => 0, 'sort_order' => 2,
            'label' => 'Desk Reservations (synced)', 'core_pages_id' => null,
            'module_link_key' => 'DeskReservations:index', 'module_link_page_id' => $dr,
            'is_active' => 1, 'deleted' => 0,
        ]);
        $this->insertRow('core_quicklinks', ['link_text' => 'Desk Reservations', 'url_link' => '/apps/desk-reservations', 'deleted' => 0]);
        $this->insertRow('core_quicklinks_mine', ['user_id' => 28, 'link_text' => 'My desk', 'url_link' => '/apps/desk-reservations/m~/mine', 'deleted' => 0]);

        $tables = [
            'core_pages', 'core_nav_items', 'Dashboard', 'core_quicklinks_hidden', 'core_quicklinks',
            'core_quicklinks_mine', 'core_modules', 'user_roles_lu', 'core_settings', 'Dashboard_widgets',
        ];
        $before = $this->snapshotWithoutStartupStamp($tables);

        $switch_result = $this->switchover()->switch(28);
        self::assertTrue($switch_result['ok'], implode("\n", $switch_result['steps']));

        $rollback_result = $this->switchover()->rollback(28);
        self::assertTrue($rollback_result['ok'], implode("\n", $rollback_result['steps']));

        self::assertSame($before, $this->snapshotWithoutStartupStamp($tables));
        self::assertSame([], $this->rows('SELECT 1 FROM core_redirects WHERE deleted = 0'));
        self::assertFalse(Switchover::live($this->core));
    }

    public function testRollbackNamesWhatWasBookedInSpacesMeanwhile(): void
    {
        $this->page('/apps/spaces', 'Spaces');
        $this->switchModules(['Spaces' => true]);
        $this->person(41, 'Jamie', 'Lee');

        $switch_result = $this->switchover()->switch(28);
        self::assertTrue($switch_result['ok'], implode("\n", $switch_result['steps']));

        // M7's SWITCHED_AT comes from SQLite's own CURRENT_TIMESTAMP, which
        // is always UTC and can disagree with this process's own
        // configured timezone by hours — pin it to a moment safely in the
        // past on THIS process's own clock, so the bookings below (stamped
        // the same way, by date()) are unambiguously "since" it.
        Settings::set($this->core, Switchover::SWITCHED_AT, date('Y-m-d H:i:s', strtotime('-1 hour')));

        // A desk booked through Spaces itself after the switch — never
        // through Desk Reservations, so it carries no desk_booking map row.
        $desk = $this->desk('A', '1');
        $this->deskBooking($desk, 41, $this->workday(5), ['date_added' => date('Y-m-d H:i:s')]);

        // I3: a canceled booking made the same way is left out of both the
        // counts and the listed rows.
        $this->deskBooking($desk, 41, $this->workday(6), ['date_added' => date('Y-m-d H:i:s'), 'status' => 'canceled', 'slot_key' => null]);

        $rollback_result = $this->switchover()->rollback(28);
        self::assertTrue($rollback_result['ok'], implode("\n", $rollback_result['steps']));

        self::assertSame(1, $rollback_result['made_since']['desk']);
        self::assertSame(0, $rollback_result['made_since']['room']);
        self::assertSame(0, $rollback_result['made_since']['meetings']);
        self::assertCount(1, $rollback_result['made_since']['rows']);
        $row = $rollback_result['made_since']['rows'][0];
        self::assertSame('desk', $row['kind']);
        self::assertSame('Jamie Lee', $row['person']);
        self::assertNotSame('', $row['starts_at']);
        self::assertNotSame('', $row['ends_at']);
    }

    /**
     * Review follow-up: a meeting whose room was moved (or re-booked) in
     * Spaces after the switch — its spaces_booking_id no longer matches
     * Importer::mapped('room_booking', asset_checkout_id) — is reported
     * under the SAME 'meetings' count as a booking made fresh in Spaces,
     * each row saying "Make again in Checkout": the Checkout booking the
     * importer brought over is now a stale hold at the old time.
     */
    public function testRollbackNamesAMeetingMovedInSpacesAsNeedingToBeMadeAgain(): void
    {
        $this->page('/apps/spaces', 'Spaces');
        $this->switchModules(['Spaces' => true]);
        $this->person(41, 'Jamie', 'Lee');

        $this->importedRoom(old: 7, new: 70);
        $this->importedRoomBooking(old: 100, new: 1000);
        $day = $this->workday(5);
        $this->checkoutHold(100, 7, "$day 09:00:00", "$day 09:30:00");
        $this->db->exec(
            "INSERT INTO meetings (meetings_id, organizer_user_id, title, room_assets_id, asset_checkout_id, starts_at, ends_at, status, deleted)
             VALUES (1, 41, 'Standup', 7, 100, '$day 09:00:00', '$day 09:30:00', 'booked', 0)"
        );

        $switch_result = $this->switchover()->switch(28);
        self::assertTrue($switch_result['ok'], implode("\n", $switch_result['steps']));
        self::assertSame(1000, (int) $this->rows('SELECT spaces_booking_id FROM meetings WHERE meetings_id = 1')[0]['spaces_booking_id']);

        // The organizer moved the meeting while Spaces was live: a NEW
        // spaces_bookings row replaces the imported one in spaces_booking_id.
        // asset_checkout_id (100, mapped to 1000) is untouched — the stale
        // Checkout booking is now sitting at the OLD time.
        $moved_day     = $this->workday(6);
        $moved_booking = $this->roomBooking(['spaces_id' => 70], "$moved_day 09:00:00", "$moved_day 09:30:00", ['user_id' => 41]);
        $this->db->exec("UPDATE meetings SET spaces_booking_id = {$moved_booking} WHERE meetings_id = 1");

        $rollback_result = $this->switchover()->rollback(28);
        self::assertTrue($rollback_result['ok'], implode("\n", $rollback_result['steps']));

        self::assertSame(1, $rollback_result['made_since']['meetings']);
        self::assertSame(0, $rollback_result['made_since']['orphaned']);
        self::assertCount(1, $rollback_result['made_since']['rows']);
        $row = $rollback_result['made_since']['rows'][0];
        self::assertSame('meeting room', $row['kind']);
        self::assertSame('Make again in Checkout', $row['action']);
        self::assertSame('Jamie Lee', $row['person']);
    }

    /**
     * Review follow-up: a meeting cancelled or deleted since the switch
     * that still carries an asset_checkout_id is an orphaned Checkout hold
     * — post-switch, Cancel/Undo release the room through Spaces, never
     * through Checkout, so the Checkout booking the importer brought over
     * sits there forever. Reported separately ('orphaned'), each row
     * saying "Release in Checkout: no longer needed".
     */
    public function testRollbackNamesAnOrphanedCheckoutHoldFromACancelledMeeting(): void
    {
        $this->page('/apps/spaces', 'Spaces');
        $this->switchModules(['Spaces' => true]);
        $this->person(41, 'Jamie', 'Lee');

        $this->importedRoom(old: 7, new: 70);
        $this->importedRoomBooking(old: 100, new: 1000);
        $day = $this->workday(5);
        $this->checkoutHold(100, 7, "$day 09:00:00", "$day 09:30:00");
        $this->db->exec(
            "INSERT INTO meetings (meetings_id, organizer_user_id, title, room_assets_id, asset_checkout_id, starts_at, ends_at, status, deleted)
             VALUES (1, 41, 'Standup', 7, 100, '$day 09:00:00', '$day 09:30:00', 'booked', 0)"
        );

        $switch_result = $this->switchover()->switch(28);
        self::assertTrue($switch_result['ok'], implode("\n", $switch_result['steps']));

        // Cancelled after the switch: Spaces released its own
        // spaces_booking_id (never shown here), but nothing ever touches
        // the Checkout-era asset_checkout_id column (100) any more.
        $this->db->exec("UPDATE meetings SET status = 'cancelled', spaces_booking_id = NULL WHERE meetings_id = 1");

        $rollback_result = $this->switchover()->rollback(28);
        self::assertTrue($rollback_result['ok'], implode("\n", $rollback_result['steps']));

        self::assertSame(0, $rollback_result['made_since']['meetings']);
        self::assertSame(1, $rollback_result['made_since']['orphaned']);
        self::assertCount(1, $rollback_result['made_since']['rows']);
        $row = $rollback_result['made_since']['rows'][0];
        self::assertSame('meeting room', $row['kind']);
        self::assertSame('Release in Checkout: no longer needed', $row['action']);
        self::assertSame('Jamie Lee', $row['person']);
        self::assertSame('Standup', $row['space']);
    }

    /**
     * A meeting cancelled while Checkout still ran its rooms released its
     * Checkout booking then (Meetings does that on cancel): nothing is left
     * to release, so it is not listed, however long ago it happened.
     */
    public function testACancelledMeetingWhoseCheckoutBookingIsAlreadyReleasedIsNotListed(): void
    {
        $this->page('/apps/spaces', 'Spaces');
        $this->switchModules(['Spaces' => true]);
        $this->person(41, 'Jamie', 'Lee');

        $this->importedRoom(old: 7, new: 70);
        $day = $this->workday(5);
        $this->checkoutHold(100, 7, "$day 09:00:00", "$day 09:30:00", deleted: 1);
        $this->db->exec(
            "INSERT INTO meetings (meetings_id, organizer_user_id, title, room_assets_id, asset_checkout_id, starts_at, ends_at, status, deleted)
             VALUES (1, 41, 'Standup', 7, 100, '$day 09:00:00', '$day 09:30:00', 'cancelled', 0)"
        );

        $switch_result = $this->switchover()->switch(28);
        self::assertTrue($switch_result['ok'], implode("\n", $switch_result['steps']));

        $rollback_result = $this->switchover()->rollback(28);
        self::assertTrue($rollback_result['ok'], implode("\n", $rollback_result['steps']));

        self::assertSame(0, $rollback_result['made_since']['orphaned']);
        self::assertSame([], $rollback_result['made_since']['rows']);
    }

    /**
     * Review follow-up: the same two checks apply to meeting_occurrences,
     * which the pre-fix madeSince() never looked at at all — a cancelled
     * series date still holding its old asset_checkout_id is just as
     * orphaned a Checkout hold as a cancelled single meeting.
     */
    public function testRollbackNamesAnOrphanedCheckoutHoldFromACancelledSeriesOccurrence(): void
    {
        $this->page('/apps/spaces', 'Spaces');
        $this->switchModules(['Spaces' => true]);
        $this->person(41, 'Jamie', 'Lee');

        $this->importedRoom(old: 7, new: 70);
        $this->importedRoomBooking(old: 100, new: 1000);
        $this->db->exec(
            "INSERT INTO meetings (meetings_id, organizer_user_id, title, status, deleted)
             VALUES (1, 41, 'Team sync', 'booked', 0)"
        );
        $day = $this->workday(5);
        $this->checkoutHold(100, 7, "$day 09:00:00", "$day 09:30:00");
        $this->db->exec(
            "INSERT INTO meeting_occurrences (meeting_occurrences_id, meetings_id, room_assets_id, asset_checkout_id, starts_at, ends_at, state, deleted)
             VALUES (5, 1, 7, 100, '$day 09:00:00', '$day 09:30:00', 'on', 0)"
        );

        $switch_result = $this->switchover()->switch(28);
        self::assertTrue($switch_result['ok'], implode("\n", $switch_result['steps']));
        self::assertSame(1000, (int) $this->rows('SELECT spaces_booking_id FROM meeting_occurrences WHERE meeting_occurrences_id = 5')[0]['spaces_booking_id']);

        // End here cuts this date: Spaces' own booking is released and
        // cleared, but the Checkout-era asset_checkout_id (100) is never
        // touched by anything post-switch.
        $this->db->exec("UPDATE meeting_occurrences SET state = 'cancelled', spaces_booking_id = NULL WHERE meeting_occurrences_id = 5");

        $rollback_result = $this->switchover()->rollback(28);
        self::assertTrue($rollback_result['ok'], implode("\n", $rollback_result['steps']));

        self::assertSame(0, $rollback_result['made_since']['meetings']);
        self::assertSame(1, $rollback_result['made_since']['orphaned']);
        self::assertCount(1, $rollback_result['made_since']['rows']);
        $row = $rollback_result['made_since']['rows'][0];
        self::assertSame('meeting room', $row['kind']);
        self::assertSame('Release in Checkout: no longer needed', $row['action']);
        self::assertSame('Jamie Lee', $row['person']);
        self::assertSame('Team sync', $row['space']);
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

    /**
     * Fix round 1, I1: a Switch that fails on a MIDDLE step (the redirects,
     * not the last one) leaves SWITCHED_AT unset but real, committed,
     * mapped writes behind (the page move) — partial() must see that,
     * blockers() must name it, the import screen must show the rollback
     * panel for it even though spaces_live() is still false, and a second
     * Switch must refuse until it is rolled back. Rollback then restores
     * the snapshot exactly.
     */
    public function testAPartialSwitchShowsTheRollbackPanelAndBlocksANewSwitchUntilRolledBack(): void
    {
        $this->expects_db_errors = true;

        $this->page('/apps/desk-reservations', 'DeskReservations', roles: '51', parent: 4, order: 3);
        $this->page('/apps/spaces', 'Spaces', roles: '1,2,900');
        $this->switchModules(['DeskReservations' => true, 'Spaces' => true]);

        $tables = ['core_pages', 'core_nav_items', 'core_redirects', 'user_roles_lu'];
        $before = $this->snapshot($tables);

        $this->db->exec(
            'CREATE TRIGGER fail_redirect_insert BEFORE INSERT ON core_redirects
             BEGIN SELECT RAISE(ABORT, \'simulated failure\'); END'
        );

        $result = $this->switchover()->switch(28);
        self::assertFalse($result['ok']);

        $this->db->exec('DROP TRIGGER fail_redirect_insert');

        $switchover = $this->switchover();
        self::assertTrue($switchover->partial(), 'something committed (the page move) but SWITCHED_AT was never set');
        self::assertContains('A Switch stopped partway. Roll it back before switching again.', $switchover->blockers());

        // a second Switch must refuse outright, naming the partial one
        $second = $this->switchover()->switch(28);
        self::assertFalse($second['ok']);
        self::assertStringContainsString('stopped partway', (string) $second['message']);

        $html = $this->spaces->rout_import();
        self::assertStringContainsString('Switch and rollback', $html);
        self::assertStringContainsString('submit_rollback', $html);
        self::assertStringContainsString('stopped partway', $html);

        $rollback_result = $switchover->rollback(28);
        self::assertTrue($rollback_result['ok'], implode("\n", $rollback_result['steps']));

        self::assertSame($before, $this->snapshot($tables));
        self::assertFalse($switchover->partial());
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

    /* =====================================================================
     * Fix round 1 findings
     * ================================================================== */

    /** I2: a rooms-only site (no Desk Reservations page at all) never got a 'page' map row, so rollback must find the Spaces page by module_id instead. */
    public function testRoomsOnlySwitchThenRollbackRestoresThePageRolesAndPlacement(): void
    {
        $sp = $this->page('/apps/spaces', 'Spaces', roles: '1,2,900', parent: 7, order: 5);
        $this->switchModules(['Spaces' => true]);

        $before = $this->snapshot(['core_pages']);

        $result = $this->switchover()->switch(28);
        self::assertTrue($result['ok'], implode("\n", $result['steps']));
        self::assertSame('3,900,902,901', (string) $this->rows('SELECT roles FROM core_pages WHERE core_pages_id = :id', ['id' => $sp])[0]['roles']);

        $rollback_result = $this->switchover()->rollback(28);
        self::assertTrue($rollback_result['ok'], implode("\n", $rollback_result['steps']));

        self::assertSame($before, $this->snapshot(['core_pages']));
    }

    /** M1: P_dr's own is_published — NULL included — is restored exactly, never hard-coded back to 1. */
    public function testRollbackRestoresDeskReservationsPublishedStateExactlyIncludingNull(): void
    {
        $dr = $this->page('/apps/desk-reservations', 'DeskReservations', roles: '51', parent: 4, order: 3);
        $this->db->update('UPDATE core_pages SET is_published = NULL WHERE core_pages_id = :id', ['id' => $dr]);
        $this->page('/apps/spaces', 'Spaces', roles: '1,2,900');
        $this->switchModules(['DeskReservations' => true, 'Spaces' => true]);

        self::assertTrue($this->switchover()->switch(28)['ok']);
        self::assertSame(0, (int) $this->rows('SELECT is_published FROM core_pages WHERE core_pages_id = :id', ['id' => $dr])[0]['is_published']);

        self::assertTrue($this->switchover()->rollback(28)['ok']);

        self::assertNull($this->rows('SELECT is_published FROM core_pages WHERE core_pages_id = :id', ['id' => $dr])[0]['is_published']);
    }

    /** I4: a quick link to a similarly-NAMED but different page must never be rewritten — the url must equal the prefix, or continue with '/', '?' or '#'. */
    public function testQuickLinkRewriteLeavesASimilarlyNamedUrlAlone(): void
    {
        $this->page('/apps/desk-reservations', 'DeskReservations', roles: '51');
        $this->page('/apps/spaces', 'Spaces');
        $this->switchModules(['DeskReservations' => true, 'Spaces' => true]);

        $this->insertRow('core_quicklinks', ['link_text' => 'Old desk reservations', 'url_link' => '/apps/desk-reservations-old', 'deleted' => 0]);

        self::assertTrue($this->switchover()->switch(28)['ok']);

        self::assertSame(
            '/apps/desk-reservations-old',
            (string) $this->rows("SELECT url_link FROM core_quicklinks WHERE link_text = 'Old desk reservations'")[0]['url_link']
        );
    }

    /**
     * Minor 2 (final review): a quick link's url_link rewritten at Switch
     * must be left exactly as it is on Rollback when the page it would
     * restore to is gone by then — never blanked to ''.
     */
    public function testRollbackLeavesAQuickLinkAloneWhenItsPageIsGone(): void
    {
        $dr = $this->page('/apps/desk-reservations', 'DeskReservations', roles: '51');
        $this->page('/apps/spaces', 'Spaces');
        $this->switchModules(['DeskReservations' => true, 'Spaces' => true]);
        $this->insertRow('core_quicklinks', ['link_text' => 'Desk Reservations', 'url_link' => '/apps/desk-reservations', 'deleted' => 0]);

        $switch_result = $this->switchover()->switch(28);
        self::assertTrue($switch_result['ok'], implode("\n", $switch_result['steps']));
        self::assertSame('/apps/spaces', (string) $this->rows('SELECT url_link FROM core_quicklinks')[0]['url_link']);

        // the Desk Reservations page is gone by the time Rollback runs.
        $this->db->update('UPDATE core_pages SET deleted = 1 WHERE core_pages_id = :id', ['id' => $dr]);

        $rollback_result = $this->switchover()->rollback(28);
        self::assertTrue($rollback_result['ok'], implode("\n", $rollback_result['steps']));

        self::assertSame(
            '/apps/spaces',
            (string) $this->rows('SELECT url_link FROM core_quicklinks')[0]['url_link'],
            'left alone, never blanked, since the page it would restore to is gone'
        );
    }

    /**
     * Minor 3 (final review): a corrupt/unreadable PAGE_BEFORE must never
     * open the Spaces page to everyone. It falls back to leaving the
     * page's current parent/order/roles exactly as they are, and names
     * what happened in its own step sentence.
     */
    public function testRollbackLeavesRolesAloneWhenPageBeforeIsCorrupt(): void
    {
        $this->page('/apps/desk-reservations', 'DeskReservations', roles: '51');
        $sp = $this->page('/apps/spaces', 'Spaces');
        $this->switchModules(['DeskReservations' => true, 'Spaces' => true]);

        $switch_result = $this->switchover()->switch(28);
        self::assertTrue($switch_result['ok'], implode("\n", $switch_result['steps']));

        $roles_after_switch = (string) $this->rows('SELECT roles FROM core_pages WHERE core_pages_id = :id', ['id' => $sp])[0]['roles'];
        self::assertNotSame('', $roles_after_switch, 'sanity: Switch must have given the page real roles to protect');

        Settings::set($this->core, Switchover::PAGE_BEFORE, '{not valid json');

        $rollback_result = $this->switchover()->rollback(28);
        self::assertTrue($rollback_result['ok'], implode("\n", $rollback_result['steps']));

        self::assertSame(
            $roles_after_switch,
            (string) $this->rows('SELECT roles FROM core_pages WHERE core_pages_id = :id', ['id' => $sp])[0]['roles'],
            'never opened to everyone (blank roles) — left exactly as Switch set them'
        );
        $found = array_filter($rollback_result['steps'], static fn (string $s): bool => str_contains($s, 'could not be read'));
        self::assertNotEmpty($found, 'the corrupt PAGE_BEFORE must surface its own step sentence');
    }

    /** M3: a [Spaces] Admin who is not also a Super User or Admin sees the import form, never the Switch button. */
    public function testRoutImportHidesTheSwitchButtonFromASpacesAdminOnly(): void
    {
        $this->page('/apps/spaces', 'Spaces');
        $this->switchModules(['Spaces' => true]);
        $this->actAs(29, [900]);

        $html = $this->spaces->rout_import();

        self::assertStringContainsString('Bring them in', $html);
        self::assertStringNotContainsString('submit_switch', $html);
    }

    /** M3: the same gate on the rollback panel once Spaces is live. */
    public function testRoutImportHidesTheRollbackButtonFromASpacesAdminOnlyOnceLive(): void
    {
        $this->page('/apps/spaces', 'Spaces');
        $this->switchModules(['Spaces' => true]);
        self::assertTrue($this->switchover()->switch(28)['ok']);

        $this->actAs(29, [900]);
        $html = $this->spaces->rout_import();

        self::assertStringContainsString('Switch and rollback', $html);
        self::assertStringNotContainsString('submit_rollback', $html);
        self::assertStringContainsString('Only a Super User or Admin', $html);
    }

    /**
     * M5 / Important 4 (final review): a problem Importer::run() reports
     * in Step 1 shows on screen as its own step sentence — AND, when it is
     * a hard failure (here: a claim stuck by an earlier run that never
     * finished), the Switch must stop before Step 2 rather than carry on
     * and turn Desk Reservations off over a desk that never made it into
     * Spaces. Before Important 4 this asserted $result['ok'] === true,
     * which was exactly the bug.
     */
    public function testSwitchSurfacesImporterProblemsAsStepsAndStopsOnAHardFailure(): void
    {
        $this->expects_db_errors = true; // the claim's own UNIQUE collision is genuine (Importer Fix round 2, N5's own convention).
        $this->page('/apps/spaces', 'Spaces');
        $this->switchModules(['Spaces' => true]);
        $this->insertRow('DeskReservations_desks', ['DeskReservations_desks_id' => 1, 'room_number' => '0101', 'desk_number' => 'A']);
        $this->insertRow('spaces_import_map', ['source' => 'desk', 'old_id' => 1, 'new_id' => 0, 'imported_at' => date('Y-m-d H:i:s'), 'adopted' => 0]);

        $result = $this->switchover()->switch(28);

        self::assertFalse($result['ok']);
        self::assertStringContainsString('Nothing was switched', (string) $result['message']);
        $found = array_filter($result['steps'], static fn (string $s): bool => str_contains($s, 'claimed by an earlier run that never finished'));
        self::assertNotEmpty($found, 'importer problems must still surface as their own step sentences');
        // Step 2 onward never ran: no page map row, SWITCHED_AT never set.
        self::assertSame(0, (int) $this->rows("SELECT COUNT(*) AS n FROM spaces_import_map WHERE source = 'page'")[0]['n']);
        self::assertNull(Settings::get($this->core, Switchover::SWITCHED_AT));
    }

    /**
     * Important 4 (final review): a grantOne() failure during the Switch's
     * own Spaces User grants (grantSpacesUser(), the SAME Importer
     * instance Step 1 ran through) must also stop the Switch before Step
     * 2 — it used to roll back silently with no problem line at all.
     */
    public function testSwitchStopsWhenASpacesUserGrantFails(): void
    {
        $this->expects_db_errors = true; // the trigger-forced map insert failure is genuine.
        $this->page('/apps/desk-reservations', 'DeskReservations', roles: '3');
        $this->page('/apps/spaces', 'Spaces');
        $this->switchModules(['DeskReservations' => true, 'Spaces' => true]);
        $this->person(41, 'Jamie', 'Lee');
        $this->db->exec(
            "CREATE TRIGGER fail_role_grant_switch_map
             BEFORE INSERT ON spaces_import_map
             WHEN NEW.source = 'role_grant_switch'
             BEGIN SELECT RAISE(ABORT, 'simulated failure'); END"
        );

        $result = $this->switchover()->switch(28);

        $this->db->exec('DROP TRIGGER fail_role_grant_switch_map');

        self::assertFalse($result['ok']);
        self::assertStringContainsString('Nothing was switched', (string) $result['message']);
        $found = array_filter($result['steps'], static fn (string $s): bool => str_contains($s, 'Could not grant a Spaces role'));
        self::assertNotEmpty($found, 'the failed grant must surface as its own step sentence');
        self::assertFalse($this->holds(41, 901), 'the grant must not have landed with no map row to undo it by');
        self::assertSame(0, (int) $this->rows("SELECT COUNT(*) AS n FROM spaces_import_map WHERE source = 'page'")[0]['n']);
        self::assertNull(Settings::get($this->core, Switchover::SWITCHED_AT));
    }

    /** M6: a page on a different site is never seen as this site's Spaces page. */
    public function testPageLookupsAreScopedToThisSite(): void
    {
        $this->insertRow('core_pages', [
            'core_sites_id' => 2, 'user_id' => 28, 'page_title' => 'Spaces', 'content' => '', 'roles' => '',
            'page_url' => '/apps/spaces', 'parent_id' => 0, 'page_order' => 0,
            'date_created' => date('Y-m-d H:i:s'), 'date_modified' => date('Y-m-d H:i:s'),
            'is_published' => 1, 'module_id' => 'Spaces', 'deleted' => 0,
        ]);

        $result = $this->switchover()->switch(28);

        self::assertFalse($result['ok']);
        self::assertStringContainsString('Spaces has no page yet', $result['message']);
    }

    /**
     * M8: meeting_occurrences lacking Spaces' columns (a half-finished
     * Meetings upgrade) is skipped, with its own step sentence, while
     * meetings (which has them) still gets rewritten.
     */
    public function testSwitchSkipsAMeetingsTableThatLacksSpacesColumnsButStillMovesTheOther(): void
    {
        $this->page('/apps/spaces', 'Spaces');
        $this->switchModules(['Spaces' => true]);

        $this->db->exec('DROP TABLE meeting_occurrences');
        $this->db->exec('CREATE TABLE meeting_occurrences (meeting_occurrences_id INTEGER PRIMARY KEY AUTOINCREMENT, meetings_id INTEGER NOT NULL, room_assets_id INTEGER NULL, asset_checkout_id INTEGER NULL)');

        $this->importedRoom(old: 7, new: 70);
        $this->importedRoomBooking(old: 100, new: 1000);
        $this->db->exec('INSERT INTO meetings (meetings_id, room_assets_id, asset_checkout_id) VALUES (1, 7, 100)');
        $this->db->exec('INSERT INTO meeting_occurrences (meeting_occurrences_id, meetings_id, room_assets_id, asset_checkout_id) VALUES (5, 1, 7, 100)');

        $result = $this->switchover()->switch(28);

        self::assertTrue($result['ok'], implode("\n", $result['steps']));
        self::assertSame(1000, (int) $this->rows('SELECT spaces_booking_id FROM meetings WHERE meetings_id = 1')[0]['spaces_booking_id']);

        $found = array_filter($result['steps'], static fn (string $s): bool => str_contains($s, 'meeting_occurrences') && str_contains($s, 'left alone'));
        self::assertNotEmpty($found);

        // meeting_occurrences has no Spaces columns to even check — it was
        // never touched, not merely left unmatched.
        self::assertSame(
            [['meeting_occurrences_id' => 5, 'meetings_id' => 1, 'room_assets_id' => 7, 'asset_checkout_id' => 100]],
            $this->rows('SELECT meeting_occurrences_id, meetings_id, room_assets_id, asset_checkout_id FROM meeting_occurrences')
        );
    }

    /** M10: rollback's direct DELETE (no prior core_modules row) must not leave Modules::is_enabled() answering a stale cached false. */
    public function testRollbackLeavesIsEnabledAnsweringFreshAfterDeletingTheModuleRow(): void
    {
        $this->page('/apps/desk-reservations', 'DeskReservations', roles: '51');
        $this->page('/apps/spaces', 'Spaces');
        $this->switchModules(['DeskReservations' => true, 'Spaces' => true]);

        self::assertTrue($this->switchover()->switch(28)['ok']);
        self::assertFalse(Modules::is_enabled($this->core, 'DeskReservations'));

        self::assertTrue($this->switchover()->rollback(28)['ok']);

        self::assertSame([], $this->rows("SELECT 1 FROM core_modules WHERE module_name = 'DeskReservations'"));
        // no row at all defaults to ON (modules are opt-in only once Run
        // Updates has recorded every module already in use) — the stale
        // cache set_enabled() left behind during switch() must not answer
        // this instead.
        self::assertTrue(Modules::is_enabled($this->core, 'DeskReservations'));
    }

    /**
     * M11: a genuinely failed read (never a bare "no rows") during a
     * rollback step stops that step and reports it, without deleting the
     * map rows it was about to restore from.
     */
    public function testAFailedReadDuringRollbackStopsThatStepWithoutDeletingItsMapRows(): void
    {
        $this->expects_db_errors = true;

        $this->page('/apps/spaces', 'Spaces');
        $this->switchModules(['Spaces' => true]);
        self::assertTrue($this->switchover()->switch(28)['ok']);

        $this->insertRow('spaces_import_map', ['source' => 'ql_site', 'old_id' => 999, 'new_id' => 1, 'imported_at' => date('Y-m-d H:i:s'), 'adopted' => 0]);
        $this->db->exec('ALTER TABLE core_quicklinks RENAME COLUMN url_link TO url_link_renamed');

        $result = $this->switchover()->rollback(28);

        self::assertFalse($result['ok']);
        self::assertSame(1, (int) $this->rows("SELECT COUNT(*) AS n FROM spaces_import_map WHERE source = 'ql_site'")[0]['n'], 'a failed read must not delete its own map rows');
    }

    /** M2: a session holding only [Spaces] Admin (900) may not switch — nothing is written. */
    public function testSubmitSwitchRefusesForASpacesAdminOnly(): void
    {
        $this->page('/apps/spaces', 'Spaces');
        $this->switchModules(['Spaces' => true]);
        $this->actAs(29, [900]);

        $before = $this->snapshot(['core_pages', 'core_modules', 'spaces_import_map']);

        [$result, $report] = $this->callSubmitSwitchOrRollback('submit_switch');

        self::assertFalse($result);
        self::assertStringContainsString('Super Users and Admins', $report);
        self::assertSame($before, $this->snapshot(['core_pages', 'core_modules', 'spaces_import_map']));
    }

    /** M2: the same refusal on submit_rollback, once switched. */
    public function testSubmitRollbackRefusesForASpacesAdminOnly(): void
    {
        $this->page('/apps/spaces', 'Spaces');
        $this->switchModules(['Spaces' => true]);
        self::assertTrue($this->switchover()->switch(28)['ok']);
        $this->actAs(29, [900]);

        $before = $this->snapshot(['core_pages', 'core_modules', 'spaces_import_map']);

        [$result, $report] = $this->callSubmitSwitchOrRollback('submit_rollback');

        self::assertFalse($result);
        self::assertStringContainsString('Super Users and Admins', $report);
        self::assertSame($before, $this->snapshot(['core_pages', 'core_modules', 'spaces_import_map']));
    }

    /**
     * submit_switch()/submit_rollback() call post_save_action() with a
     * redirect, and the real one does header()+exit() — fatal inside a
     * test. Swapped for a stub, as Tests/ImporterTest.php's own
     * callSubmitImport() does.
     *
     * @return array{0: bool, 1: string}
     */
    private function callSubmitSwitchOrRollback(string $method): array
    {
        $core = $this->createStub(\estuaries\Core::class);
        $core->db     = $this->db;
        $core->config = $this->core->config;
        $report = null;
        $core->method('post_save_action')->willReturnCallback(function ($ok, $error) use (&$report): void {
            $report = $ok ?? $error;
        });
        $this->spaces->core = $core;

        $result = $this->spaces->$method([], []);

        return [$result, (string) $report];
    }

    /* =====================================================================
     * Fix round 2 findings
     * ================================================================== */

    /**
     * N1: a rooms-only site (no Desk Reservations page, no Checkout page,
     * nobody for grantSpacesUser() to grant to) writes NO spaces_import_map
     * row at all for its page move — movePage()'s rooms-only branch never
     * calls recordMap() — yet it does write PAGE_BEFORE and change the
     * page's own roles before step 5 (the widget/quick links) fails here.
     * Pre-fix, hasAnythingToRollBack() would have seen nothing and refused
     * both partial() and rollback() outright, stranding that page change
     * with no way back. Also proves a second switch() is blocked first.
     */
    public function testPartialRollbackIsDetectedOnARoomsOnlySwitchWithNothingInTheMap(): void
    {
        $this->expects_db_errors = true;

        $sp = $this->page('/apps/spaces', 'Spaces', roles: '3', parent: 7, order: 5);
        $this->switchModules(['Spaces' => true]);

        // Something for moveHiddenQuickLinks() to attempt, and a trigger
        // that fails exactly that UPDATE — the only write step 5 would
        // otherwise make on a site with no Dashboard placement and no
        // stored quick links at all.
        $this->insertRow('core_quicklinks_hidden', ['user_id' => 28, 'link_key' => 'action:DeskReservations:index', 'date_hidden' => date('Y-m-d H:i:s')]);
        $this->db->exec(
            "CREATE TRIGGER fail_hidden_quicklink_update
             BEFORE UPDATE ON core_quicklinks_hidden
             BEGIN SELECT RAISE(ABORT, 'simulated failure'); END"
        );

        $result = $this->switchover()->switch(28);
        self::assertFalse($result['ok']);

        $this->db->exec('DROP TRIGGER fail_hidden_quicklink_update');

        // Nothing of Switchover's own landed in the map — this is exactly
        // the state N1 fixes hasAnythingToRollBack() for.
        self::assertSame(0, (int) $this->rows('SELECT COUNT(*) AS n FROM spaces_import_map')[0]['n']);

        $switchover = $this->switchover();
        self::assertTrue($switchover->partial(), 'PAGE_BEFORE alone must be enough to mark this partial');
        self::assertContains('A Switch stopped partway. Roll it back before switching again.', $switchover->blockers());

        $second = $this->switchover()->switch(28);
        self::assertFalse($second['ok']);
        self::assertStringContainsString('stopped partway', (string) $second['message']);

        $rollback_result = $switchover->rollback(28);
        self::assertTrue($rollback_result['ok'], implode("\n", $rollback_result['steps']));

        self::assertSame('3', (string) $this->rows('SELECT roles FROM core_pages WHERE core_pages_id = :id', ['id' => $sp])[0]['roles']);
        self::assertNull(Settings::get($this->core, Switchover::PAGE_BEFORE));
        self::assertFalse($switchover->partial());
    }

    /**
     * N2: switch/rollback/switch/rollback — the second round trip finds
     * nothing left to import (the first run's own rows and Admin/Approver
     * grants are never touched by rollback) and ends exactly where the
     * first one did: the same snapshot, no live redirect, and partial()
     * false.
     */
    public function testSwitchRollbackSwitchRollbackMatchesTheStartBothTimes(): void
    {
        $dr = $this->page('/apps/desk-reservations', 'DeskReservations', roles: '51', parent: 4, order: 3);
        $this->page('/apps/spaces', 'Spaces', roles: '1,2,900', parent: 4, order: 9);
        $this->page('/apps/checkout', 'Checkout', roles: '3', parent: 4, order: 2);
        $this->switchModules(['DeskReservations' => true, 'Spaces' => true]);

        // Settle the importer's own saved choice and the Switch-only
        // settings keys before taking the "before" snapshot — same
        // priming testRollbackPutsEverythingBack uses, for the same
        // reason (Settings::set(..., null) upserts rather than deletes).
        $importer = new Importer($this->core);
        $importer->run($importer->default_room_type(), $importer->default_room_calendar());
        Settings::set($this->core, Switchover::SWITCHED_AT, null);
        Settings::set($this->core, Switchover::PAGE_BEFORE, null);

        $this->insertRow('Dashboard_widgets', ['widget_id' => 1, 'widget_name' => 'Desk Reservations', 'use_class' => 'estuaries_modules\\DeskReservations', 'use_method' => 'widget', 'deleted' => 0]);
        $this->insertRow('Dashboard_widgets', ['widget_id' => 2, 'widget_name' => 'Spaces', 'use_class' => 'estuaries_modules\\Spaces\\Spaces', 'use_method' => 'widget', 'deleted' => 0]);
        $this->insertRow('Dashboard', ['Dashboard_id' => 1, 'user_id' => 28, 'widget_id' => 1, 'section' => 'a', 'sort_order' => 1]);
        $this->insertRow('core_quicklinks_hidden', ['user_id' => 28, 'link_key' => 'action:DeskReservations:index', 'date_hidden' => date('Y-m-d H:i:s')]);
        $this->insertRow('core_nav_items', [
            'core_sites_id' => 1, 'menu' => 'main', 'parent_id' => 0, 'sort_order' => 1,
            'label' => 'Desk Reservations', 'core_pages_id' => $dr, 'module_link_key' => null,
            'module_link_page_id' => null, 'is_active' => 1, 'deleted' => 0,
        ]);
        $this->insertRow('core_quicklinks', ['link_text' => 'Desk Reservations', 'url_link' => '/apps/desk-reservations', 'deleted' => 0]);
        $this->insertRow('core_quicklinks_mine', ['user_id' => 28, 'link_text' => 'My desk', 'url_link' => '/apps/desk-reservations/m~/mine', 'deleted' => 0]);

        $tables = [
            'core_pages', 'core_nav_items', 'Dashboard', 'core_quicklinks_hidden', 'core_quicklinks',
            'core_quicklinks_mine', 'core_modules', 'user_roles_lu', 'core_settings', 'Dashboard_widgets',
        ];
        $before = $this->snapshotWithoutStartupStamp($tables);

        foreach ([1, 2] as $round) {
            $switch_result = $this->switchover()->switch(28);
            self::assertTrue($switch_result['ok'], "round {$round} switch: " . implode("\n", $switch_result['steps']));

            $rollback_result = $this->switchover()->rollback(28);
            self::assertTrue($rollback_result['ok'], "round {$round} rollback: " . implode("\n", $rollback_result['steps']));
        }

        self::assertSame($before, $this->snapshotWithoutStartupStamp($tables));
        self::assertSame([], $this->rows('SELECT 1 FROM core_redirects WHERE deleted = 0'));
        self::assertFalse($this->switchover()->partial());
    }

    /**
     * N6: chicagoDateTime()'s own format, pinned against explicit
     * timestamps — never the wall clock (root CLAUDE.md, "Tests must not
     * name a date" is about computing from the clock running the test; a
     * formatter fed a fixed value is fine).
     */
    public function testChicagoDateTimeFormatsAQuarterPastAndAWholeHour(): void
    {
        $method = new ReflectionMethod(Switchover::class, 'chicagoDateTime');

        self::assertSame('Dec. 4, 2026, 9:30 a.m.', $method->invoke(null, '2026-12-04 09:30:00'));
        self::assertSame('Dec. 4, 2026, 4 p.m.', $method->invoke(null, '2026-12-04 16:00:00'));
    }
}
