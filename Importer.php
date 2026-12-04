<?php
declare(strict_types=0);

namespace estuaries_modules\Spaces;

use estuaries\Core;
use estuaries\Modules;
use estuaries\Settings;
use estuaries_modules\Checkout\Checkout;

/**
 * Copies Desk Reservations' desks, holidays, off-site days and bookings, and
 * Checkout's rooms and their bookings, into Spaces' own tables, recording
 * every row it touches in spaces_import_map (UNIQUE (source, old_id)) so
 * Switchover (Task 15) can roll it back exactly and so a second run only
 * ever adds what is new. Nothing here ever updates or deletes a source row,
 * and nothing here ever calls Google — a room keeps the event id its
 * booking already has, and a desk booking is never copied with a live
 * `claim:` token (DeskBookings::CLAIM_PREFIX), which names no real event.
 *
 * Reached only through Concerns\Import's rout_import()/submit_import()
 * (Spaces::REQUEST_METHODS); run() itself is never a request handler
 * (Tests/RequestSurfaceTest.php, testTheDangerousMethodsAreNotReachable).
 */
class Importer
{
    /**
     * run()'s own keys, for $added/$total and for mapped()'s $source — not
     * the vocabulary Switchover (Task 15) will add to the same table
     * ('page', 'redirect', 'placement', 'nav', 'ql_hidden', 'ql_site',
     * 'ql_mine') for its own rollback bookkeeping.
     */
    public const SOURCES = ['desk', 'desk_booking', 'room', 'room_booking', 'offsite', 'holiday'];

    /** core_settings key for the room type the admin picked, so the Import screen remembers it. */
    public const ROOM_TYPE_SETTING = 'spaces_room_type';

    /** core_settings key for the room calendar the admin picked. */
    public const ROOM_CALENDAR_SETTING = 'spaces_room_calendar';

    public function __construct(private Core $core)
    {
    }

    /**
     * Whether this site has something Spaces would import: a Desk
     * Reservations install, or Checkout's rooms (asset_checkout, the
     * booking table rooms share with vehicles) while Checkout is actually
     * switched on — a site that only still has the table from a removed
     * module has nothing live to copy.
     */
    public static function sources_present(Core $core): bool
    {
        return $core->db->table_exists('DeskReservations')
            || ($core->db->table_exists('asset_checkout') && Modules::is_enabled($core, 'Checkout'));
    }

    /**
     * Every asset_types row that could hold conference rooms, with how
     * many not-deleted assets are in it — the Import screen's "which kind
     * of asset holds your conference rooms?" picker. Empty on a site with
     * no AssetManager install at all.
     *
     * @return list<array{asset_types_id:int, title:string, rooms:int}>
     */
    public function room_types(): array
    {
        if (!$this->core->db->table_exists('asset_types')) {
            return [];
        }

        $rows = $this->core->db->select(
            "SELECT t.asset_types_id, t.title,
                    (SELECT COUNT(*) FROM assets a WHERE a.asset_types_id = t.asset_types_id AND a.deleted = 0) AS rooms
               FROM asset_types t
              WHERE t.deleted IS NULL OR t.deleted = 0
              ORDER BY t.title"
        ) ?: [];

        return array_map(static fn (array $r): array => [
            'asset_types_id' => (int) $r['asset_types_id'],
            'title'          => (string) ($r['title'] ?? ''),
            'rooms'          => (int) $r['rooms'],
        ], $rows);
    }

    /**
     * The room type to default the picker to: the saved setting (an
     * earlier run, or a choice made but not yet acted on), else the type
     * named like a conference room, else any type named "room(s)", else
     * null — this site books no rooms here.
     */
    public function default_room_type(): ?int
    {
        $saved = Settings::get($this->core, self::ROOM_TYPE_SETTING);
        if ($saved !== null && ctype_digit($saved)) {
            return (int) $saved;
        }

        $types = $this->room_types();

        foreach ($types as $type) {
            if (preg_match('/conference\s*rooms?/i', $type['title'])) {
                return $type['asset_types_id'];
            }
        }
        foreach ($types as $type) {
            if (preg_match('/rooms?/i', $type['title'])) {
                return $type['asset_types_id'];
            }
        }

        return null;
    }

