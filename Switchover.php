<?php
declare(strict_types=0);

namespace estuaries_modules\Spaces;

use estuaries\Authentication;
use estuaries\Core;
use estuaries\Modules;
use estuaries\Settings;

/**
 * The Switch, and its rollback: the one-time move from Desk Reservations
 * and Checkout's rooms to Spaces (Task 15).
 *
 * `switch()` runs seven steps, each its own transaction where the database
 * allows one (the importer re-run manages its own transactions per row —
 * see Importer::claimedInsert() — so it is never wrapped in one of this
 * class's own): bring in anything new, grant [Spaces] User to everyone
 * Importer::user_grantees() names, move Meetings' room bookings onto the
 * map, move the Spaces page into Desk Reservations' place, add redirects,
 * move dashboard widgets and quick links, then turn Desk Reservations off.
 * A step that fails stops the whole Switch there, rolling back only that
 * step's own writes — everything an earlier step wrote (and recorded in
 * spaces_import_map) stays, so rollback() can always undo exactly what did
 * happen, reading the map alone, even from a Switch that stopped partway.
 * `partial()` answers true for exactly that state (something to roll back,
 * but SWITCHED_AT never set) — blockers() names it, and the screen
 * (Concerns\Import::rout_import()/tools_html()) shows the rollback panel
 * for it even though live() itself is still false.
 *
 * `rollback()` undoes steps 6 down to 1 in reverse, reading the same map
 * rows switch() wrote: Desk Reservations back on (its core_modules row —
 * and is_published, NULL included — restored exactly), the page and its
 * menu items put back, the redirects retired (deleted = 1, never removed),
 * dashboard placements and quick links put back, and the [Spaces] User
 * grants made at Switch revoked. It does NOT touch the importer's own rows
 * (desks, rooms, bookings, holidays, off-site days) or the Admin/Approver
 * grants Importer::run() made — those stay, so a later Switch only brings
 * in what is new rather than starting over, and nobody who was already a
 * Desk Reservations admin loses their Spaces role by rolling back someone
 * else's premature Switch. It reports `made_since`: the live bookings made
 * in Spaces itself after the switch, with no importer map row — counts AND
 * the rows themselves (kind, person, space, starts_at/ends_at), so the
 * screen can list exactly what to make again elsewhere.
 *
 * The Spaces page's roles after Switch are the UNION of Desk Reservations'
 * own page roles and the three [Spaces] role ids (decided; see
 * unionRoles()) — rollback restores the page's PAGE_BEFORE roles exactly,
 * never the union.
 *
 * Every write either goes in a map row recorded under its own `source`
 * (Importer's doc comment on Importer::SOURCES lists the exact vocabulary
 * this class adds to the same table) or is read straight back from a page
 * row that was never deleted — so there is nothing this undoes by guessing.
 */
final class Switchover
{
    public const SWITCHED_AT = 'spaces_switched_at';

    /** JSON {"parent_id":…, "page_order":…, "roles":"…"} of the Spaces page before Switch. */
    public const PAGE_BEFORE = 'spaces_page_before';

    /** Tests only: forces live()'s answer regardless of the database. */
    public static ?bool $live_override = null;

    /** live()'s own per-request cache; forget() clears it. */
    private static ?bool $live_cache = null;

    private const SOURCE_PAGE = 'page';
    private const SOURCE_REDIRECT = 'redirect';
    private const SOURCE_PLACEMENT = 'placement';
    private const SOURCE_NAV = 'nav';
    private const SOURCE_NAV_OFF = 'nav_off';
    private const SOURCE_QL_HIDDEN = 'ql_hidden';
    private const SOURCE_QL_SITE = 'ql_site';
    private const SOURCE_QL_MINE = 'ql_mine';
    private const SOURCE_MODULE = 'module';
    private const SOURCE_ROLE_GRANT_SWITCH = 'role_grant_switch';

    /** core_quicklinks_hidden.link_key, old => new (CoreQuicklinks::declared_actions()'s own 'module:key' shape). */
    private const HIDDEN_KEY_REWRITES = [
        'action:DeskReservations:index'            => 'action:Spaces:index',
        'action:Checkout:room_reservation_addnew'  => 'action:Spaces:rooms',
    ];

    public function __construct(private Core $core, private Importer $importer)
    {
    }

    /**
     * Spaces is where bookings happen: switched, or nothing on this
     * database to move. Held per request in a static; forget() clears it.
     */
    public static function live(Core $core): bool
    {
        if (self::$live_override !== null) {
            return self::$live_override;
        }

        if (self::$live_cache !== null) {
            return self::$live_cache;
        }

        return self::$live_cache = (Settings::get($core, self::SWITCHED_AT) !== null)
            || !Importer::sources_present($core);
    }

    public static function forget(): void
    {
        self::$live_cache = null;
    }

    /**
     * Why Switch cannot run yet, each with its own plain sentence. Empty
     * means it can.
     *
     * @return list<string>
     */
    public function blockers(): array
    {
        $core = $this->core;
        $db = $core->db;
        $blockers = [];

        if (Modules::is_enabled($core, 'Meetings') && !$db->column_exists('meetings', 'spaces_booking_id')) {
            $blockers[] = 'Update Meetings to 1.5.0 first: it has to know about Spaces before its room bookings move.';
        }

        $dr_config = Modules::module_config_file($core, 'DeskReservations');
        if (isset($dr_config['facts']['desk_lead_days'])) {
            $blockers[] = 'Update Desk Reservations to 1.16.2 first, so the Camper badge counts Spaces bookings.';
        }

        if ($this->spacesPageRow() === null) {
            $blockers[] = 'Spaces has no page yet. Run Updates, then come back.';
        }

        if (Settings::get($core, self::SWITCHED_AT) !== null) {
            $blockers[] = 'This site already uses Spaces.';
        }

        if ($this->partial()) {
            $blockers[] = 'A Switch stopped partway. Roll it back before switching again.';
        }

        return $blockers;
    }

    /**
     * A Switch stopped partway: steps committed and recorded in
     * spaces_import_map (hasAnythingToRollBack()), but the last step
     * (SWITCHED_AT) never ran — so switch() itself refuses to start again
     * (blockers()) and rollback() must still be reachable from the screen
     * even though live()/tools_html()'s own "switched" check is false.
     */
    public function partial(): bool
    {
        return Settings::get($this->core, self::SWITCHED_AT) === null && $this->hasAnythingToRollBack();
    }

