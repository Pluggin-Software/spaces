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
 *
 * `rollback()` undoes steps 6 down to 1 in reverse, reading the same map
 * rows switch() wrote: Desk Reservations back on, the page and its menu
 * items put back, the redirects retired (deleted = 1, never removed),
 * dashboard placements and quick links put back, and the [Spaces] User
 * grants made at Switch revoked. It does NOT touch the importer's own rows
 * (desks, rooms, bookings, holidays, off-site days) or the Admin/Approver
 * grants Importer::run() made — those stay, so a later Switch only brings
 * in what is new rather than starting over, and nobody who was already a
 * Desk Reservations admin loses their Spaces role by rolling back someone
 * else's premature Switch.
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

        return $blockers;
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
        // importer's own run(), which grants only Admin/Approver.
        $import_result = $this->importer->run($this->importer->default_room_type(), $this->importer->default_room_calendar());
        $new_bookings = (int) ($import_result['added']['desk_booking'] ?? 0) + (int) ($import_result['added']['room_booking'] ?? 0);
        $steps[] = 'Brought in ' . self::noun($new_bookings, 'booking', 'bookings') . ' made since the last run.';

        $granted = $this->grantSpacesUser();
        $steps[] = 'Gave ' . self::noun($granted, 'person', 'people') . ' the Spaces User role.';

        // Step 2: Meetings' room bookings, through the map only.
        $meetings = $this->rewriteMeetings();
        if (!$meetings['ok']) {
            return $this->stepFailed($steps, $meetings['message'] ?? 'could not move meeting room bookings to Spaces');
        }
        if ($meetings['applicable']) {
            $steps[] = 'Moved ' . self::noun($meetings['moved'], 'meeting room booking', 'meeting room bookings') . ' to Spaces.';
            if ($meetings['unmatched'] > 0) {
                $steps[] = self::noun($meetings['unmatched'], 'meeting room booking', 'meeting room bookings')
                    . ' had no match and ' . ($meetings['unmatched'] === 1 ? 'keeps' : 'keep') . ' their Checkout booking.';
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

        // Step 7: done.
        if (!Settings::set($this->core, self::SWITCHED_AT, date('Y-m-d H:i:s'))) {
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
     * @return array{ok:bool, steps: list<string>, made_since: array{desk:int, room:int, meetings:int}, message?:string}
     */
    public function rollback(int $actor): array
    {
        $empty_made_since = ['desk' => 0, 'room' => 0, 'meetings' => 0];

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

    private function grantSpacesUser(): int
    {
        $role_id = $this->importer->roleId(Spaces::ROLE_USER, 'Spaces');
        if ($role_id <= 0) {
            return 0;
        }

        $problems = [];
        $granted = 0;
        foreach ($this->importer->user_grantees() as $user_id) {
            $granted += $this->importer->grantOne($user_id, $role_id, $problems, self::SOURCE_ROLE_GRANT_SWITCH);
        }

        return $granted;
    }

    /**
     * meetings/meeting_occurrences rows rewritten through the map only
     * (Importer::mapped() ignores new_id <= 0): asset_checkout_id ->
     * spaces_booking_id, room_assets_id -> room_spaces_id, independently of
     * each other — a row whose booking has no match still gets its new
     * room id, and keeps its old asset_checkout_id either way.
     */
    private function rewriteMeetings(): array
    {
        $db = $this->core->db;

        if (!$db->table_exists('meetings')
            || !$db->column_exists('meetings', 'spaces_booking_id')
            || !$db->column_exists('meetings', 'room_spaces_id')) {
            return ['ok' => true, 'applicable' => false, 'moved' => 0, 'unmatched' => 0];
        }

        if (!$db->begin_transaction()) {
            return ['ok' => false, 'message' => 'the import could not start a transaction; nothing was changed'];
        }

        $moved = 0;
        $unmatched = 0;

        try {
            foreach (['meetings' => 'meetings_id', 'meeting_occurrences' => 'meeting_occurrences_id'] as $table => $pk) {
                foreach ($db->select(
                    "SELECT {$pk} AS id, asset_checkout_id FROM {$table}
                      WHERE asset_checkout_id IS NOT NULL AND spaces_booking_id IS NULL"
                ) ?: [] as $row) {
                    $new_booking = $this->importer->mapped('room_booking', (int) $row['asset_checkout_id']);

                    if ($new_booking === null) {
                        $unmatched++;

                        continue;
                    }

                    if (!$db->update(
                        "UPDATE {$table} SET spaces_booking_id = :booking WHERE {$pk} = :id",
                        ['booking' => $new_booking, 'id' => (int) $row['id']]
                    )) {
                        throw new \RuntimeException("could not move a {$table} row's room booking");
                    }

                    $moved++;
                }

                foreach ($db->select(
                    "SELECT {$pk} AS id, room_assets_id FROM {$table}
                      WHERE room_assets_id IS NOT NULL AND room_spaces_id IS NULL"
                ) ?: [] as $row) {
                    $new_room = $this->importer->mapped('room', (int) $row['room_assets_id']);

                    if ($new_room === null) {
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

        return ['ok' => true, 'applicable' => true, 'moved' => $moved, 'unmatched' => $unmatched];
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
     * Saves $P_s's own parent_id/page_order/roles to PAGE_BEFORE, gives it
     * $P_dr's, unpublishes $P_dr, repoints person-made menu items at $P_s
     * (map 'nav') and retires Desk Reservations' own synced ones (map
     * 'nav_off'). With no $P_dr (a rooms-only site), $P_s just opens to
     * everyone (roles '3').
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
            return ['ok' => false, 'message' => 'the import could not start a transaction; nothing was changed'];
        }

        try {
            $before = json_encode([
                'parent_id'  => (int) $sp['parent_id'],
                'page_order' => $sp['page_order'] !== null ? (int) $sp['page_order'] : null,
                'roles'      => (string) ($sp['roles'] ?? ''),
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
                        'roles'  => $dr['roles'],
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
                if (!$db->update("UPDATE core_pages SET roles = '3' WHERE core_pages_id = :id", ['id' => (int) $sp['core_pages_id']])) {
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

        $site_id = (int) ($this->core->site['core_sites_id'] ?? 0);
        $sp_url = rtrim((string) $sp['page_url'], '/');
        $count = 0;

        if (!$db->begin_transaction()) {
            return ['ok' => false, 'message' => 'the import could not start a transaction; nothing was changed'];
        }

        try {
            if ($pages['dr'] !== null) {
                $dr = $pages['dr'];
                $dr_url = rtrim((string) $dr['page_url'], '/');

                $id = (int) $db->insert_form([
                    'core_sites_id' => $site_id,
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
                    'core_sites_id' => $site_id,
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
            return ['ok' => false, 'message' => 'the import could not start a transaction; nothing was changed'];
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

    /** Checkout's own room address, matched exactly, before falling back to the Desk Reservations prefix. */
    private function rewriteUrl(string $url, ?string $from_prefix, string $to_prefix, ?string $exact_from, string $exact_to): ?string
    {
        if ($exact_from !== null && $url === $exact_from) {
            return $exact_to;
        }

        if ($from_prefix !== null && $from_prefix !== '' && str_starts_with($url, $from_prefix)) {
            return $to_prefix . substr($url, strlen($from_prefix));
        }

        return null;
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
            return ['ok' => false, 'message' => 'the import could not start a transaction; nothing was changed'];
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

    private function restoreModule(): array
    {
        $db = $this->core->db;

        $row = $db->select('SELECT new_id FROM spaces_import_map WHERE source = :s AND old_id = 0', ['s' => self::SOURCE_MODULE], true);
        if (!$row) {
            return ['ok' => true];
        }

        $restore = (int) $row['new_id'];

        if (!$db->begin_transaction()) {
            return ['ok' => false, 'message' => 'could not start a transaction; nothing was changed'];
        }

        try {
            if ($restore === -1) {
                if (!$db->update('DELETE FROM core_modules WHERE module_name = :n', ['n' => 'DeskReservations'])) {
                    throw new \RuntimeException('could not remove the Desk Reservations switch row');
                }
            } else {
                Modules::set_enabled($this->core, 'DeskReservations', $restore === 1);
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

    private function restorePlacementsAndQuickLinks(): array
    {
        $db = $this->core->db;
        $pages = $this->pageContext();
        [$dr_url, $sp_url, $checkout_url, $sp_rooms_url] = $this->urls($pages);
        $reverse_hidden = array_flip(self::HIDDEN_KEY_REWRITES);

        if (!$db->begin_transaction()) {
            return ['ok' => false, 'message' => 'could not start a transaction; nothing was changed'];
        }

        try {
            foreach ($db->select('SELECT old_id, new_id FROM spaces_import_map WHERE source = :s', ['s' => self::SOURCE_PLACEMENT]) ?: [] as $row) {
                if (!$db->update('UPDATE Dashboard SET widget_id = :old WHERE Dashboard_id = :id', ['old' => (int) $row['new_id'], 'id' => (int) $row['old_id']])) {
                    throw new \RuntimeException('could not move a dashboard placement back');
                }
            }
            if (!$db->update('DELETE FROM spaces_import_map WHERE source = :s', ['s' => self::SOURCE_PLACEMENT])) {
                throw new \RuntimeException('could not clear the placement map rows');
            }

            foreach ($db->select('SELECT old_id FROM spaces_import_map WHERE source = :s', ['s' => self::SOURCE_QL_HIDDEN]) ?: [] as $row) {
                $id = (int) $row['old_id'];
                $current = $db->select('SELECT link_key FROM core_quicklinks_hidden WHERE core_quicklinks_hidden_id = :id', ['id' => $id], true);
                $old_key = $current ? ($reverse_hidden[$current['link_key']] ?? null) : null;

                if ($old_key !== null && !$db->update('UPDATE core_quicklinks_hidden SET link_key = :old WHERE core_quicklinks_hidden_id = :id', ['old' => $old_key, 'id' => $id])) {
                    throw new \RuntimeException('could not move a hidden quick link back');
                }
            }
            if (!$db->update('DELETE FROM spaces_import_map WHERE source = :s', ['s' => self::SOURCE_QL_HIDDEN])) {
                throw new \RuntimeException('could not clear the hidden quick link map rows');
            }

            foreach ([['core_quicklinks', 'core_quicklinks_id', self::SOURCE_QL_SITE], ['core_quicklinks_mine', 'core_quicklinks_mine_id', self::SOURCE_QL_MINE]] as [$table, $pk, $source]) {
                foreach ($db->select('SELECT old_id FROM spaces_import_map WHERE source = :s', ['s' => $source]) ?: [] as $row) {
                    $id = (int) $row['old_id'];
                    $current = $db->select("SELECT url_link FROM {$table} WHERE {$pk} = :id", ['id' => $id], true);
                    $old_url = $current
                        ? $this->rewriteUrl((string) $current['url_link'], $sp_url, (string) $dr_url, $sp_rooms_url, (string) $checkout_url)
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
            return ['ok' => false, 'message' => 'could not start a transaction; nothing was changed'];
        }

        try {
            foreach ($db->select('SELECT new_id FROM spaces_import_map WHERE source = :s', ['s' => self::SOURCE_REDIRECT]) ?: [] as $row) {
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

    private function restorePage(): array
    {
        $db = $this->core->db;

        $map = $db->select('SELECT old_id, new_id FROM spaces_import_map WHERE source = :s', ['s' => self::SOURCE_PAGE], true);

        if (!$db->begin_transaction()) {
            return ['ok' => false, 'message' => 'could not start a transaction; nothing was changed'];
        }

        try {
            $sp_id = $map ? (int) $map['new_id'] : null;
            $before_json = Settings::get($this->core, self::PAGE_BEFORE);

            if ($sp_id !== null && $before_json !== null) {
                $before = json_decode($before_json, true) ?: [];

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

            if ($map) {
                $dr_id = (int) $map['old_id'];

                if (!$db->update('UPDATE core_pages SET is_published = 1 WHERE core_pages_id = :id', ['id' => $dr_id])) {
                    throw new \RuntimeException('could not republish Desk Reservations');
                }

                foreach ($db->select('SELECT old_id, new_id FROM spaces_import_map WHERE source = :s', ['s' => self::SOURCE_NAV]) ?: [] as $row) {
                    if (!$db->update('UPDATE core_nav_items SET core_pages_id = :p WHERE core_nav_items_id = :id', ['p' => (int) $row['new_id'], 'id' => (int) $row['old_id']])) {
                        throw new \RuntimeException('could not repoint a menu item back');
                    }
                }
                if (!$db->update('DELETE FROM spaces_import_map WHERE source = :s', ['s' => self::SOURCE_NAV])) {
                    throw new \RuntimeException('could not clear the menu map rows');
                }

                foreach ($db->select('SELECT old_id FROM spaces_import_map WHERE source = :s', ['s' => self::SOURCE_NAV_OFF]) ?: [] as $row) {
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

        return ['ok' => true];
    }

    private function revokeSwitchRoleGrants(): array
    {
        $db = $this->core->db;

        if (!$db->begin_transaction()) {
            return ['ok' => false, 'message' => 'could not start a transaction; nothing was changed'];
        }

        try {
            foreach ($db->select('SELECT old_id FROM spaces_import_map WHERE source = :s', ['s' => self::SOURCE_ROLE_GRANT_SWITCH]) ?: [] as $row) {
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

    /**
     * Bookings made in Spaces since the switch with no map row — so they
     * were made there directly, never in Desk Reservations or Checkout —
     * plus meetings whose new spaces_booking_id has no asset_checkout_id at
     * all (made in Spaces through Meetings after the switch).
     *
     * @return array{desk:int, room:int, meetings:int}
     */
    private function madeSince(string $switched_at): array
    {
        $db = $this->core->db;

        $desk = $db->select(
            "SELECT COUNT(*) AS n FROM spaces_bookings b JOIN spaces s ON s.spaces_id = b.spaces_id
              WHERE s.kind = 'desk' AND b.date_added >= :at
                AND NOT EXISTS (SELECT 1 FROM spaces_import_map m WHERE m.source = 'desk_booking' AND m.new_id = b.spaces_bookings_id)",
            ['at' => $switched_at],
            true
        );

        $room = $db->select(
            "SELECT COUNT(*) AS n FROM spaces_bookings b JOIN spaces s ON s.spaces_id = b.spaces_id
              WHERE s.kind = 'room' AND b.date_added >= :at
                AND NOT EXISTS (SELECT 1 FROM spaces_import_map m WHERE m.source = 'room_booking' AND m.new_id = b.spaces_bookings_id)",
            ['at' => $switched_at],
            true
        );

        $meetings = 0;
        if ($db->table_exists('meetings') && $db->column_exists('meetings', 'spaces_booking_id')) {
            $row = $db->select(
                'SELECT COUNT(*) AS n FROM meetings WHERE spaces_booking_id IS NOT NULL AND asset_checkout_id IS NULL',
                [],
                true
            );
            $meetings = (int) ($row['n'] ?? 0);
        }

        return [
            'desk'     => (int) ($desk['n'] ?? 0),
            'room'     => (int) ($room['n'] ?? 0),
            'meetings' => $meetings,
        ];
    }

    /** Any Switchover-sourced map row at all — a switch() that stopped before its last step still left some of these. */
    private function hasAnythingToRollBack(): bool
    {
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

    private function spacesPageRow(): ?array
    {
        return $this->core->db->select(
            "SELECT * FROM core_pages WHERE module_id = 'Spaces' AND deleted = 0 ORDER BY core_pages_id LIMIT 1",
            [],
            true
        ) ?: null;
    }

    private function deskReservationsPageRow(): ?array
    {
        return $this->core->db->select(
            "SELECT * FROM core_pages WHERE module_id = 'DeskReservations' AND deleted = 0 ORDER BY core_pages_id LIMIT 1",
            [],
            true
        ) ?: null;
    }

    private function checkoutPageRow(): ?array
    {
        return $this->core->db->select(
            "SELECT * FROM core_pages WHERE module_id = 'Checkout' AND deleted = 0 ORDER BY core_pages_id LIMIT 1",
            [],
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