    /**
     * The calendar to default the picker to: the saved setting, else
     * Checkout's own google_cal_id default property, read by reflection
     * rather than by building a Checkout instance (which would run its own
     * setup — never this screen's business, and never a request this
     * importer should be making itself), else '' (no calendar).
     */
    public function default_room_calendar(): string
    {
        $saved = Settings::get($this->core, self::ROOM_CALENDAR_SETTING);
        if ($saved !== null) {
            return $saved;
        }

        if (class_exists(Checkout::class)) {
            $defaults = (new \ReflectionClass(Checkout::class))->getDefaultProperties();

            return (string) ($defaults['google_cal_id'] ?? '');
        }

        return '';
    }

    /** The new row's id for a source row already copied in, or null when it has not been. */
    public function mapped(string $source, int $old_id): ?int
    {
        $row = $this->core->db->select(
            'SELECT new_id FROM spaces_import_map WHERE source = :source AND old_id = :old_id',
            ['source' => $source, 'old_id' => $old_id],
            true
        );

        return isset($row['new_id']) ? (int) $row['new_id'] : null;
    }

    /**
     * Copies in everything not already mapped, in order: desks, holidays,
     * off-site days, desk bookings, rooms (only while $room_type_id is
     * given), room bookings, settings, then roles — every run, since
     * granting a role is idempotent and a role granted since the last run
     * deserves the same pass.
     *
     * @return array{added: array<string,int>, total: array<string,int>, roles: int, problems: list<string>}
     */
    public function run(?int $room_type_id, string $room_calendar): array
    {
        $added = array_fill_keys(self::SOURCES, 0);
        $problems = [];

        $added['desk']         = $this->importDesks();
        $added['holiday']      = $this->importHolidays();
        $added['offsite']      = $this->importOffsite();
        $added['desk_booking'] = $this->importDeskBookings($problems);

        if ($room_type_id !== null) {
            $added['room'] = $this->importRooms($room_type_id, $room_calendar);
        }

        $added['room_booking'] = $this->importRoomBookings($problems);

        $this->importSettings();
        $this->saveChoice($room_type_id, $room_calendar);

        return [
            'added'    => $added,
            'total'    => $this->totals(),
            'roles'    => $this->grantRoles(),
            'problems' => $problems,
        ];
    }

    /**
     * "19 desks, 2 rooms, 1,204 bookings, 3 new since last time." — desk and
     * room bookings counted together as "bookings"; "new" is every $added
     * value summed, regardless of source. "and nothing new since last
     * time." replaces the trailing clause entirely on a run that found
     * nothing new (every $added value zero), which in practice means a
     * second or later run.
     */
    public static function summary(array $result): string
    {
        $total = $result['total'] ?? [];
        $added = $result['added'] ?? [];

        $desks    = (int) ($total['desk'] ?? 0);
        $rooms    = (int) ($total['room'] ?? 0);
        $bookings = (int) ($total['desk_booking'] ?? 0) + (int) ($total['room_booking'] ?? 0);
        $new      = (int) array_sum($added);

        $sentence = number_format($desks) . ' ' . ($desks === 1 ? 'desk' : 'desks')
            . ', ' . number_format($rooms) . ' ' . ($rooms === 1 ? 'room' : 'rooms')
            . ', ' . number_format($bookings) . ' ' . ($bookings === 1 ? 'booking' : 'bookings');

        if ($new === 0) {
            return $sentence . ', and nothing new since last time.';
        }

        return $sentence . ', ' . number_format($new) . ' new since last time.';
    }

    /* =====================================================================
     * THE COPY, ONE SOURCE AT A TIME
     * ================================================================== */