    /**
     * Super Users and Admins only ([1, 2], not [Spaces] Admin — this
     * changes pages, redirects and another module's switch, as Modules
     * Admin does). Checked against the database rather than a session,
     * since this class is handed only a Core and an Importer.
     *
     * @return array{ok:bool, steps: list<string>, message?:string}
     */
    public function switch(int $actor): array
    {
        if (!$this->actorIsSiteAdmin($actor)) {
            return ['ok' => false, 'steps' => [], 'message' => 'Only a Super User or Admin may switch Spaces live.'];
        }

        $blockers = $this->blockers();
        if ($blockers !== []) {
            return ['ok' => false, 'steps' => [], 'message' => implode(' ', $blockers)];
        }

        $steps = [];

        // Step 1: bring in anything new, then grant [Spaces] User to
        // everyone Importer::user_grantees() names — never built into the
        // importer's own run(), which grants only Admin/Approver. Any
        // problem either reports (Fix round 1, M5) goes on screen as its
        // own step sentence, same as every problem the importer's own
        // submit_import() already shows.
        $import_result = $this->importer->run($this->importer->default_room_type(), $this->importer->default_room_calendar());
        $new_bookings = (int) ($import_result['added']['desk_booking'] ?? 0) + (int) ($import_result['added']['room_booking'] ?? 0);
        $steps[] = 'Brought in ' . self::noun($new_bookings, 'booking', 'bookings') . ' made since the last run.';
        foreach ($import_result['problems'] ?? [] as $problem) {
            $steps[] = $problem;
        }

        $grant_result = $this->grantSpacesUser();
        $steps[] = 'Gave ' . self::noun($grant_result['granted'], 'person', 'people') . ' the Spaces User role.';
        foreach ($grant_result['problems'] as $problem) {
            $steps[] = $problem;
        }

        // Important 4 (final review): a hard failure in Step 1 — a row
        // that could not be brought in, a claim stuck by a run that never
        // finished, a transaction that could not even start, or (since
        // grantSpacesUser() calls grantOne() on this SAME Importer
        // instance) a Spaces User grant that failed — must stop the Switch
        // here. Carrying on past it meant Step 6 turned Desk Reservations
        // off over a booking or a grant that, in fact, never made it into
        // Spaces; the bookings that failed were then no longer live
        // anywhere.
        if ($this->importer->hardFailures() !== []) {
            return $this->stepFailed($steps, 'Nothing was switched: fix the problems above, then try again.');
        }

        // Step 2: Meetings' room bookings, through the map only.
        $meetings = $this->rewriteMeetings();
        if (!$meetings['ok']) {
            return $this->stepFailed($steps, $meetings['message'] ?? 'could not move meeting room bookings to Spaces');
        }
        foreach ($meetings['skipped'] as $table) {
            $steps[] = "{$table} does not have Spaces' columns yet, so its room bookings were left alone.";
        }
        if ($meetings['applicable']) {
            $steps[] = 'Moved ' . self::noun($meetings['moved'], 'meeting room booking', 'meeting room bookings') . ' to Spaces.';
            if ($meetings['unmatched'] > 0) {
                // Minor 8 (final review): in Spaces mode the room is not
                // held at all — the old sentence said this booking "keeps
                // their Checkout booking," but nothing holds the room for
                // it any more, and the leftover Checkout hold (and its
                // calendar event) is never released on its own.
                $steps[] = self::noun($meetings['unmatched'], 'meeting room booking', 'meeting room bookings')
                    . ' had no match; ' . ($meetings['unmatched'] === 1 ? 'its room is' : 'their rooms are') . ' not held in Spaces.';
            }
            if ($meetings['unmatched_rooms'] > 0) {
                $steps[] = self::noun($meetings['unmatched_rooms'], 'meeting room', 'meeting rooms')
                    . ' had no match; ' . ($meetings['unmatched_rooms'] === 1 ? 'that date shows' : 'those dates show')
                    . ' as online in Meetings until its room is set again.';
            }
        }

        // Step 3: the page.
        $pages = $this->pageContext();
        $page_result = $this->movePage($pages);
        if (!$page_result['ok']) {
            return $this->stepFailed($steps, $page_result['message'] ?? 'could not move the Spaces page');
        }
        $steps[] = $pages['dr'] !== null
            ? "Moved the Spaces page into Desk Reservations' place, and unpublished Desk Reservations."
            : 'Opened the Spaces page to everyone.';

        // Step 4: redirects.
        $redirects = $this->addRedirects($pages);
        if (!$redirects['ok']) {
            return $this->stepFailed($steps, $redirects['message'] ?? 'could not add the redirects');
        }
        $steps[] = $redirects['count'] > 0
            ? 'Added ' . self::noun($redirects['count'], 'redirect', 'redirects') . ' so old links still work.'
            : 'No redirects were needed.';

        // Step 5: the widget and quick links.
        $moved = $this->movePlacementsAndQuickLinks($pages);
        if (!$moved['ok']) {
            return $this->stepFailed($steps, $moved['message'] ?? 'could not move dashboard widgets and quick links');
        }
        $steps[] = 'Moved dashboard widgets and quick links to Spaces.';

        // Step 6: Desk Reservations off.
        $off = $this->turnDeskReservationsOff();
        if (!$off['ok']) {
            return $this->stepFailed($steps, $off['message'] ?? 'could not turn Desk Reservations off');
        }
        $steps[] = 'Desk Reservations is off. Nothing was deleted.';

        // Step 7: done. The database's own clock (Fix round 1, M7), not
        // PHP's: date_added on every row this Switch touched was stamped
        // by the same database, and SELECT CURRENT_TIMESTAMP reads back in
        // the same 'Y-m-d H:i:s' shape on both MySQL and SQLite.
        if (!Settings::set($this->core, self::SWITCHED_AT, $this->dbNow())) {
            return $this->stepFailed($steps, 'could not record that Spaces is switched on');
        }
        self::forget();

        return ['ok' => true, 'steps' => $steps];
    }

    /**
     * Undoes steps 6 down to 1, reading spaces_import_map alone — so this
     * can undo a Switch that stopped partway, exactly as well as a
     * complete one. Never touches the importer's own rows or its
     * Admin/Approver grants.
     *
     * @return array{ok:bool, steps: list<string>, made_since: array{desk:int, room:int, meetings:int, orphaned:int, rows: list<array{kind:string, action:string, person:string, space:string, starts_at:string, ends_at:string}>}, message?:string}
     */
    public function rollback(int $actor): array
    {
        $empty_made_since = ['desk' => 0, 'room' => 0, 'meetings' => 0, 'orphaned' => 0, 'rows' => []];

        if (!$this->actorIsSiteAdmin($actor)) {
            return ['ok' => false, 'steps' => [], 'made_since' => $empty_made_since, 'message' => 'Only a Super User or Admin may roll Spaces back.'];
        }

        // SWITCHED_AT is only ever set as switch()'s own last step, so a
        // switch that stopped partway (a failed later step) never sets it —
        // and that is exactly the Switch this must still be able to undo
        // "from the map alone". Refuse only when there is truly nothing to
        // roll back either way.
        $switched_at = Settings::get($this->core, self::SWITCHED_AT);
        if ($switched_at === null && !$this->hasAnythingToRollBack()) {
            return ['ok' => false, 'steps' => [], 'made_since' => $empty_made_since, 'message' => 'This site has not switched to Spaces.'];
        }

        $made_since = $switched_at !== null ? $this->madeSince($switched_at) : $empty_made_since;
        $steps = [];

        $off = $this->restoreModule();
        if (!$off['ok']) {
            return $this->stepFailed($steps, $off['message'] ?? 'could not turn Desk Reservations back on', $made_since);
        }
        $steps[] = 'Desk Reservations is back on.';

        $moved = $this->restorePlacementsAndQuickLinks();
        if (!$moved['ok']) {
            return $this->stepFailed($steps, $moved['message'] ?? 'could not move dashboard widgets and quick links back', $made_since);
        }
        $steps[] = 'Moved dashboard widgets and quick links back.';

        $redirects = $this->removeRedirects();
        if (!$redirects['ok']) {
            return $this->stepFailed($steps, $redirects['message'] ?? 'could not remove the redirects', $made_since);
        }
        $steps[] = 'Removed the redirects.';

        $page = $this->restorePage();
        if (!$page['ok']) {
            return $this->stepFailed($steps, $page['message'] ?? 'could not move the Spaces page back', $made_since);
        }
        $steps[] = 'Moved the Spaces page back and republished Desk Reservations.';
        if (!empty($page['note'])) {
            // Minor 3 (final review): a corrupt PAGE_BEFORE's own note.
            $steps[] = $page['note'];
        }

        $roles = $this->revokeSwitchRoleGrants();
        if (!$roles['ok']) {
            return $this->stepFailed($steps, $roles['message'] ?? 'could not take back the Spaces User role', $made_since);
        }
        $steps[] = 'Took back the Spaces User role granted at the switch.';

        Settings::set($this->core, self::SWITCHED_AT, null);
        self::forget();

        return ['ok' => true, 'steps' => $steps, 'made_since' => $made_since];
    }

    /* =====================================================================
     * SWITCH, STEP BY STEP
     * ================================================================== */

    /** @return array{granted:int, problems: list<string>} */
    private function grantSpacesUser(): array
    {
        $role_id = $this->importer->roleId(Spaces::ROLE_USER, 'Spaces');
        if ($role_id <= 0) {
            return ['granted' => 0, 'problems' => []];
        }

        $problems = [];
        $granted = 0;
        foreach ($this->importer->user_grantees() as $user_id) {
            $granted += $this->importer->grantOne($user_id, $role_id, $problems, self::SOURCE_ROLE_GRANT_SWITCH);
        }

        return ['granted' => $granted, 'problems' => $problems];
    }