    /**
     * Every DeskReservations_desks row, deleted ones included (old bookings
     * point at them), into spaces: kind 'desk', name '', every matching
     * column (room_number, desk_number, standing_desk, number_of_monitors,
     * has_desktop_computer, can_reserve_whole_office, comments, user_id,
     * deleted, the floor plan placement plan_x/y/w/h), approval 'never'
     * (never a blank string — checkpoint B), plan_id 1.
     */
    private function importDesks(): int
    {
        $db = $this->core->db;
        $existing = $this->mappedOldIds('desk');
        $count = 0;

        foreach ($db->select('SELECT * FROM DeskReservations_desks') ?: [] as $row) {
            $old_id = (int) $row['DeskReservations_desks_id'];
            if (isset($existing[$old_id])) {
                continue;
            }

            $new_id = (int) $db->insert(
                "INSERT INTO spaces
                    (kind, name, room_number, desk_number, standing_desk, number_of_monitors,
                     has_desktop_computer, can_reserve_whole_office, comments, approval, plan_id,
                     plan_x, plan_y, plan_w, plan_h, user_id, deleted)
                 VALUES
                    ('desk', '', :room_number, :desk_number, :standing_desk, :number_of_monitors,
                     :has_desktop_computer, :can_reserve_whole_office, :comments, 'never', 1,
                     :plan_x, :plan_y, :plan_w, :plan_h, :user_id, :deleted)",
                [
                    'room_number'              => $row['room_number'],
                    'desk_number'              => $row['desk_number'],
                    'standing_desk'            => (int) $row['standing_desk'],
                    'number_of_monitors'       => (int) $row['number_of_monitors'],
                    'has_desktop_computer'     => (int) $row['has_desktop_computer'],
                    'can_reserve_whole_office' => (int) $row['can_reserve_whole_office'],
                    'comments'                 => $row['comments'],
                    'plan_x'                   => $row['plan_x'],
                    'plan_y'                   => $row['plan_y'],
                    'plan_w'                   => $row['plan_w'],
                    'plan_h'                   => $row['plan_h'],
                    'user_id'                  => (int) ($row['user_id'] ?? 0),
                    'deleted'                  => (int) ($row['deleted'] ?? 0),
                ],
                true
            );

            $this->recordMap('desk', $old_id, $new_id);
            $existing[$old_id] = $new_id;
            $count++;
        }

        return $count;
    }

    /**
     * Deskreservations_holidays rows into spaces_holidays, keeping
     * `deleted`; a date already there (by an admin typing it into Spaces
     * directly, or an earlier partial run) is mapped to the existing row
     * rather than making a second one — spaces_holidays is UNIQUE on date.
     */
    private function importHolidays(): int
    {
        $db = $this->core->db;
        $existing = $this->mappedOldIds('holiday');
        $count = 0;

        foreach ($db->select('SELECT * FROM Deskreservations_holidays') ?: [] as $row) {
            $old_id = (int) $row['Deskreservations_holidays_id'];
            if (isset($existing[$old_id])) {
                continue;
            }

            $date = (string) $row['date'];
            $found = $db->select(
                'SELECT spaces_holidays_id FROM spaces_holidays WHERE date = :date',
                ['date' => $date],
                true
            );

            $new_id = $found
                ? (int) $found['spaces_holidays_id']
                : (int) $db->insert(
                    'INSERT INTO spaces_holidays (date, deleted) VALUES (:date, :deleted)',
                    ['date' => $date, 'deleted' => (int) ($row['deleted'] ?? 0)],
                    true
                );

            $this->recordMap('holiday', $old_id, $new_id);
            $existing[$old_id] = $new_id;
            $count++;
        }

        return $count;
    }