    /**
     * meetings/meeting_occurrences rows rewritten through the map only
     * (Importer::mapped() ignores new_id <= 0): asset_checkout_id ->
     * spaces_booking_id, room_assets_id -> room_spaces_id, independently of
     * each other — a row whose booking has no match still gets its new
     * room id, and keeps its old asset_checkout_id either way. Each table
     * is checked for both columns on its own (Fix round 1, M8): a site
     * where `meetings` has them but `meeting_occurrences` does not (a
     * half-finished Meetings upgrade) moves what it can and reports the
     * other table skipped, rather than querying a column that is not
     * there and reading a failed SELECT as "nothing to move" — readChecked()
     * throws instead, so that failure stops this step rather than silently
     * doing nothing.
     *
     * Important 3 (final review): re-derives BOTH columns from the row's
     * CURRENT asset_checkout_id/room_assets_id through the map on EVERY
     * Switch, rather than only filling a NULL spaces_booking_id/
     * room_spaces_id. After Rollback leaves a row's Spaces ids stale (they
     * are never cleared — "the Meetings rewrite has no map row and no
     * rollback" stays true), a meeting re-booked or moved in Checkout
     * before a second Switch would otherwise be skipped by an IS NULL
     * filter and keep pointing at the OLD, pre-rollback Spaces copy. A row
     * already pointing at the right id is left untouched (no write, no
     * count), so a plain re-Switch of an already-correct row never
     * re-counts as "moved"; one with no match at all is cleared to NULL
     * (never a stale fallback, the same "never fall back" rule the room
     * side already followed).
     *
     * @return array{ok:bool, applicable?:bool, moved?:int, unmatched?:int, unmatched_rooms?:int, skipped?: list<string>, message?:string}
     */
    private function rewriteMeetings(): array
    {
        $db = $this->core->db;
        $tables = [];
        $skipped = [];

        foreach (['meetings' => 'meetings_id', 'meeting_occurrences' => 'meeting_occurrences_id'] as $table => $pk) {
            if (!$db->table_exists($table)) {
                continue;
            }

            if (!$db->column_exists($table, 'spaces_booking_id') || !$db->column_exists($table, 'room_spaces_id')) {
                $skipped[] = $table;

                continue;
            }

            $tables[$table] = $pk;
        }

        if ($tables === []) {
            return ['ok' => true, 'applicable' => false, 'moved' => 0, 'unmatched' => 0, 'unmatched_rooms' => 0, 'skipped' => $skipped];
        }

        if (!$db->begin_transaction()) {
            return ['ok' => false, 'message' => 'could not start a transaction to move meeting room bookings; nothing was changed'];
        }

        $moved = 0;
        $unmatched = 0;
        $unmatched_rooms = 0;

        try {
            foreach ($tables as $table => $pk) {
                foreach ($this->readChecked(
                    "SELECT {$pk} AS id, asset_checkout_id, spaces_booking_id FROM {$table}
                      WHERE asset_checkout_id IS NOT NULL",
                    'move meeting room bookings'
                ) as $row) {
                    $new_booking = $this->importer->mapped('room_booking', (int) $row['asset_checkout_id']);
                    $current     = $row['spaces_booking_id'] !== null ? (int) $row['spaces_booking_id'] : null;

                    // Counted every Switch, whether or not anything is
                    // actually written below — a row with no match stays
                    // reported as unmatched even on a later re-Switch that
                    // already found no match the time before.
                    if ($new_booking === null) {
                        $unmatched++;
                    }

                    if ($new_booking === $current) {
                        continue;
                    }

                    if ($new_booking !== null) {
                        $moved++;
                    }

                    if (!$db->update(
                        "UPDATE {$table} SET spaces_booking_id = :booking WHERE {$pk} = :id",
                        ['booking' => $new_booking, 'id' => (int) $row['id']]
                    )) {
                        throw new \RuntimeException("could not move a {$table} row's room booking");
                    }
                }

                // A room with no match leaves the date with no room at all
                // (never a Checkout fallback, root CLAUDE.md's "never
                // fall back" rule) — that date shows online in Meetings
                // until its room is set again by hand (an accepted
                // consequence, module CLAUDE.md).
                foreach ($this->readChecked(
                    "SELECT {$pk} AS id, room_assets_id, room_spaces_id FROM {$table}
                      WHERE room_assets_id IS NOT NULL",
                    'move meeting room bookings'
                ) as $row) {
                    $new_room     = $this->importer->mapped('room', (int) $row['room_assets_id']);
                    $current_room = $row['room_spaces_id'] !== null ? (int) $row['room_spaces_id'] : null;

                    if ($new_room === null) {
                        $unmatched_rooms++;
                    }

                    if ($new_room === $current_room) {
                        continue;
                    }

                    if (!$db->update(
                        "UPDATE {$table} SET room_spaces_id = :room WHERE {$pk} = :id",
                        ['room' => $new_room, 'id' => (int) $row['id']]
                    )) {
                        throw new \RuntimeException("could not move a {$table} row's room");
                    }
                }
            }
        } catch (\Throwable $e) {
            $db->roll_back();

            return ['ok' => false, 'message' => $e->getMessage()];
        }

        if (!$db->commit()) {
            $db->roll_back();

            return ['ok' => false, 'message' => 'could not save the meeting room bookings'];
        }

        return ['ok' => true, 'applicable' => true, 'moved' => $moved, 'unmatched' => $unmatched, 'unmatched_rooms' => $unmatched_rooms, 'skipped' => $skipped];
    }

    /**
     * The Spaces page ($P_s), the Desk Reservations page ($P_dr, or null on
     * a rooms-only site) and the Checkout page ($checkout, or null), read
     * once and reused by movePage(), addRedirects() and
     * movePlacementsAndQuickLinks().
     */
    private function pageContext(): array
    {
        return [
            'sp'       => $this->spacesPageRow(),
            'dr'       => $this->deskReservationsPageRow(),
            'checkout' => $this->checkoutPageRow(),
        ];
    }

    /**
     * Saves $P_s's own parent_id/page_order/roles (and $P_dr's own
     * is_published, NULL included — Fix round 1, M1) to PAGE_BEFORE, gives
     * $P_s $P_dr's parent_id/page_order and the UNION of $P_dr's roles with
     * the three [Spaces] role ids (decided, Fix round 1 I5 — stable order:
     * Admin, Approver, User, config.php's own declared order; 1/2 are kept
     * whenever either list already carries them, since union never drops
     * anything $P_dr's own roles already had), unpublishes $P_dr, repoints
     * person-made menu items at $P_s (map 'nav') and retires Desk
     * Reservations' own synced ones (map 'nav_off'). With no $P_dr (a
     * rooms-only site), $P_s keeps today's behavior — open to everyone
     * ('3') — unioned with the same three Spaces role ids, so a role check
     * that lists ids rather than relying on '3' meaning "anyone" still
     * passes once this site later also has a Desk Reservations-shaped page.
     */
    private function movePage(array $pages): array
    {
        $db = $this->core->db;
        $sp = $pages['sp'];
        $dr = $pages['dr'];

        if ($sp === null) {
            // blockers() already refuses to reach here with no Spaces page.
            return ['ok' => true];
        }

        if (!$db->begin_transaction()) {
            return ['ok' => false, 'message' => 'could not start a transaction to move the page; nothing was changed'];
        }

        try {
            $before = json_encode([
                'parent_id'       => (int) $sp['parent_id'],
                'page_order'      => $sp['page_order'] !== null ? (int) $sp['page_order'] : null,
                'roles'           => (string) ($sp['roles'] ?? ''),
                'dr_is_published' => $dr !== null ? $dr['is_published'] : null,
            ]);

            if (!Settings::set($this->core, self::PAGE_BEFORE, $before)) {
                throw new \RuntimeException("could not save the Spaces page's own state");
            }

            if ($dr !== null) {
                if (!$db->update(
                    'UPDATE core_pages SET parent_id = :parent, page_order = :order, roles = :roles WHERE core_pages_id = :id',
                    [
                        'parent' => (int) $dr['parent_id'],
                        'order'  => $dr['page_order'],
                        'roles'  => $this->unionRoles((string) ($dr['roles'] ?? '')),
                        'id'     => (int) $sp['core_pages_id'],
                    ]
                )) {
                    throw new \RuntimeException('could not move the Spaces page');
                }

                if (!$db->update('UPDATE core_pages SET is_published = 0 WHERE core_pages_id = :id', ['id' => (int) $dr['core_pages_id']])) {
                    throw new \RuntimeException('could not unpublish Desk Reservations');
                }

                if (!$this->recordMap(self::SOURCE_PAGE, (int) $dr['core_pages_id'], (int) $sp['core_pages_id'])) {
                    throw new \RuntimeException('could not record the page move');
                }

                foreach ($db->select(
                    'SELECT core_nav_items_id FROM core_nav_items
                      WHERE core_pages_id = :id AND module_link_key IS NULL AND deleted = 0',
                    ['id' => (int) $dr['core_pages_id']]
                ) ?: [] as $row) {
                    $nav_id = (int) $row['core_nav_items_id'];

                    if (!$db->update('UPDATE core_nav_items SET core_pages_id = :sp WHERE core_nav_items_id = :id', ['sp' => (int) $sp['core_pages_id'], 'id' => $nav_id])
                        || !$this->recordMap(self::SOURCE_NAV, $nav_id, (int) $dr['core_pages_id'])) {
                        throw new \RuntimeException('could not repoint a menu item');
                    }
                }

                foreach ($db->select(
                    'SELECT core_nav_items_id FROM core_nav_items
                      WHERE module_link_page_id = :id AND deleted = 0 AND is_active = 1',
                    ['id' => (int) $dr['core_pages_id']]
                ) ?: [] as $row) {
                    $nav_id = (int) $row['core_nav_items_id'];

                    if (!$db->update('UPDATE core_nav_items SET is_active = 0 WHERE core_nav_items_id = :id', ['id' => $nav_id])
                        || !$this->recordMap(self::SOURCE_NAV_OFF, $nav_id, 1)) {
                        throw new \RuntimeException('could not retire a menu item');
                    }
                }
            } else {
                if (!$db->update('UPDATE core_pages SET roles = :roles WHERE core_pages_id = :id', ['roles' => $this->unionRoles('3'), 'id' => (int) $sp['core_pages_id']])) {
                    throw new \RuntimeException('could not open the Spaces page');
                }
            }
        } catch (\Throwable $e) {
            $db->roll_back();

            return ['ok' => false, 'message' => $e->getMessage()];
        }

        if (!$db->commit()) {
            $db->roll_back();

            return ['ok' => false, 'message' => 'could not save the page move'];
        }

        return ['ok' => true];
    }