    /**
     * DeskReservations_offsite rows into spaces_offsite, same columns; a
     * (user_id, date) already there is mapped to it rather than making a
     * second one — spaces_offsite is UNIQUE on (user_id, date).
     */
    private function importOffsite(): int
    {
        $db = $this->core->db;
        $existing = $this->mappedOldIds('offsite');
        $count = 0;

        foreach ($db->select('SELECT * FROM DeskReservations_offsite') ?: [] as $row) {
            $old_id = (int) $row['DeskReservations_offsite_id'];
            if (isset($existing[$old_id])) {
                continue;
            }

            $user_id = (int) $row['user_id'];
            $date    = (string) $row['date'];

            $found = $db->select(
                'SELECT spaces_offsite_id FROM spaces_offsite WHERE user_id = :user_id AND date = :date',
                ['user_id' => $user_id, 'date' => $date],
                true
            );

            $new_id = $found
                ? (int) $found['spaces_offsite_id']
                : (int) $db->insert(
                    'INSERT INTO spaces_offsite
                        (user_id, submitter_user_id, date, location, desk_from, desk_to, deleted, date_added, date_updated)
                     VALUES
                        (:user_id, :submitter_user_id, :date, :location, :desk_from, :desk_to, :deleted, :date_added, :date_updated)',
                    [
                        'user_id'           => $user_id,
                        'submitter_user_id' => (int) $row['submitter_user_id'],
                        'date'              => $date,
                        'location'          => (string) $row['location'],
                        'desk_from'         => $row['desk_from'],
                        'desk_to'           => $row['desk_to'],
                        'deleted'           => (int) ($row['deleted'] ?? 0),
                        'date_added'        => $row['date_added'],
                        'date_updated'      => $row['date_updated'],
                    ],
                    true
                );

            $this->recordMap('offsite', $old_id, $new_id);
            $existing[$old_id] = $new_id;
            $count++;
        }

        return $count;
    }

    /**
     * DeskReservations rows whose desk is mapped and that belong to someone
     * (user_id > 0 OR users_external_id > 0 OR submitter_user_id > 0), into
     * spaces_bookings: starts_at/ends_at from DeskBookings::day_bounds(),
     * status 'booked' and slot_key from DeskBookings::slot_key() UNLESS
     * that slot is already live in Spaces (a booking made during the
     * side-by-side check) — then slot_key NULL, status 'canceled', and a
     * problem line naming the desk and date. google_event_id is the
     * source's google_calendar_id, except a stale `claim:` token (NULL);
     * users_external_id 0 -> NULL; date_added copied.
     *
     * @param list<string> $problems
     */
    private function importDeskBookings(array &$problems): int
    {
        $db = $this->core->db;
        $desk_map = $this->mappedOldIds('desk');
        $existing = $this->mappedOldIds('desk_booking');
        $count = 0;

        foreach ($db->select('SELECT * FROM DeskReservations') ?: [] as $row) {
            $old_id = (int) $row['DeskReservations_id'];
            if (isset($existing[$old_id])) {
                continue;
            }

            $old_desk_id = (int) ($row['DeskReservations_desks_id'] ?? 0);
            if (!isset($desk_map[$old_desk_id])) {
                continue;
            }

            $user_id      = (int) ($row['user_id'] ?? 0);
            $external_id  = (int) ($row['users_external_id'] ?? 0);
            $submitter_id = (int) ($row['submitter_user_id'] ?? 0);
            if ($user_id <= 0 && $external_id <= 0 && $submitter_id <= 0) {
                continue;
            }

            $new_desk_id = $desk_map[$old_desk_id];
            $date        = (string) $row['date'];
            [$starts_at, $ends_at] = DeskBookings::day_bounds($date);
            $slot_key = DeskBookings::slot_key($new_desk_id, $date);

            $collision = $db->select(
                'SELECT 1 FROM spaces_bookings WHERE slot_key = :slot_key',
                ['slot_key' => $slot_key],
                true
            );

            if ($collision) {
                $status = 'canceled';
                $use_slot_key = null;
                $problems[] = 'Desk ' . $this->deskLabel($new_desk_id) . "'s booking for {$date} was already held in Spaces, so it was imported as canceled.";
            } else {
                $status = 'booked';
                $use_slot_key = $slot_key;
            }

            $google_calendar_id = $row['google_calendar_id'] ?? null;
            $event_id = ($google_calendar_id !== null && $google_calendar_id !== ''
                    && !str_starts_with((string) $google_calendar_id, DeskBookings::CLAIM_PREFIX))
                ? (string) $google_calendar_id
                : null;

            $new_id = (int) $db->insert(
                'INSERT INTO spaces_bookings
                    (spaces_id, user_id, submitter_user_id, users_external_id, starts_at, ends_at,
                     status, slot_key, google_event_id, deleted, date_added)
                 VALUES
                    (:spaces_id, :user_id, :submitter_user_id, :users_external_id, :starts_at, :ends_at,
                     :status, :slot_key, :google_event_id, 0, :date_added)',
                [
                    'spaces_id'         => $new_desk_id,
                    'user_id'           => $user_id > 0 ? $user_id : null,
                    'submitter_user_id' => $submitter_id,
                    'users_external_id' => $external_id > 0 ? $external_id : null,
                    'starts_at'         => $starts_at,
                    'ends_at'           => $ends_at,
                    'status'            => $status,
                    'slot_key'          => $use_slot_key,
                    'google_event_id'   => $event_id,
                    'date_added'        => $row['date_added'],
                ],
                true
            );

            $this->recordMap('desk_booking', $old_id, $new_id);
            $existing[$old_id] = $new_id;
            $count++;
        }

        return $count;
    }