    /**
     * One redirect from $P_dr's own url to $P_s's (prefix, so everything
     * under it keeps working), and, only when a Checkout page exists, one
     * from its room-booking address to $P_s's rooms tab (exact). Both 302
     * (temporary), so a rollback is never stuck behind a browser's cache of
     * a 301; the cleanup release turns them to 301.
     */
    private function addRedirects(array $pages): array
    {
        $db = $this->core->db;
        $sp = $pages['sp'];

        if ($sp === null) {
            return ['ok' => true, 'count' => 0];
        }

        $sp_url = rtrim((string) $sp['page_url'], '/');
        $count = 0;

        if (!$db->begin_transaction()) {
            return ['ok' => false, 'message' => 'could not start a transaction to add the redirects; nothing was changed'];
        }

        try {
            if ($pages['dr'] !== null) {
                $dr = $pages['dr'];
                $dr_url = rtrim((string) $dr['page_url'], '/');

                $id = (int) $db->insert_form([
                    'core_sites_id' => (int) $dr['core_sites_id'],
                    'url_from'      => $dr_url,
                    'url_to'        => $sp_url,
                    'match_type'    => 'prefix',
                    'status_code'   => 302,
                    'core_pages_id' => (int) $dr['core_pages_id'],
                    'note'          => 'Spaces Switch: rooms and desks moved to Spaces',
                ], 'core_redirects', true);

                if (!$id) {
                    throw new \RuntimeException('could not add the Desk Reservations redirect');
                }
                if (!$this->recordMap(self::SOURCE_REDIRECT, $id, $id)) {
                    throw new \RuntimeException('could not record the Desk Reservations redirect');
                }
                $count++;
            }

            if ($pages['checkout'] !== null) {
                $checkout = $pages['checkout'];
                $checkout_url = rtrim((string) $checkout['page_url'], '/') . '/m~/room/reservation/addnew';

                $id = (int) $db->insert_form([
                    'core_sites_id' => (int) $checkout['core_sites_id'],
                    'url_from'      => $checkout_url,
                    'url_to'        => $sp_url . '/m~/rooms',
                    'match_type'    => 'exact',
                    'status_code'   => 302,
                    'core_pages_id' => (int) $checkout['core_pages_id'],
                    'note'          => 'Spaces Switch: rooms and desks moved to Spaces',
                ], 'core_redirects', true);

                if (!$id) {
                    throw new \RuntimeException('could not add the Checkout rooms redirect');
                }
                if (!$this->recordMap(self::SOURCE_REDIRECT, $id, $id)) {
                    throw new \RuntimeException('could not record the Checkout rooms redirect');
                }
                $count++;
            }
        } catch (\Throwable $e) {
            $db->roll_back();

            return ['ok' => false, 'message' => $e->getMessage()];
        }

        if (!$db->commit()) {
            $db->roll_back();

            return ['ok' => false, 'message' => 'could not save the redirects'];
        }

        return ['ok' => true, 'count' => $count];
    }

    /**
     * Every Dashboard placement of Desk Reservations' widget moves to
     * Spaces' own widget row, unless that person already has Spaces'
     * widget placed (map 'placement': old = Dashboard_id, new = the old
     * widget id, so rollback knows what to put back). The hidden-quick-link
     * keys and the url_link columns are rewritten the same way, each
     * skipped where the new key/url is already there.
     */
    private function movePlacementsAndQuickLinks(array $pages): array
    {
        $db = $this->core->db;
        [$dr_url, $sp_url, $checkout_url, $sp_rooms_url] = $this->urls($pages);

        if (!$db->begin_transaction()) {
            return ['ok' => false, 'message' => 'could not start a transaction to move the dashboard widget and quick links; nothing was changed'];
        }

        try {
            $this->movePlacements($db);
            $this->moveHiddenQuickLinks($db);
            $this->rewriteStoredUrls($db, 'core_quicklinks', 'core_quicklinks_id', self::SOURCE_QL_SITE, $dr_url, $sp_url, $checkout_url, $sp_rooms_url);
            $this->rewriteStoredUrls($db, 'core_quicklinks_mine', 'core_quicklinks_mine_id', self::SOURCE_QL_MINE, $dr_url, $sp_url, $checkout_url, $sp_rooms_url);
        } catch (\Throwable $e) {
            $db->roll_back();

            return ['ok' => false, 'message' => $e->getMessage()];
        }

        if (!$db->commit()) {
            $db->roll_back();

            return ['ok' => false, 'message' => 'could not move the widget and quick links'];
        }

        return ['ok' => true];
    }

    private function movePlacements($db): void
    {
        $dr_widget = $this->widgetRow('DeskReservations');
        $sp_widget = $this->widgetRow('Spaces');

        if ($dr_widget === null || $sp_widget === null) {
            return;
        }

        $dr_id = (int) $dr_widget['widget_id'];
        $sp_id = (int) $sp_widget['widget_id'];

        foreach ($db->select('SELECT Dashboard_id, user_id FROM Dashboard WHERE widget_id = :id', ['id' => $dr_id]) ?: [] as $row) {
            $dash_id = (int) $row['Dashboard_id'];
            $user_id = $row['user_id'];

            $already = $db->select(
                'SELECT 1 FROM Dashboard WHERE widget_id = :sp AND ' . ($user_id === null ? 'user_id IS NULL' : 'user_id = :user'),
                $user_id === null ? ['sp' => $sp_id] : ['sp' => $sp_id, 'user' => $user_id],
                true
            );
            if ($already) {
                continue;
            }

            if (!$db->update('UPDATE Dashboard SET widget_id = :new WHERE Dashboard_id = :id', ['new' => $sp_id, 'id' => $dash_id])
                || !$this->recordMap(self::SOURCE_PLACEMENT, $dash_id, $dr_id)) {
                throw new \RuntimeException('could not move a dashboard placement');
            }
        }
    }

    private function moveHiddenQuickLinks($db): void
    {
        foreach (self::HIDDEN_KEY_REWRITES as $old_key => $new_key) {
            foreach ($db->select('SELECT core_quicklinks_hidden_id, user_id FROM core_quicklinks_hidden WHERE link_key = :key', ['key' => $old_key]) ?: [] as $row) {
                $hid = (int) $row['core_quicklinks_hidden_id'];
                $uid = (int) $row['user_id'];

                $already = $db->select('SELECT 1 FROM core_quicklinks_hidden WHERE user_id = :u AND link_key = :k', ['u' => $uid, 'k' => $new_key], true);
                if ($already) {
                    continue;
                }

                if (!$db->update('UPDATE core_quicklinks_hidden SET link_key = :new WHERE core_quicklinks_hidden_id = :id', ['new' => $new_key, 'id' => $hid])
                    || !$this->recordMap(self::SOURCE_QL_HIDDEN, $hid, 1)) {
                    throw new \RuntimeException('could not move a hidden quick link');
                }
            }
        }
    }

    private function rewriteStoredUrls($db, string $table, string $pk, string $source, ?string $dr_url, string $sp_url, ?string $checkout_url, string $sp_rooms_url): void
    {
        foreach ($db->select("SELECT {$pk} AS id, url_link FROM {$table}") ?: [] as $row) {
            $new_url = $this->rewriteUrl((string) $row['url_link'], $dr_url, $sp_url, $checkout_url, $sp_rooms_url);
            if ($new_url === null) {
                continue;
            }

            $id = (int) $row['id'];

            if (!$db->update("UPDATE {$table} SET url_link = :url WHERE {$pk} = :id", ['url' => $new_url, 'id' => $id])
                || !$this->recordMap($source, $id, 1)) {
                throw new \RuntimeException('could not rewrite a stored link');
            }
        }
    }

    /**
     * Checkout's own room address, matched exactly, before falling back to
     * the Desk Reservations prefix — matched only at a path segment
     * boundary (Fix round 1, I4): the url equals the prefix outright, or
     * starts with the prefix followed by '/', '?' or '#'. A sibling page
     * whose own url merely starts with the same characters
     * ('/apps/desk-reservations-old') is left alone in both directions,
     * since restorePlacementsAndQuickLinks() calls this with the arguments
     * swapped to undo the same rewrite.
     *
     * $to_prefix/$exact_to are nullable (Minor 2, final review): calling
     * this in reverse (restorePlacementsAndQuickLinks()) with a page now
     * missing — no Desk Reservations page, or no Checkout page, to
     * restore the link to — passes null rather than an empty string, so a
     * match returns null ("leave this link alone") instead of blanking
     * the stored url_link to ''.
     */
    private function rewriteUrl(string $url, ?string $from_prefix, ?string $to_prefix, ?string $exact_from, ?string $exact_to): ?string
    {
        if ($exact_from !== null && $url === $exact_from) {
            return $exact_to;
        }

        if ($from_prefix !== null && $from_prefix !== '' && self::matchesPrefixSegment($url, $from_prefix)) {
            return $to_prefix !== null ? $to_prefix . substr($url, strlen($from_prefix)) : null;
        }

        return null;
    }