    /**
     * assets rows of $room_type_id, deleted ones included, into spaces:
     * kind 'room', name = title, approval 'overnight' (Checkout's own
     * rule), google_calendar_id = $room_calendar ?: NULL, user_id and
     * deleted copied.
     */
    private function importRooms(int $room_type_id, string $room_calendar): int
    {
        $db = $this->core->db;
        $existing = $this->mappedOldIds('room');
        $calendar = trim($room_calendar);
        $count = 0;

        foreach ($db->select('SELECT * FROM assets WHERE asset_types_id = :type', ['type' => $room_type_id]) ?: [] as $row) {
            $old_id = (int) $row['assets_id'];
            if (isset($existing[$old_id])) {
                continue;
            }

            $new_id = (int) $db->insert(
                "INSERT INTO spaces (kind, name, approval, google_calendar_id, plan_id, user_id, deleted)
                 VALUES ('room', :name, 'overnight', :calendar, 1, :user_id, :deleted)",
                [
                    'name'     => (string) ($row['title'] ?? ''),
                    'calendar' => $calendar !== '' ? $calendar : null,
                    'user_id'  => (int) ($row['user_id'] ?? 0),
                    'deleted'  => (int) ($row['deleted'] ?? 0),
                ],
                true
            );

            $this->recordMap('room', $old_id, $new_id);
            $existing[$old_id] = $new_id;
            $count++;
        }

        return $count;
    }

    /**
     * asset_checkout rows of every mapped room (not only the ones mapped
     * this run — a site that keeps choosing 'None' after an earlier run
     * already brought rooms in still gets their new bookings) with
     * to_date IS NOT NULL — an indefinite row is an owner assignment, not
     * a booking, and is reported in $problems rather than imported.
     * starts_at/ends_at from from_date/to_date, reason = checkout_reason,
     * user_id/users_external_id 0 -> NULL, google_event_id =
     * google_calendar_id (the same event, never a new one), approved_by =
     * authorized_user_id ?: NULL, deny_reason copied, date_added copied.
     * Status: deleted -> canceled; else a deny_reason -> denied; else
     * requires_auth with nobody authorized -> pending; else booked.
     *
     * @param list<string> $problems
     */
    private function importRoomBookings(array &$problems): int
    {
        $db = $this->core->db;
        $room_map = $this->mappedOldIds('room');
        if (!$room_map) {
            return 0;
        }

        $existing = $this->mappedOldIds('room_booking');
        [$in_sql, $in_params] = $this->inClause(array_keys($room_map), 'room');
        $count = 0;

        foreach ($db->select("SELECT * FROM asset_checkout WHERE assets_id IN ({$in_sql})", $in_params) ?: [] as $row) {
            $old_id = (int) $row['asset_checkout_id'];
            if (isset($existing[$old_id])) {
                continue;
            }

            $new_room_id = $room_map[(int) $row['assets_id']];

            if ($row['to_date'] === null || (string) $row['to_date'] === '') {
                $problems[] = 'An indefinite checkout of ' . $this->roomLabel($new_room_id) . ' is an owner assignment, not a booking, and was not imported.';
                continue;
            }

            $deleted       = (int) ($row['deleted'] ?? 0);
            $deny_reason   = trim((string) ($row['deny_reason'] ?? ''));
            $requires_auth = (int) ($row['requires_auth'] ?? 0);
            $authorized    = (int) ($row['authorized_user_id'] ?? 0);

            $status = match (true) {
                $deleted === 1                        => 'canceled',
                $deny_reason !== ''                   => 'denied',
                $requires_auth > 0 && $authorized <= 0 => 'pending',
                default                                => 'booked',
            };

            $user_id     = (int) ($row['user_id'] ?? 0);
            $external_id = (int) ($row['users_external_id'] ?? 0);

            $new_id = (int) $db->insert(
                'INSERT INTO spaces_bookings
                    (spaces_id, user_id, submitter_user_id, users_external_id, starts_at, ends_at,
                     reason, status, approved_by, deny_reason, google_event_id, slot_key, deleted, date_added)
                 VALUES
                    (:spaces_id, :user_id, :submitter_user_id, :users_external_id, :starts_at, :ends_at,
                     :reason, :status, :approved_by, :deny_reason, :google_event_id, NULL, :deleted, :date_added)',
                [
                    'spaces_id'         => $new_room_id,
                    'user_id'           => $user_id > 0 ? $user_id : null,
                    'submitter_user_id' => (int) ($row['submitter_user_id'] ?? 0),
                    'users_external_id' => $external_id > 0 ? $external_id : null,
                    'starts_at'         => $row['from_date'],
                    'ends_at'           => $row['to_date'],
                    'reason'            => $row['checkout_reason'],
                    'status'            => $status,
                    'approved_by'       => $authorized > 0 ? $authorized : null,
                    'deny_reason'       => $deny_reason !== '' ? $deny_reason : null,
                    'google_event_id'   => $row['google_calendar_id'],
                    'deleted'           => $deleted,
                    'date_added'        => $row['date_added'],
                ],
                true
            );

            $this->recordMap('room_booking', $old_id, $new_id);
            $existing[$old_id] = $new_id;
            $count++;
        }

        return $count;
    }

    /**
     * The floor plan picture (Desk Reservations' desk_plan_* keys) and the
     * effective desk calendar (the setting, else /config/config.php's
     * fallback), each copied to Spaces' own key only while that key is
     * still empty — a value already changed in Spaces survives a second
     * run.
     */
    private function importSettings(): void
    {
        $core = $this->core;

        $pairs = [
            'desk_plan_image'   => Spaces::PLAN_IMAGE,
            'desk_plan_ratio'   => Spaces::PLAN_RATIO,
            'desk_plan_alt'     => Spaces::PLAN_ALT,
            'desk_plan_caption' => Spaces::PLAN_CAPTION,
            'desk_plan_text'    => Spaces::PLAN_TEXT,
        ];

        foreach ($pairs as $old_key => $new_key) {
            $old_value = Settings::get($core, $old_key);
            if ($old_value !== null && Settings::get($core, $new_key) === null) {
                Settings::set($core, $new_key, $old_value);
            }
        }

        $calendar = trim((string) (Settings::get($core, 'desk_reservations_calendar_id') ?? ''));
        if ($calendar === '') {
            $calendar = trim((string) ($core->config['api']['reservations_calendar_id'] ?? ''));
        }

        if ($calendar !== '' && Settings::get($core, Spaces::DESK_CALENDAR) === null) {
            Settings::set($core, Spaces::DESK_CALENDAR, $calendar);
        }
    }