    /** $url is $prefix itself, or $prefix followed by a '/', '?' or '#' — never a bare character-prefix match. */
    private static function matchesPrefixSegment(string $url, string $prefix): bool
    {
        if ($url === $prefix) {
            return true;
        }

        foreach (['/', '?', '#'] as $boundary) {
            if (str_starts_with($url, $prefix . $boundary)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Turns Desk Reservations off through Modules::set_enabled() — the real
     * framework API, never a direct core_modules write — after recording
     * whatever core_modules said before (SOURCE_MODULE, old_id 0, new_id
     * -1 for "no row at all", else the previous is_enabled), so rollback
     * can put it back exactly, including removing the row entirely when
     * there was none before.
     */
    private function turnDeskReservationsOff(): array
    {
        $db = $this->core->db;

        if (!$db->begin_transaction()) {
            return ['ok' => false, 'message' => 'could not start a transaction to turn Desk Reservations off; nothing was changed'];
        }

        try {
            $existing = $db->select('SELECT is_enabled FROM core_modules WHERE module_name = :n', ['n' => 'DeskReservations'], true);
            $restore = $existing ? (int) $existing['is_enabled'] : -1;

            Modules::set_enabled($this->core, 'DeskReservations', false);

            //set_enabled() answers the state it ASKED for, not necessarily
            //the state the write actually landed in (its own INSERT is
            //unchecked) — re-read the real row rather than trust that.
            if (Modules::is_enabled($this->core, 'DeskReservations')) {
                throw new \RuntimeException('could not turn Desk Reservations off');
            }

            if (!$this->recordMap(self::SOURCE_MODULE, 0, $restore)) {
                throw new \RuntimeException('could not record Desk Reservations being turned off');
            }
        } catch (\Throwable $e) {
            $db->roll_back();

            return ['ok' => false, 'message' => $e->getMessage()];
        }

        if (!$db->commit()) {
            $db->roll_back();

            return ['ok' => false, 'message' => 'could not turn Desk Reservations off'];
        }

        return ['ok' => true];
    }

    /* =====================================================================
     * ROLLBACK, STEP BY STEP
     * ================================================================== */

    /**
     * Restores core_modules exactly (Modules::set_enabled() when there was
     * a prior row; a direct DELETE when there was none, which
     * set_enabled() cannot express), then re-reads is_enabled() to prove
     * it landed (Fix round 1, M10) rather than trusting the write — the
     * same reason turnDeskReservationsOff() re-checks its own write.
     * Modules::enabled_map() is a private static cache that only
     * set_enabled() itself refreshes; the direct DELETE path bypasses
     * that, so forgetModulesEnabledCache() clears it first (Modules.php is
     * core and read-only here, so there is no public method to ask for
     * this — reflection on its own private static is the only way in).
     */
    private function restoreModule(): array
    {
        $db = $this->core->db;

        if (!$db->begin_transaction()) {
            return ['ok' => false, 'message' => 'could not start a transaction to turn Desk Reservations back on; nothing was changed'];
        }

        try {
            $rows = $this->readChecked('SELECT new_id FROM spaces_import_map WHERE source = :s AND old_id = 0', 'turn Desk Reservations back on', ['s' => self::SOURCE_MODULE]);

            if ($rows === []) {
                $db->roll_back();

                return ['ok' => true];
            }

            $restore = (int) $rows[0]['new_id'];

            if ($restore === -1) {
                if (!$db->update('DELETE FROM core_modules WHERE module_name = :n', ['n' => 'DeskReservations'])) {
                    throw new \RuntimeException('could not remove the Desk Reservations switch row');
                }

                self::forgetModulesEnabledCache();

                if ($this->readChecked('SELECT 1 FROM core_modules WHERE module_name = :n', 'turn Desk Reservations back on', ['n' => 'DeskReservations']) !== []) {
                    throw new \RuntimeException('could not turn Desk Reservations back on');
                }
            } else {
                // Fix round 2, N6: no forgetModulesEnabledCache() call here
                // — Modules::set_enabled() already nulls its own
                // enabled_map on every write (Modules.php:1274); the
                // reflection clear is needed only for the DELETE branch
                // above, which bypasses that API entirely.
                Modules::set_enabled($this->core, 'DeskReservations', $restore === 1);

                if (Modules::is_enabled($this->core, 'DeskReservations') !== ($restore === 1)) {
                    throw new \RuntimeException('could not turn Desk Reservations back on');
                }
            }

            if (!$db->update('DELETE FROM spaces_import_map WHERE source = :s AND old_id = 0', ['s' => self::SOURCE_MODULE])) {
                throw new \RuntimeException('could not clear the module map row');
            }
        } catch (\Throwable $e) {
            $db->roll_back();

            return ['ok' => false, 'message' => $e->getMessage()];
        }

        if (!$db->commit()) {
            $db->roll_back();

            return ['ok' => false, 'message' => 'could not turn Desk Reservations back on'];
        }

        return ['ok' => true];
    }

    /**
     * Modules::enabled_map() is a private static cache, refreshed only by
     * Modules::set_enabled()'s own write (Fix round 1, M10) — this class's
     * direct DELETE FROM core_modules (restoring "no row at all", which
     * set_enabled() itself cannot express) bypasses that, so is_enabled()
     * would otherwise answer from a stale cache for the rest of the
     * request. Modules.php is core and read-only here, so there is no
     * public method to ask for this; reflection on its own private static
     * is the only way to invalidate it from outside. Best effort: a
     * failure here still leaves the re-check that follows it to catch a
     * genuinely stale answer.
     */
    private static function forgetModulesEnabledCache(): void
    {
        try {
            $prop = new \ReflectionProperty(Modules::class, 'enabled_map');
            $prop->setAccessible(true);
            $prop->setValue(null, null);
        } catch (\Throwable) {
        }
    }

    private function restorePlacementsAndQuickLinks(): array
    {
        $db = $this->core->db;
        $pages = $this->pageContext();
        [$dr_url, $sp_url, $checkout_url, $sp_rooms_url] = $this->urls($pages);
        $reverse_hidden = array_flip(self::HIDDEN_KEY_REWRITES);

        if (!$db->begin_transaction()) {
            return ['ok' => false, 'message' => 'could not start a transaction to move the dashboard widget and quick links back; nothing was changed'];
        }

        try {
            foreach ($this->readChecked('SELECT old_id, new_id FROM spaces_import_map WHERE source = :s', 'move the dashboard widget and quick links back', ['s' => self::SOURCE_PLACEMENT]) as $row) {
                if (!$db->update('UPDATE Dashboard SET widget_id = :old WHERE Dashboard_id = :id', ['old' => (int) $row['new_id'], 'id' => (int) $row['old_id']])) {
                    throw new \RuntimeException('could not move a dashboard placement back');
                }
            }
            if (!$db->update('DELETE FROM spaces_import_map WHERE source = :s', ['s' => self::SOURCE_PLACEMENT])) {
                throw new \RuntimeException('could not clear the placement map rows');
            }

            foreach ($this->readChecked('SELECT old_id FROM spaces_import_map WHERE source = :s', 'move the dashboard widget and quick links back', ['s' => self::SOURCE_QL_HIDDEN]) as $row) {
                $id = (int) $row['old_id'];
                $current_rows = $this->readChecked('SELECT link_key FROM core_quicklinks_hidden WHERE core_quicklinks_hidden_id = :id', 'move the dashboard widget and quick links back', ['id' => $id]);
                $current = $current_rows[0] ?? null;
                $old_key = $current ? ($reverse_hidden[$current['link_key']] ?? null) : null;

                if ($old_key !== null && !$db->update('UPDATE core_quicklinks_hidden SET link_key = :old WHERE core_quicklinks_hidden_id = :id', ['old' => $old_key, 'id' => $id])) {
                    throw new \RuntimeException('could not move a hidden quick link back');
                }
            }
            if (!$db->update('DELETE FROM spaces_import_map WHERE source = :s', ['s' => self::SOURCE_QL_HIDDEN])) {
                throw new \RuntimeException('could not clear the hidden quick link map rows');
            }

            foreach ([['core_quicklinks', 'core_quicklinks_id', self::SOURCE_QL_SITE], ['core_quicklinks_mine', 'core_quicklinks_mine_id', self::SOURCE_QL_MINE]] as [$table, $pk, $source]) {
                foreach ($this->readChecked('SELECT old_id FROM spaces_import_map WHERE source = :s', 'move the dashboard widget and quick links back', ['s' => $source]) as $row) {
                    $id = (int) $row['old_id'];
                    $current_rows = $this->readChecked("SELECT url_link FROM {$table} WHERE {$pk} = :id", 'move the dashboard widget and quick links back', ['id' => $id]);
                    $current = $current_rows[0] ?? null;
                    //Minor 2 (final review): $dr_url/$checkout_url pass
                    //through nullable — a page now missing means "leave
                    //this link alone," never "blank it to ''."
                    $old_url = $current
                        ? $this->rewriteUrl((string) $current['url_link'], $sp_url, $dr_url, $sp_rooms_url, $checkout_url)
                        : null;

                    if ($old_url !== null && !$db->update("UPDATE {$table} SET url_link = :old WHERE {$pk} = :id", ['old' => $old_url, 'id' => $id])) {
                        throw new \RuntimeException('could not move a stored link back');
                    }
                }
                if (!$db->update('DELETE FROM spaces_import_map WHERE source = :s', ['s' => $source])) {
                    throw new \RuntimeException('could not clear a stored-link map row');
                }
            }
        } catch (\Throwable $e) {
            $db->roll_back();

            return ['ok' => false, 'message' => $e->getMessage()];
        }

        if (!$db->commit()) {
            $db->roll_back();

            return ['ok' => false, 'message' => 'could not move the widget and quick links back'];
        }

        return ['ok' => true];
    }

    private function removeRedirects(): array
    {
        $db = $this->core->db;

        if (!$db->begin_transaction()) {
            return ['ok' => false, 'message' => 'could not start a transaction to remove the redirects; nothing was changed'];
        }

        try {
            foreach ($this->readChecked('SELECT new_id FROM spaces_import_map WHERE source = :s', 'remove the redirects', ['s' => self::SOURCE_REDIRECT]) as $row) {
                if (!$db->update('UPDATE core_redirects SET deleted = 1 WHERE core_redirects_id = :id', ['id' => (int) $row['new_id']])) {
                    throw new \RuntimeException('could not retire a redirect');
                }
            }
            if (!$db->update('DELETE FROM spaces_import_map WHERE source = :s', ['s' => self::SOURCE_REDIRECT])) {
                throw new \RuntimeException('could not clear the redirect map rows');
            }
        } catch (\Throwable $e) {
            $db->roll_back();

            return ['ok' => false, 'message' => $e->getMessage()];
        }

        if (!$db->commit()) {
            $db->roll_back();

            return ['ok' => false, 'message' => 'could not remove the redirects'];
        }

        return ['ok' => true];
    }

    /**
     * Restores $P_s's parent_id/page_order/roles from PAGE_BEFORE even on
     * a rooms-only site, where movePage() never wrote a 'page' map row at
     * all (there was no $P_dr to unpublish or repoint menu items from) —
     * Fix round 1, I2: looking the Spaces page up directly by module_id
     * whenever there is no map row, rather than only when one exists, so
     * a rooms-only Switch can still be rolled back. $P_dr's own
     * is_published is restored to exactly what it was before Switch, NULL
     * included (Fix round 1, M1), from PAGE_BEFORE's own 'dr_is_published'
     * rather than hard-coded back to 1.
     *
     * Minor 3 (final review): PAGE_BEFORE failing to decode as a JSON
     * object — corrupt, truncated, or simply not an array — used to
     * collapse to `[]` and go on to restore parent_id 0 and blank roles,
     * which opens the Spaces page to EVERYONE. A decode failure instead
     * takes the restrictive choice: the Spaces page's current parent/
     * order/roles are left exactly as they are, and the result carries a
     * 'note' naming what happened so rollback() can surface it as its own
     * step sentence.
     */
    private function restorePage(): array
    {
        $db = $this->core->db;

        if (!$db->begin_transaction()) {
            return ['ok' => false, 'message' => 'could not start a transaction to move the page back; nothing was changed'];
        }

        $note = null;

        try {
            $map_rows = $this->readChecked('SELECT old_id, new_id FROM spaces_import_map WHERE source = :s', 'move the page back', ['s' => self::SOURCE_PAGE]);
            $map = $map_rows[0] ?? null;

            $before_json = Settings::get($this->core, self::PAGE_BEFORE);
            $before = null;

            if ($before_json !== null) {
                $decoded = json_decode($before_json, true);

                if (is_array($decoded)) {
                    $before = $decoded;
                } else {
                    $note = "Spaces' saved page state could not be read, so its place and roles were left as they are.";
                }
            }

            if ($before !== null) {
                $sp_row = $map ? null : $this->spacesPageRow();
                $sp_id = $map ? (int) $map['new_id'] : ($sp_row !== null ? (int) $sp_row['core_pages_id'] : null);

                if ($sp_id !== null) {
                    if (!$db->update(
                        'UPDATE core_pages SET parent_id = :parent, page_order = :order, roles = :roles WHERE core_pages_id = :id',
                        [
                            'parent' => (int) ($before['parent_id'] ?? 0),
                            'order'  => $before['page_order'] ?? null,
                            'roles'  => (string) ($before['roles'] ?? ''),
                            'id'     => $sp_id,
                        ]
                    )) {
                        throw new \RuntimeException("could not move the Spaces page back");
                    }
                }
            }

            if ($map) {
                $dr_id = (int) $map['old_id'];
                // array_key_exists, never ?? (Fix round 1, M1): ?? cannot
                // tell "recorded as NULL on purpose" from "never recorded
                // at all" — both read as null through it — and a NULL
                // is_published must come back as NULL, not silently
                // become 1. is_array() guards against $before itself being
                // null (Fix round 2, N3) — PAGE_BEFORE unset while a 'page'
                // map row somehow still exists — which array_key_exists()
                // cannot be handed directly.
                $restore_published = (is_array($before) && array_key_exists('dr_is_published', $before)) ? $before['dr_is_published'] : 1;

                if (!$db->update('UPDATE core_pages SET is_published = :pub WHERE core_pages_id = :id', ['pub' => $restore_published, 'id' => $dr_id])) {
                    throw new \RuntimeException('could not republish Desk Reservations');
                }

                foreach ($this->readChecked('SELECT old_id, new_id FROM spaces_import_map WHERE source = :s', 'move the page back', ['s' => self::SOURCE_NAV]) as $row) {
                    if (!$db->update('UPDATE core_nav_items SET core_pages_id = :p WHERE core_nav_items_id = :id', ['p' => (int) $row['new_id'], 'id' => (int) $row['old_id']])) {
                        throw new \RuntimeException('could not repoint a menu item back');
                    }
                }
                if (!$db->update('DELETE FROM spaces_import_map WHERE source = :s', ['s' => self::SOURCE_NAV])) {
                    throw new \RuntimeException('could not clear the menu map rows');
                }

                foreach ($this->readChecked('SELECT old_id FROM spaces_import_map WHERE source = :s', 'move the page back', ['s' => self::SOURCE_NAV_OFF]) as $row) {
                    if (!$db->update('UPDATE core_nav_items SET is_active = 1 WHERE core_nav_items_id = :id', ['id' => (int) $row['old_id']])) {
                        throw new \RuntimeException('could not reactivate a menu item');
                    }
                }
                if (!$db->update('DELETE FROM spaces_import_map WHERE source = :s', ['s' => self::SOURCE_NAV_OFF])) {
                    throw new \RuntimeException('could not clear the retired-menu map rows');
                }

                if (!$db->update('DELETE FROM spaces_import_map WHERE source = :s', ['s' => self::SOURCE_PAGE])) {
                    throw new \RuntimeException('could not clear the page map row');
                }
            }

            Settings::set($this->core, self::PAGE_BEFORE, null);
        } catch (\Throwable $e) {
            $db->roll_back();

            return ['ok' => false, 'message' => $e->getMessage()];
        }

        if (!$db->commit()) {
            $db->roll_back();

            return ['ok' => false, 'message' => 'could not move the page back'];
        }

        return $note !== null ? ['ok' => true, 'note' => $note] : ['ok' => true];
    }

    private function revokeSwitchRoleGrants(): array
    {
        $db = $this->core->db;

        if (!$db->begin_transaction()) {
            return ['ok' => false, 'message' => 'could not start a transaction to take back the Spaces User role; nothing was changed'];
        }

        try {
            foreach ($this->readChecked('SELECT old_id FROM spaces_import_map WHERE source = :s', 'take back the Spaces User role', ['s' => self::SOURCE_ROLE_GRANT_SWITCH]) as $row) {
                if (!$db->update('DELETE FROM user_roles_lu WHERE urlu_id = :id', ['id' => (int) $row['old_id']])) {
                    throw new \RuntimeException('could not take back a Spaces User grant');
                }
            }
            if (!$db->update('DELETE FROM spaces_import_map WHERE source = :s', ['s' => self::SOURCE_ROLE_GRANT_SWITCH])) {
                throw new \RuntimeException('could not clear the role grant map rows');
            }
        } catch (\Throwable $e) {
            $db->roll_back();

            return ['ok' => false, 'message' => $e->getMessage()];
        }

        if (!$db->commit()) {
            $db->roll_back();

            return ['ok' => false, 'message' => 'could not take back the Spaces User role'];
        }

        return ['ok' => true];
    }

    /** Every room booking's own action sentence: Checkout never heard about it, either because Spaces made it or because Spaces moved it since. */
    private const ACTION_MAKE_AGAIN = 'Make again in Checkout';

    /** A meeting's (or a date's) old Checkout hold that nothing will ever release now the meeting is gone. */
    private const ACTION_RELEASE = 'Release in Checkout: no longer needed';

    /**
     * Two kinds of things Checkout does not know about, follow-ups to Task
     * 15's own worked example:
     *
     * - Bookings made in Spaces since the switch with no map row (made
     *   there directly, never in Desk Reservations or Checkout), a
     *   meeting whose spaces_booking_id has no asset_checkout_id at all
     *   (booked in Spaces through Meetings after the switch), AND a
     *   meeting (or series date) whose spaces_booking_id no longer matches
     *   Importer::mapped('room_booking', asset_checkout_id) for its own
     *   asset_checkout_id — moved or re-booked in Spaces while it was
     *   live, so the Checkout booking that already exists is now a stale
     *   hold at the OLD time. All of these need Checkout given the real,
     *   current booking — ACTION_MAKE_AGAIN.
     * - A meeting (or series date) deleted or cancelled since the switch
     *   that still carries an asset_checkout_id: post-switch, Cancel/Undo
     *   release the room through Spaces (spaces_booking_id), never through
     *   Checkout any more — Checkout-era columns are never cleared (root
     *   CLAUDE.md, "The room columns follow the room source") — so the
     *   booking it made back when Checkout was live sits there forever
     *   with nobody to release it. ACTION_RELEASE.
     *
     * Counts only LIVE bookings (deleted = 0, status booked or pending —
     * Fix round 1, I3) for the "make again" checks: a canceled one was
     * never going to need remaking anywhere. The rows themselves (not just
     * the counts) come back too, each carrying its own 'action' sentence,
     * so the screen can list exactly what to do with each, by hand, in
     * Desk Reservations or Checkout.
     *
     * @return array{desk:int, room:int, meetings:int, orphaned:int, rows: list<array{kind:string, action:string, person:string, space:string, starts_at:string, ends_at:string}>}
     */
    private function madeSince(string $switched_at): array
    {
        $now = $this->dbNow();
        $db = $this->core->db;

        $desk_rows = $db->select(
            "SELECT b.user_id, b.users_external_id, b.starts_at, b.ends_at, s.name AS space_name, s.room_number, s.desk_number
               FROM spaces_bookings b JOIN spaces s ON s.spaces_id = b.spaces_id
              WHERE s.kind = 'desk' AND b.date_added >= :at AND b.deleted = 0 AND b.status IN ('booked', 'pending')
                AND NOT EXISTS (SELECT 1 FROM spaces_import_map m WHERE m.source = 'desk_booking' AND m.new_id = b.spaces_bookings_id)",
            ['at' => $switched_at]
        ) ?: [];

        $room_rows = $db->select(
            "SELECT b.user_id, b.users_external_id, b.starts_at, b.ends_at, s.name AS space_name
               FROM spaces_bookings b JOIN spaces s ON s.spaces_id = b.spaces_id
              WHERE s.kind = 'room' AND b.date_added >= :at AND b.deleted = 0 AND b.status IN ('booked', 'pending')
                AND NOT EXISTS (SELECT 1 FROM spaces_import_map m WHERE m.source = 'room_booking' AND m.new_id = b.spaces_bookings_id)",
            ['at' => $switched_at]
        ) ?: [];

        $meeting_rows = [];
        $orphan_rows  = [];

        foreach (['meetings' => 'meetings_id', 'meeting_occurrences' => 'meeting_occurrences_id'] as $table => $pk) {
            if (!$db->table_exists($table) || !$db->column_exists($table, 'spaces_booking_id')) {
                continue;
            }

            $is_occurrences = $table === 'meeting_occurrences';
            $join           = $is_occurrences ? 'JOIN meetings m ON m.meetings_id = o.meetings_id' : '';
            $alias          = $is_occurrences ? 'o' : 'me';
            $title_col      = $is_occurrences ? 'm.title' : 'me.title';
            $organizer_col  = $is_occurrences ? 'm.organizer_user_id' : 'me.organizer_user_id';
            $live_clause    = $is_occurrences ? "{$alias}.deleted = 0 AND {$alias}.state <> 'cancelled'" : "{$alias}.deleted = 0 AND {$alias}.status <> 'cancelled'";
            $gone_clause    = $is_occurrences ? "({$alias}.deleted = 1 OR {$alias}.state = 'cancelled')" : "({$alias}.deleted = 1 OR {$alias}.status = 'cancelled')";

            foreach ($db->select(
                "SELECT {$alias}.{$pk} AS id, {$alias}.asset_checkout_id, {$alias}.spaces_booking_id,
                        b.user_id, b.users_external_id, {$alias}.starts_at, {$alias}.ends_at, s.name AS space_name
                   FROM {$table} {$alias}
                   {$join}
                   JOIN spaces_bookings b ON b.spaces_bookings_id = {$alias}.spaces_booking_id
                   JOIN spaces s ON s.spaces_id = b.spaces_id
                  WHERE {$alias}.spaces_booking_id IS NOT NULL AND {$live_clause}
                    AND b.deleted = 0 AND b.status IN ('booked', 'pending')"
            ) ?: [] as $row) {
                $checkout_id = $row['asset_checkout_id'] !== null ? (int) $row['asset_checkout_id'] : null;

                // No Checkout booking at all (booked fresh in Spaces), OR
                // one that no longer matches this row's current Spaces
                // booking (moved/re-booked while Spaces was live) — either
                // way Checkout's own copy is wrong or missing.
                if ($checkout_id === null
                    || $this->importer->mapped('room_booking', $checkout_id) !== (int) $row['spaces_booking_id']
                ) {
                    $meeting_rows[] = $row;
                }
            }

            //Orphaned means the Checkout booking is still holding the room,
            //from now on: Meetings releases it when it cancels a meeting, so
            //a meeting cancelled before the switch (or after, while Checkout
            //still ran its rooms) has nothing left to release and is not
            //listed. No Checkout table, no hold to release.
            if (!$db->table_exists('asset_checkout')) {
                continue;
            }
            foreach ($db->select(
                "SELECT {$alias}.{$pk} AS id, {$organizer_col} AS organizer_user_id, {$title_col} AS title,
                        {$alias}.asset_checkout_id, {$alias}.starts_at, {$alias}.ends_at
                   FROM {$table} {$alias}
                   {$join}
                   JOIN asset_checkout ac ON ac.asset_checkout_id = {$alias}.asset_checkout_id
                  WHERE {$alias}.asset_checkout_id IS NOT NULL AND {$gone_clause}
                    AND ac.deleted = 0 AND ac.to_date >= :now",
                ['now' => $now]
            ) ?: [] as $row) {
                $orphan_rows[] = $row;
            }
        }

        $rows = [];
        foreach ([['desk', 'desk', $desk_rows], ['room', 'room', $room_rows], ['meeting room', 'room', $meeting_rows]] as [$label, $space_kind, $set]) {
            foreach ($set as $r) {
                $rows[] = [
                    'kind'      => $label,
                    'action'    => self::ACTION_MAKE_AGAIN,
                    'person'    => $this->personName($r['user_id'] !== null ? (int) $r['user_id'] : null, $r['users_external_id'] !== null ? (int) $r['users_external_id'] : null),
                    'space'     => Inventory::label([
                        'kind'        => $space_kind,
                        'name'        => $r['space_name'] ?? '',
                        'room_number' => $r['room_number'] ?? '',
                        'desk_number' => $r['desk_number'] ?? '',
                    ]),
                    'starts_at' => self::chicagoDateTime((string) $r['starts_at']),
                    'ends_at'   => self::chicagoDateTime((string) $r['ends_at']),
                ];
            }
        }

        foreach ($orphan_rows as $r) {
            $rows[] = [
                'kind'      => 'meeting room',
                'action'    => self::ACTION_RELEASE,
                'person'    => $this->personName($r['organizer_user_id'] !== null ? (int) $r['organizer_user_id'] : null, null),
                'space'     => (string) ($r['title'] ?? ''),
                'starts_at' => self::chicagoDateTime((string) $r['starts_at']),
                'ends_at'   => self::chicagoDateTime((string) $r['ends_at']),
            ];
        }

        return [
            'desk'     => count($desk_rows),
            'room'     => count($room_rows),
            'meetings' => count($meeting_rows),
            'orphaned' => count($orphan_rows),
            'rows'     => $rows,
        ];
    }

    /** A person's display name: staff by user id, or a guest by external id; "someone" when neither finds anyone. */
    private function personName(?int $user_id, ?int $users_external_id): string
    {
        if ($users_external_id) {
            $row = $this->core->db->select('SELECT username FROM users_external WHERE users_external_id = :id', ['id' => $users_external_id], true);
            $name = trim((string) ($row['username'] ?? ''));
        } else {
            $row = $user_id ? $this->core->db->select('SELECT user_first, user_last FROM users WHERE user_id = :id', ['id' => $user_id], true) : null;
            $name = trim((string) ($row['user_first'] ?? '') . ' ' . (string) ($row['user_last'] ?? ''));
        }

        return $name !== '' ? $name : 'someone';
    }

    /**
     * Chicago style (root CLAUDE.md, "Comms uses Chicago style"): "Dec. 4,
     * 2026, 9:30 a.m.", no ":00" on the hour ("4 p.m.", not "4:00 p.m."),
     * a.m./p.m. lower case with periods. '' for an unreadable value.
     */
    private static function chicagoDateTime(string $datetime): string
    {
        $ts = strtotime($datetime);
        if ($ts === false) {
            return '';
        }

        $months = [
            1 => 'Jan.', 2 => 'Feb.', 3 => 'Mar.', 4 => 'Apr.', 5 => 'May', 6 => 'June',
            7 => 'July', 8 => 'Aug.', 9 => 'Sept.', 10 => 'Oct.', 11 => 'Nov.', 12 => 'Dec.',
        ];

        $date = $months[(int) date('n', $ts)] . ' ' . date('j, Y', $ts);
        $time = date('i', $ts) === '00' ? date('g', $ts) : date('g:i', $ts);
        $time .= ' ' . (date('a', $ts) === 'am' ? 'a.m.' : 'p.m.');

        return $date . ', ' . $time;
    }

    /**
     * Any Switchover-sourced map row at all — a switch() that stopped
     * before its last step still left some of these — OR PAGE_BEFORE still
     * set (Fix round 2, N1): a rooms-only site with no Checkout page and
     * nobody to grant Spaces User to can fail on a step AFTER the page
     * move (redirects, the widget/quick links) having written no map row
     * at all for that move — movePage()'s rooms-only branch
     * (no $P_dr) never calls recordMap(), since there is nothing to
     * unpublish or repoint menu items from — yet it still wrote PAGE_BEFORE
     * and changed the page's own roles, which a rollback must still be
     * able to undo.
     */
    private function hasAnythingToRollBack(): bool
    {
        if (Settings::get($this->core, self::PAGE_BEFORE) !== null) {
            return true;
        }

        $db = $this->core->db;

        foreach ([
            self::SOURCE_MODULE, self::SOURCE_PLACEMENT, self::SOURCE_QL_HIDDEN, self::SOURCE_QL_SITE,
            self::SOURCE_QL_MINE, self::SOURCE_REDIRECT, self::SOURCE_PAGE, self::SOURCE_ROLE_GRANT_SWITCH,
        ] as $source) {
            if ($db->select('SELECT 1 FROM spaces_import_map WHERE source = :s', ['s' => $source], true)) {
                return true;
            }
        }

        return false;
    }

    /* =====================================================================
     * SMALL HELPERS
     * ================================================================== */

    private function actorIsSiteAdmin(int $actor): bool
    {
        if ($actor <= 0) {
            return false;
        }

        $roles = $this->core->db->select('SELECT user_roles_id FROM user_roles_lu WHERE user_id = :u', ['u' => $actor]) ?: [];
        $ids = array_map(static fn (array $r): int => (int) $r['user_roles_id'], $roles);

        return Authentication::is_allowed($ids, [1, 2]);
    }

    /** Scoped to this request's own site (Fix round 1, M6) — a page lookup with no site filter could cross a satellite site's own pages. */
    private function spacesPageRow(): ?array
    {
        return $this->core->db->select(
            "SELECT * FROM core_pages WHERE module_id = 'Spaces' AND deleted = 0 AND core_sites_id = :site ORDER BY core_pages_id LIMIT 1",
            ['site' => (int) ($this->core->site['core_sites_id'] ?? 0)],
            true
        ) ?: null;
    }

    /** Scoped to this request's own site (Fix round 1, M6). */
    private function deskReservationsPageRow(): ?array
    {
        return $this->core->db->select(
            "SELECT * FROM core_pages WHERE module_id = 'DeskReservations' AND deleted = 0 AND core_sites_id = :site ORDER BY core_pages_id LIMIT 1",
            ['site' => (int) ($this->core->site['core_sites_id'] ?? 0)],
            true
        ) ?: null;
    }

    /** Scoped to this request's own site (Fix round 1, M6). */
    private function checkoutPageRow(): ?array
    {
        return $this->core->db->select(
            "SELECT * FROM core_pages WHERE module_id = 'Checkout' AND deleted = 0 AND core_sites_id = :site ORDER BY core_pages_id LIMIT 1",
            ['site' => (int) ($this->core->site['core_sites_id'] ?? 0)],
            true
        ) ?: null;
    }

    /** The Dashboard_widgets row for $module's own widget('widget' method), by Modules::module_from_class() — never a fragile LIKE on use_class. */
    private function widgetRow(string $module): ?array
    {
        foreach ($this->core->db->select("SELECT * FROM Dashboard_widgets WHERE deleted = 0 AND use_method = 'widget'") ?: [] as $row) {
            if (Modules::module_from_class((string) ($row['use_class'] ?? '')) === $module) {
                return $row;
            }
        }

        return null;
    }

    /** @return array{0: ?string, 1: string, 2: ?string, 3: string} dr_url, sp_url, checkout_room_url, sp_rooms_url */
    private function urls(array $pages): array
    {
        $sp_url = rtrim((string) ($pages['sp']['page_url'] ?? ''), '/');
        $dr_url = $pages['dr'] !== null ? rtrim((string) $pages['dr']['page_url'], '/') : null;
        $checkout_url = $pages['checkout'] !== null ? rtrim((string) $pages['checkout']['page_url'], '/') . '/m~/room/reservation/addnew' : null;

        return [$dr_url, $sp_url, $checkout_url, $sp_url . '/m~/rooms'];
    }

    private function recordMap(string $source, int $old_id, int $new_id): bool
    {
        return (bool) $this->core->db->insert(
            'INSERT INTO spaces_import_map (source, old_id, new_id, imported_at, adopted) VALUES (:source, :old_id, :new_id, :at, 0)',
            ['source' => $source, 'old_id' => $old_id, 'new_id' => $new_id, 'at' => date('Y-m-d H:i:s')]
        );
    }

    /**
     * $dr_roles_csv's own role ids, UNION the three [Spaces] role ids
     * (Fix round 1, I5, decided) — stable order: $dr_roles_csv's own ids
     * first, in the order they were already in (so 1/2 stay exactly where
     * a Desk Reservations page already had them), then any of the three
     * Spaces role ids not already present, in config.php's own declared
     * order (Admin, Approver, User). A rooms-only site (no $P_dr) calls
     * this with '3' in place of a page's own roles, so the result keeps
     * today's "open to everyone" behavior while also naming the Spaces
     * role ids explicitly, for anything that checks a role id rather than
     * relying on '3' meaning "anyone signed in".
     */
    private function unionRoles(string $dr_roles_csv): string
    {
        $union = array_values(array_unique(array_filter(
            array_map('trim', explode(',', $dr_roles_csv)),
            static fn (string $v): bool => $v !== ''
        )));

        foreach ([Spaces::ROLE_ADMIN, Spaces::ROLE_APPROVER, Spaces::ROLE_USER] as $role_name) {
            $id = $this->importer->roleId($role_name, 'Spaces');
            if ($id > 0 && !in_array((string) $id, $union, true)) {
                $union[] = (string) $id;
            }
        }

        return implode(',', $union);
    }

    /**
     * The database's own clock (Fix round 1, M7): SELECT CURRENT_TIMESTAMP
     * reads back in 'Y-m-d H:i:s' on both MySQL and SQLite, so SWITCHED_AT
     * is stamped by the same clock date_added already is, never PHP's own
     * (which could disagree with the database's, however slightly).
     * Falls back to PHP's own date() only if the database cannot even
     * answer SELECT CURRENT_TIMESTAMP — never leaves SWITCHED_AT unset for
     * that.
     */
    private function dbNow(): string
    {
        $row = $this->core->db->select('SELECT CURRENT_TIMESTAMP AS now', [], true);

        return (string) ($row['now'] ?? date('Y-m-d H:i:s'));
    }

    /**
     * A select that cannot fail quietly (Fix round 1, M8/M11):
     * DB::select() answers [] on a genuine statement error the same way it
     * does for "no rows" — the error itself only ever lands in
     * $db->error_array, never thrown — so a rollback step reading
     * spaces_import_map through a bare $db->select(...) ?: [] cannot tell
     * a truly empty result from a failed read, and would otherwise go on
     * to delete that source's map rows having restored nothing from them.
     * Mirrors Conference\TrackPicks::read_checked(). $step names what this
     * read is for (Fix round 2, N4), in the same words as that step's own
     * begin_transaction() failure message, so a genuinely failed read
     * reports exactly which step it stopped rather than a generic "a row
     * this step needed".
     *
     * @return list<array<string,mixed>>
     */
    private function readChecked(string $sql, string $step, array $bind = []): array
    {
        $db = $this->core->db;
        $before = $db->error_array;
        $db->error_array = null;

        try {
            $rows = $db->select($sql, $bind);
            $failed = !empty($db->error_array);
        } finally {
            $now = $db->error_array;
            $db->error_array = $before === null && $now === null ? null : array_replace($before ?? [], $now ?? []);
        }

        if ($failed) {
            throw new \RuntimeException("could not read a row needed to {$step}");
        }

        return is_array($rows) ? $rows : [];
    }

    /** @return array{ok:false, steps: list<string>, message: string} */
    private function stepFailed(array $steps, string $message, ?array $made_since = null): array
    {
        $out = ['ok' => false, 'steps' => $steps, 'message' => $message];
        if ($made_since !== null) {
            $out['made_since'] = $made_since;
        }

        return $out;
    }

    private static function noun(int $n, string $singular, string $plural): string
    {
        return number_format($n) . ' ' . ($n === 1 ? $singular : $plural);
    }
}