    /** The room type and calendar chosen, for next time's default — every run, win or no new rooms. */
    private function saveChoice(?int $room_type_id, string $room_calendar): void
    {
        $core = $this->core;

        Settings::set($core, self::ROOM_TYPE_SETTING, $room_type_id !== null ? (string) $room_type_id : null);

        $calendar = trim($room_calendar);
        Settings::set($core, self::ROOM_CALENDAR_SETTING, $calendar !== '' ? $calendar : null);
    }

    /** Map rows per source, after this run. */
    private function totals(): array
    {
        $db = $this->core->db;
        $out = [];

        foreach (self::SOURCES as $source) {
            $row = $db->select(
                'SELECT COUNT(*) AS n FROM spaces_import_map WHERE source = :source',
                ['source' => $source],
                true
            );
            $out[$source] = (int) ($row['n'] ?? 0);
        }

        return $out;
    }

    /* =====================================================================
     * ROLES
     * ================================================================== */

    /**
     * Holders of [Desk Reservations] Admin get [Spaces] Admin. Holders of
     * [Car & Room] Checkout Approver get [Spaces] Approver (Checkout keeps
     * its own role for cars). [Spaces] User goes to holders of [Desk
     * Reservations] User, [Desk Reservations] Admin, [Car and Room] User
     * and [Car & Room] Checkout Approver, and to everyone who could open
     * the Desk Reservations page. Every grant checks user_roles_lu first
     * (unique on user_id + user_roles_id since core 2.70.2), so a second
     * run grants nothing twice.
     */
    private function grantRoles(): int
    {
        $spaces_admin    = $this->roleId(Spaces::ROLE_ADMIN, 'Spaces');
        $spaces_approver = $this->roleId(Spaces::ROLE_APPROVER, 'Spaces');
        $spaces_user     = $this->roleId(Spaces::ROLE_USER, 'Spaces');

        $dr_admin    = $this->roleId('[Desk Reservations] Admin', 'DeskReservations');
        $dr_user     = $this->roleId('[Desk Reservations] User', 'DeskReservations');
        $car_user    = $this->roleId('[Car and Room] User', 'Checkout');
        $car_approve = $this->roleId('[Car & Room] Checkout Approver', 'Checkout');

        $granted = 0;

        if ($spaces_admin > 0 && $dr_admin > 0) {
            $granted += $this->grantHoldersOf($dr_admin, $spaces_admin);
        }

        if ($spaces_approver > 0 && $car_approve > 0) {
            $granted += $this->grantHoldersOf($car_approve, $spaces_approver);
        }

        if ($spaces_user > 0) {
            foreach ([$dr_user, $dr_admin, $car_user, $car_approve] as $source_role) {
                if ($source_role > 0) {
                    $granted += $this->grantHoldersOf($source_role, $spaces_user);
                }
            }

            $granted += $this->grantFromOldPage($spaces_user);
        }

        return $granted;
    }

    /**
     * Everyone who could open the Desk Reservations page: when that page's
     * roles is blank or holds '3' (Authenticated User), that is every
     * active account (user_registry.active = 1 AND deleted = 0); otherwise,
     * holders of each role id it lists.
     */
    private function grantFromOldPage(int $spaces_user_role_id): int
    {
        $db = $this->core->db;

        $page = $db->select(
            "SELECT roles FROM core_pages WHERE module_id = 'DeskReservations' AND deleted = 0",
            [],
            true
        );

        if (!$page) {
            return 0;
        }

        $raw = trim((string) ($page['roles'] ?? ''));
        $ids = array_values(array_filter(array_map('trim', explode(',', $raw)), static fn (string $v): bool => $v !== ''));

        if ($raw === '' || in_array('3', $ids, true)) {
            $granted = 0;
            foreach ($db->select('SELECT user_id FROM user_registry WHERE active = 1 AND deleted = 0') ?: [] as $row) {
                $granted += $this->grantOne((int) $row['user_id'], $spaces_user_role_id);
            }

            return $granted;
        }

        $granted = 0;
        foreach ($ids as $id) {
            $granted += $this->grantHoldersOf((int) $id, $spaces_user_role_id);
        }

        return $granted;
    }

    private function grantHoldersOf(int $source_role_id, int $target_role_id): int
    {
        $granted = 0;

        foreach ($this->core->db->select(
            'SELECT DISTINCT user_id FROM user_roles_lu WHERE user_roles_id = :role',
            ['role' => $source_role_id]
        ) ?: [] as $row) {
            $granted += $this->grantOne((int) $row['user_id'], $target_role_id);
        }

        return $granted;
    }

    /** Grants $role_id to $user_id unless already held — user_roles_lu is unique; check before inserting. */
    private function grantOne(int $user_id, int $role_id): int
    {
        if ($user_id <= 0 || $role_id <= 0) {
            return 0;
        }

        $db = $this->core->db;

        $exists = $db->select(
            'SELECT 1 FROM user_roles_lu WHERE user_id = :user AND user_roles_id = :role',
            ['user' => $user_id, 'role' => $role_id],
            true
        );
        if ($exists) {
            return 0;
        }

        $db->insert(
            'INSERT INTO user_roles_lu (user_id, user_roles_id) VALUES (:user, :role)',
            ['user' => $user_id, 'role' => $role_id]
        );

        return 1;
    }

    /** A role's id, found by name AND app_owner (root CLAUDE.md, "Roles and identity") — never by a literal id. */
    private function roleId(string $name, string $owner): int
    {
        $row = $this->core->db->select(
            'SELECT user_roles_id FROM user_roles WHERE role_name = :name AND app_owner = :owner AND deleted = 0',
            ['name' => $name, 'owner' => $owner],
            true
        );

        return (int) ($row['user_roles_id'] ?? 0);
    }

    /* =====================================================================
     * SMALL HELPERS
     * ================================================================== */

    /** @return array<int,int> old_id => new_id, for every row already copied in for $source. */
    private function mappedOldIds(string $source): array
    {
        $rows = $this->core->db->select(
            'SELECT old_id, new_id FROM spaces_import_map WHERE source = :source',
            ['source' => $source]
        ) ?: [];

        $map = [];
        foreach ($rows as $row) {
            $map[(int) $row['old_id']] = (int) $row['new_id'];
        }

        return $map;
    }

    private function recordMap(string $source, int $old_id, int $new_id): void
    {
        $this->core->db->insert(
            'INSERT INTO spaces_import_map (source, old_id, new_id, imported_at) VALUES (:source, :old_id, :new_id, :at)',
            ['source' => $source, 'old_id' => $old_id, 'new_id' => $new_id, 'at' => date('Y-m-d H:i:s')]
        );
    }

    /** @return array{0:string,1:array<string,int>} the IN clause's placeholder list, and its bound params. */
    private function inClause(array $ids, string $prefix): array
    {
        $placeholders = [];
        $params = [];

        foreach (array_values(array_unique(array_map('intval', $ids))) as $i => $id) {
            $key = $prefix . '_' . $i;
            $placeholders[] = ':' . $key;
            $params[$key] = $id;
        }

        return [implode(', ', $placeholders), $params];
    }

    private function deskLabel(int $spaces_id): string
    {
        $row = $this->core->db->select(
            'SELECT room_number, desk_number FROM spaces WHERE spaces_id = :id',
            ['id' => $spaces_id],
            true
        );

        if (!$row) {
            return "#{$spaces_id}";
        }

        return trim((string) ($row['room_number'] ?? '') . '-' . (string) ($row['desk_number'] ?? ''), '-');
    }

    private function roomLabel(int $spaces_id): string
    {
        $row = $this->core->db->select('SELECT name FROM spaces WHERE spaces_id = :id', ['id' => $spaces_id], true);
        $name = trim((string) ($row['name'] ?? ''));

        return $name !== '' ? $name : "#{$spaces_id}";
    }
}
