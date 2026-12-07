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
 *
 * FIX ROUND 1 (review findings C1/I1/I2/I3/I4): every row this class writes
 * is claimed in spaces_import_map and inserted into its target table inside
 * ONE transaction (claimedInsert(), below) — a crash or a genuine insert
 * failure between the two statements used to leave an orphan map row
 * pointing at new_id 0 (a false "mapped", and a desk booking mapped to
 * spaces_id 0 for good); now either both happen or neither does, and a row
 * whose target insert fails is reported and left for the next run to try
 * again. An ended AssetManager owner assignment (unassign_asset() leaves
 * indefinite_lease = 1 with to_date set) is skipped like an open one. The
 * room type/calendar pickers remember "None"/blank rather than falling back
 * to a guess every time. The importer grants only [Spaces] Admin and
 * [Spaces] Approver; [Spaces] User waits for Switchover's own Switch
 * (user_grantees() names who gets it, without granting it).
 *
 * FIX ROUND 2 (re-review findings N1/N3/N4/N7): claimedInsert() and
 * grantOne() now check the UPDATE/INSERT that records the map row AND the
 * commit itself, rolling back and reporting rather than leaving a half-done
 * write if either fails. A claim insert that fails because an earlier run
 * left a row stuck at new_id 0 is reported by name, rather than the silent
 * skip that still applies when the row turns out to already be properly
 * mapped (a race with another request). begin_transaction() returning false
 * reports one line ("the import could not start a transaction; nothing was
 * changed") instead of every row failing silently, and $make() is run inside
 * a try/catch that rolls back before rethrowing. oldPageUserIds() counts
 * only published pages (an unpublished Desk Reservations page grants
 * nobody, even with blank roles).
 *
 * FIX ROUND 3 (final whole-build review, Important 2/4): run() reconciles
 * every already-mapped booking against its current source every run
 * (reconcile(), below — Desk Reservations and Checkout stay the live
 * record until Switch), and every genuine failure — a claim stuck, a row
 * that could not be brought in, a transaction that could not start, or a
 * role grant that failed — is now also collected in hardFailures(), apart
 * from a merely informational $problems line, so Switchover can stop
 * before its own Step 2 rather than carry on as if nothing had gone wrong.
 *
 * FIX ROUND 4 (re-review of reconcile()): every read reconcile() makes now
 * goes through readChecked() (mirroring Switchover::readChecked()), so a
 * genuinely failed SELECT is a hard failure rather than read as "the source
 * row is gone" and used to cancel a booking it could not actually see; a
 * failed UPDATE is a hard failure too, not a silent skip. Room reconcile
 * also re-derives spaces_id from the source's CURRENT assets_id through the
 * room map (a room moved at the source used to keep its stale room), writes
 * approved_by and the deleted column (previously only status was refreshed),
 * and leaves a row that became an owner assignment (to_date blank or
 * indefinite_lease) untouched rather than ever writing ends_at's NOT NULL
 * column a NULL. Every read is bulked into one or a few chunked IN (...)
 * queries per source table rather than two SELECTs per already-mapped row
 * (selectByIds(), below) — the "about 12,000 queries per run" a large,
 * already-imported site was costing on every re-run (Switch's Step 1 runs
 * one every time).
 */
class Importer
{
    /**
     * run()'s own keys, for $added/$total and for mapped()'s $source — not
     * the vocabulary Switchover (Task 15) adds to the same table ('page',
     * 'redirect', 'placement', 'nav', 'nav_off', 'ql_hidden', 'ql_site',
     * 'ql_mine', 'module', 'role_grant_switch') for its own rollback
     * bookkeeping, and not 'role_grant' (grantOne()'s own default source: a
     * role grant is reported separately, as the result's 'roles' count,
     * never folded into $added/$total). Switchover reuses grantOne() itself
     * for the [Spaces] User grants it makes at Switch, passing
     * 'role_grant_switch' so its own rollback can tell those apart from the
     * importer's Admin/Approver grants.
     */
    public const SOURCES = ['desk', 'desk_booking', 'room', 'room_booking', 'offsite', 'holiday'];

    /** core_settings key for the room type the admin picked, so the Import screen remembers it. */
    public const ROOM_TYPE_SETTING = 'spaces_room_type';

    /** core_settings key for the room calendar the admin picked. */
    public const ROOM_CALENDAR_SETTING = 'spaces_room_calendar';

    /**
     * Saved to ROOM_TYPE_SETTING for an explicit "None" choice. Settings::
     * get() answers null for both "never saved" and an empty string, so
     * None (which must be remembered, Fix round 1 finding I2) needs a
     * value that is neither — asset_types_id is a positive autoincrement
     * id, so '0' can never collide with a real one.
     */
    private const ROOM_TYPE_NONE = '0';

    /**
     * Flags that a run has saved a room-calendar choice at all. The
     * calendar value itself (ROOM_CALENDAR_SETTING) cannot carry this on
     * its own: Settings::get() collapses an empty string to null exactly
     * the same as "never set", so a run that explicitly chose a blank
     * calendar would otherwise read as never having been asked and fall
     * back to Checkout's default every time (Fix round 1 finding I2).
     */
    private const ROOM_CALENDAR_SET_SETTING = 'spaces_room_calendar_set';

    /**
     * Important 4 (final review): the SUBSET of a run's $problems that mean
     * a row or a grant genuinely did not happen — a claim stuck by an
     * earlier run, a row that could not be brought in, a transaction that
     * could not even start, or a role grant that failed — as opposed to a
     * merely informational line (a collision imported as canceled, an
     * owner assignment left out, a reconcile count). Reset at the start of
     * every run() and added to by claimedInsert(), reportTransactionProblem()
     * and grantOne() — including grantOne() calls Switchover makes directly
     * for the Spaces User grants at Switch, since this is the SAME Importer
     * instance Switchover holds. Switchover reads hardFailures() after both
     * its own Step 1 calls (the import re-run AND the Spaces User grants)
     * to decide whether to stop before Step 2 rather than carry on with
     * Desk Reservations and Checkout no longer the live record over a
     * booking or a grant that never actually happened.
     *
     * @var list<string>
     */
    private array $hard_failures = [];

    public function __construct(private Core $core)
    {
    }

    /** @return list<string> */
    public function hardFailures(): array
    {
        return $this->hard_failures;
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
     * earlier run, or a choice made but not yet acted on) — including an
     * explicit "None" (ROOM_TYPE_NONE) and a saved id that no longer names
     * a live room type, both of which answer null rather than falling
     * back to a guess (Fix round 1 finding I2: choosing None must stick).
     * Only when nothing has ever been saved does this fall back to the
     * type named like a conference room, else any type named "room(s)",
     * else null.
     */
    public function default_room_type(): ?int
    {
        $saved = Settings::get($this->core, self::ROOM_TYPE_SETTING);

        if ($saved !== null) {
            if ($saved === self::ROOM_TYPE_NONE) {
                return null;
            }

            if (ctype_digit($saved)) {
                $id = (int) $saved;
                foreach ($this->room_types() as $type) {
                    if ($type['asset_types_id'] === $id) {
                        return $id;
                    }
                }
            }

            //a saved choice exists but no longer names a live room type —
            //never silently fall back to a guess instead of what was asked
            return null;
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
     * The calendar to default the picker to: once a run has saved a
     * choice — including an explicit blank — that choice stays, with no
     * fallback to Checkout's own default (Fix round 1 finding I2). Only
     * when a choice has never been saved at all does this read Checkout's
     * own google_cal_id default property, by reflection rather than by
     * building a Checkout instance (which would run its own setup — never
     * this screen's business), else ''.
     */
    public function default_room_calendar(): string
    {
        if (Settings::get($this->core, self::ROOM_CALENDAR_SET_SETTING) !== null) {
            return (string) (Settings::get($this->core, self::ROOM_CALENDAR_SETTING) ?? '');
        }

        if (class_exists(Checkout::class)) {
            $defaults = (new \ReflectionClass(Checkout::class))->getDefaultProperties();

            return (string) ($defaults['google_cal_id'] ?? '');
        }

        return '';
    }

    /**
     * The new row's id for a source row already copied in, or null when it
     * has not been — and null, never 0, for a map row a crashed or failed
     * claim left behind with new_id 0 (Fix round 1 finding C1): every
     * place that reads the map ignores new_id <= 0.
     */
    public function mapped(string $source, int $old_id): ?int
    {
        $row = $this->core->db->select(
            'SELECT new_id FROM spaces_import_map WHERE source = :source AND old_id = :old_id',
            ['source' => $source, 'old_id' => $old_id],
            true
        );

        $new_id = isset($row['new_id']) ? (int) $row['new_id'] : null;

        return ($new_id !== null && $new_id > 0) ? $new_id : null;
    }

    /**
     * Copies in everything not already mapped, in order: desks, holidays,
     * off-site days, desk bookings, rooms (only while $room_type_id is
     * given), room bookings, settings, then roles — every run, since
     * granting a role is idempotent and a role granted since the last run
     * deserves the same pass.
     *
     * @return array{added: array<string,int>, total: array<string,int>, roles: int, reconciled: array{desk_booking:int, room_booking:int}, problems: list<string>, hard_failures: list<string>, had_previous: bool}
     */
    public function run(?int $room_type_id, string $room_calendar): array
    {
        //read BEFORE this run touches anything, so summary() can tell "the
        //very first run" from "a later run that happened to find nothing
        //new" (Fix round 1, minor: "and nothing new since last time." only
        //makes sense once there was a last time).
        $had_previous = (bool) $this->core->db->select(
            'SELECT 1 FROM spaces_import_map WHERE new_id > 0',
            [],
            true
        );

        // Important 4 (final review): reset for this run; claimedInsert(),
        // reportTransactionProblem() and grantOne() add to it as they go.
        $this->hard_failures = [];

        $added = array_fill_keys(self::SOURCES, 0);
        $problems = [];

        $added['desk']         = $this->importDesks($problems);
        $added['holiday']      = $this->importHolidays($problems);
        $added['offsite']      = $this->importOffsite($problems);
        $added['desk_booking'] = $this->importDeskBookings($problems);

        if ($room_type_id !== null) {
            $added['room'] = $this->importRooms($room_type_id, $room_calendar, $problems);
        }

        $added['room_booking'] = $this->importRoomBookings($problems);

        $reconciled = $this->reconcile($problems);

        $this->importSettings();
        $this->saveChoice($room_type_id, $room_calendar);

        $roles = $this->grantRoles($problems);

        return [
            'added'         => $added,
            'total'         => $this->totals(),
            'roles'         => $roles,
            'reconciled'    => $reconciled,
            'problems'      => $problems,
            'hard_failures' => $this->hard_failures,
            'had_previous'  => $had_previous,
        ];
    }

    /**
     * How many ids a single chunked IN (...) read carries at once (Fix
     * round 4, Important 4: "about 12,000 queries per run" — a site with
     * thousands of already-mapped bookings was costing two SELECTs PER ROW
     * on every re-run, since Switch's Step 1 re-runs the importer every
     * time). Any number comfortably under MySQL's and SQLite's own
     * placeholder limits works; this is not tuned, just far fewer than one
     * query per row.
     */
    private const RECONCILE_CHUNK_SIZE = 500;

    /**
     * Important 2 (final review): a row already mapped is never revisited
     * by importDeskBookings()/importRoomBookings() above, which both skip
     * any old_id already in the map — so a booking that changed at its
     * SOURCE after an earlier Bring in (the rollout checklist's "check them
     * side by side" gap) stayed stale in Spaces until Switch rewrote
     * Meetings to point at it. Until Switch, Desk Reservations and Checkout
     * are the live record, so for every already-mapped booking the source
     * wins: reconciled here, in run()'s own re-run — the same re-run Switch
     * already performs as its first step — so a plain "Bring in" re-run
     * reconciles too (decided: that is fine, since the source always wins
     * either way).
     *
     * Only ever touches a row the map says the IMPORTER created
     * (`adopted = 0`): an `adopted` row (a holiday or off-site day that
     * landed on one already in Spaces) and a row made natively in Spaces
     * (no map row at all) are never read here, let alone written.
     *
     * DeskReservations has no `deleted` column (root CLAUDE.md,
     * "DeskReservations has no deleted column"), so a canceled desk booking
     * there is a hard DELETE: gone entirely is exactly what "canceled at
     * the source" looks like. A Checkout room booking is soft-deleted, so
     * its current `deleted`/`deny_reason`/`requires_auth`/`approved_by`
     * columns are read the same way importRoomBookings() itself reads them,
     * its room is re-derived through the room map (reconcileRoomBookings(),
     * below) and its times are re-copied from from_date/to_date — the
     * Spaces copy takes the source's current times and status rather than
     * the ones it was imported with.
     *
     * These writes update the importer's OWN rows (the very spaces_bookings
     * copies run() already created) — never undone by Rollback any more
     * than the rest of the importer's own rows are (root CLAUDE.md,
     * "Rollback undoes the Switch only... never the importer's own rows").
     *
     * Fix round 4 (re-review): every read here goes through readChecked()
     * (mirroring Switchover::readChecked()), so a genuinely failed SELECT —
     * which DB::select() otherwise answers the same empty array as "no
     * rows" — stops that half of reconcile before it writes anything,
     * rather than reading "the source row is gone" and cancelling a booking
     * whose source it simply could not see. A failed write is reported the
     * same way a failed read is: both are hard failures (hardFailures()),
     * so Switch stops before its own Step 2 rather than carry on as if
     * every booking had in fact been reconciled.
     *
     * @param list<string> $problems
     * @return array{desk_booking: int, room_booking: int}
     */
    private function reconcile(array &$problems): array
    {
        $counts = [
            'desk_booking' => $this->reconcileDeskBookings($problems),
            'room_booking' => $this->reconcileRoomBookings($problems),
        ];

        $total = $counts['desk_booking'] + $counts['room_booking'];

        if ($total > 0) {
            $problems[] = 'Updated ' . number_format($total) . ' ' . ($total === 1 ? 'booking' : 'bookings')
                . ' that changed since the last run.';
        }

        return $counts;
    }

    /**
     * Cancels a mapped desk booking's Spaces copy when its DeskReservations
     * row is gone (a hard DELETE there — DeskReservations has no `deleted`
     * column, root CLAUDE.md). The desk day itself never moves at the
     * source (DeskReservations has no concept of changing a booking's
     * date), so cancellation is the only drift to reconcile here.
     *
     * Reads the map once, DeskReservations once (chunked) and
     * spaces_bookings once (chunked) — never two SELECTs per mapped row
     * (Fix round 4, Important 4) — then decides and writes in PHP.
     *
     * @param list<string> $problems
     */
    private function reconcileDeskBookings(array &$problems): int
    {
        $db = $this->core->db;
        $step = 'reconcile desk bookings';

        try {
            $map_rows = $this->readChecked(
                "SELECT old_id, new_id FROM spaces_import_map WHERE source = 'desk_booking' AND new_id > 0 AND adopted = 0",
                $step
            );

            if ($map_rows === []) {
                return 0;
            }

            $still_there = [];
            foreach ($this->selectByIds(
                'DeskReservations',
                'DeskReservations_id',
                array_map(static fn (array $r): int => (int) $r['old_id'], $map_rows),
                'DeskReservations_id',
                $step
            ) as $row) {
                $still_there[(int) $row['DeskReservations_id']] = true;
            }

            $spaces_status = [];
            foreach ($this->selectByIds(
                'spaces_bookings',
                'spaces_bookings_id',
                array_map(static fn (array $r): int => (int) $r['new_id'], $map_rows),
                'spaces_bookings_id, status',
                $step
            ) as $row) {
                $spaces_status[(int) $row['spaces_bookings_id']] = (string) $row['status'];
            }
        } catch (\RuntimeException $e) {
            $this->reportReadProblem($e->getMessage(), $problems);

            return 0;
        }

        $canceled = 0;

        foreach ($map_rows as $map_row) {
            $old_id = (int) $map_row['old_id'];
            $new_id = (int) $map_row['new_id'];

            if (isset($still_there[$old_id])) {
                continue;
            }

            $status = $spaces_status[$new_id] ?? null;
            if ($status === null || $status === 'canceled') {
                continue;
            }

            if ($db->update(
                "UPDATE spaces_bookings SET status = 'canceled', slot_key = NULL WHERE spaces_bookings_id = :id",
                ['id' => $new_id]
            )) {
                $canceled++;
            } else {
                $this->reportReconcileWriteProblem("Desk booking #{$new_id}", $problems);
            }
        }

        return $canceled;
    }

    /**
     * Refreshes a mapped room booking's Spaces copy from its current
     * Checkout row: canceled when the source is gone or deleted; otherwise
     * its room (re-derived through the room map from the source's CURRENT
     * assets_id, below), status/approved_by (recomputed exactly as
     * importRoomBookings() computes them on the way in) and its
     * starts_at/ends_at/deny_reason/deleted, so a room booking moved,
     * approved or denied in Checkout after Bring in takes its new state in
     * Spaces too. Written only when something actually changed.
     *
     * A source row that has become (or stayed) an owner assignment
     * (`to_date` blank or `indefinite_lease = 1`) is left exactly as it is
     * — the same rule importRoomBookings() applies on first import — rather
     * than writing a NULL `ends_at`, which spaces_bookings' own `NOT NULL`
     * column would refuse outright.
     *
     * A room moved to an asset not mapped into Spaces at all is left
     * pointing at its current (stale) spaces_id — the same as the import,
     * which never even reads a booking of an unmapped room — rather than
     * guessing or nulling a column that is `NOT NULL`.
     *
     * Reads the map once, spaces_bookings once (chunked), asset_checkout
     * once (chunked) and the room map once — never two SELECTs per mapped
     * row (Fix round 4, Important 4).
     *
     * @param list<string> $problems
     */
    private function reconcileRoomBookings(array &$problems): int
    {
        $db = $this->core->db;
        $step = 'reconcile room bookings';

        try {
            $map_rows = $this->readChecked(
                "SELECT old_id, new_id FROM spaces_import_map WHERE source = 'room_booking' AND new_id > 0 AND adopted = 0",
                $step
            );

            if ($map_rows === []) {
                return 0;
            }

            $spaces_by_new_id = [];
            foreach ($this->selectByIds(
                'spaces_bookings',
                'spaces_bookings_id',
                array_map(static fn (array $r): int => (int) $r['new_id'], $map_rows),
                'spaces_bookings_id, spaces_id, starts_at, ends_at, status, approved_by, deny_reason, deleted',
                $step
            ) as $row) {
                $spaces_by_new_id[(int) $row['spaces_bookings_id']] = $row;
            }

            $source_by_old_id = [];
            foreach ($this->selectByIds(
                'asset_checkout',
                'asset_checkout_id',
                array_map(static fn (array $r): int => (int) $r['old_id'], $map_rows),
                'asset_checkout_id, assets_id, deleted, deny_reason, requires_auth, authorized_user_id, from_date, to_date, indefinite_lease',
                $step
            ) as $row) {
                $source_by_old_id[(int) $row['asset_checkout_id']] = $row;
            }

            $room_map = $this->mappedOldIds('room');
        } catch (\RuntimeException $e) {
            $this->reportReadProblem($e->getMessage(), $problems);

            return 0;
        }

        $updated = 0;

        foreach ($map_rows as $map_row) {
            $old_id = (int) $map_row['old_id'];
            $new_id = (int) $map_row['new_id'];

            $spaces = $spaces_by_new_id[$new_id] ?? null;
            if ($spaces === null) {
                continue;
            }

            $source = $source_by_old_id[$old_id] ?? null;

            if ($source === null) {
                //gone entirely at the source: as canceled as a deleted row.
                if ((string) $spaces['status'] === 'canceled') {
                    continue;
                }

                if ($db->update(
                    "UPDATE spaces_bookings SET status = 'canceled' WHERE spaces_bookings_id = :id",
                    ['id' => $new_id]
                )) {
                    $updated++;
                } else {
                    $this->reportReconcileWriteProblem('The booking of ' . $this->roomLabel((int) $spaces['spaces_id']), $problems);
                }

                continue;
            }

            $to_date_blank    = $source['to_date'] === null || (string) $source['to_date'] === '';
            $indefinite_lease = (int) ($source['indefinite_lease'] ?? 0) === 1;

            if ($to_date_blank || $indefinite_lease) {
                //became (or stayed) an owner assignment: never write a NULL
                //ends_at, the same rule importRoomBookings() follows on
                //first import. Left exactly as it is.
                continue;
            }

            $current_assets_id = (int) ($source['assets_id'] ?? 0);
            $new_spaces_id      = $room_map[$current_assets_id] ?? null;
            //the room moved to one not in Spaces: never fall back to a
            //guess, and never null a NOT NULL column — leave spaces_id
            //exactly as it is, the same as the import never reading this
            //booking at all.
            $spaces_id = $new_spaces_id ?? (int) $spaces['spaces_id'];

            $deleted       = (int) ($source['deleted'] ?? 0);
            $deny_reason   = trim((string) ($source['deny_reason'] ?? ''));
            $requires_auth = (int) ($source['requires_auth'] ?? 0);
            $authorized    = (int) ($source['authorized_user_id'] ?? 0);

            $status = match (true) {
                $deleted === 1                         => 'canceled',
                $deny_reason !== ''                    => 'denied',
                $requires_auth > 0 && $authorized <= 0  => 'pending',
                default                                 => 'booked',
            };

            $approved_by = $authorized > 0 ? $authorized : null;
            $deny_value  = $deny_reason !== '' ? $deny_reason : null;

            $existing_approved_by = $spaces['approved_by'] !== null ? (int) $spaces['approved_by'] : null;
            $existing_deny_reason = ($spaces['deny_reason'] !== null && (string) $spaces['deny_reason'] !== '') ? (string) $spaces['deny_reason'] : null;

            $changed = $spaces_id !== (int) $spaces['spaces_id']
                || $status !== (string) $spaces['status']
                || (string) $source['from_date'] !== (string) $spaces['starts_at']
                || (string) $source['to_date'] !== (string) $spaces['ends_at']
                || $approved_by !== $existing_approved_by
                || $deny_value !== $existing_deny_reason
                || $deleted !== (int) $spaces['deleted'];

            if (!$changed) {
                continue;
            }

            if ($db->update(
                'UPDATE spaces_bookings SET spaces_id = :spaces_id, starts_at = :starts_at, ends_at = :ends_at,
                        status = :status, approved_by = :approved_by, deny_reason = :deny_reason, deleted = :deleted
                  WHERE spaces_bookings_id = :id',
                [
                    'spaces_id'   => $spaces_id,
                    'starts_at'   => $source['from_date'],
                    'ends_at'     => $source['to_date'],
                    'status'      => $status,
                    'approved_by' => $approved_by,
                    'deny_reason' => $deny_value,
                    'deleted'     => $deleted,
                    'id'          => $new_id,
                ]
            )) {
                $updated++;
            } else {
                $this->reportReconcileWriteProblem('The booking of ' . $this->roomLabel($spaces_id), $problems);
            }
        }

        return $updated;
    }

    /**
     * Important 1 (re-review, Fix round 4): a read that cannot fail
     * quietly. DB::select() answers [] on a genuine statement error the
     * same way it does for "no rows" (the error itself only ever lands in
     * $db->error_array, never thrown), so reconcile reading a failed SELECT
     * as "the source row is gone" would otherwise cancel a booking it
     * simply could not read. Mirrors Switchover::readChecked() exactly —
     * same technique, a different class, since Importer and Switchover
     * share no base class to hang one copy on.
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

    /**
     * $ids, read from $table in one or a few chunked `IN (...)` reads
     * (RECONCILE_CHUNK_SIZE at a time) rather than one per id — the "about
     * 12,000 queries per run" Important 4 names. Every chunk goes through
     * readChecked(), so a failure on any one of them stops the whole read
     * rather than silently returning a partial list.
     *
     * @return list<array<string,mixed>>
     */
    private function selectByIds(string $table, string $id_column, array $ids, string $columns, string $step): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if ($ids === []) {
            return [];
        }

        $rows = [];
        foreach (array_chunk($ids, self::RECONCILE_CHUNK_SIZE) as $chunk) {
            [$in_sql, $in_params] = $this->inClause($chunk, 'id');
            $rows = array_merge($rows, $this->readChecked(
                "SELECT {$columns} FROM {$table} WHERE {$id_column} IN ({$in_sql})",
                $step,
                $in_params
            ));
        }

        return $rows;
    }

    /** @param list<string> $problems */
    private function reportReadProblem(string $message, array &$problems): void
    {
        $sentence = "{$message}; nothing was changed.";
        $problems[] = $sentence;
        $this->hard_failures[] = $sentence;
    }

    /** @param list<string> $problems */
    private function reportReconcileWriteProblem(string $subject, array &$problems): void
    {
        $message = "{$subject} could not be updated to match its source and was left for next time.";
        $problems[] = $message;
        $this->hard_failures[] = $message;
    }

    /**
     * "19 desks, 2 rooms, 1,204 bookings, 3 new since last time." — desk and
     * room bookings counted together as "bookings". "N new" counts only
     * desks, rooms and bookings (Fix round 1 minor: the same things the
     * sentence itself names, never holidays or off-site days, which the
     * sentence never mentions either). "and nothing new since last time."
     * replaces the trailing clause when nothing new was found, but only on
     * a run that had something to compare against — had_previous false
     * (the very first run, nothing ever mapped before it) drops the clause
     * entirely rather than claiming there was a "last time" (Fix round 1
     * minor).
     */
    public static function summary(array $result): string
    {
        $total = $result['total'] ?? [];
        $added = $result['added'] ?? [];

        $desks    = (int) ($total['desk'] ?? 0);
        $rooms    = (int) ($total['room'] ?? 0);
        $bookings = (int) ($total['desk_booking'] ?? 0) + (int) ($total['room_booking'] ?? 0);
        $new      = (int) ($added['desk'] ?? 0) + (int) ($added['room'] ?? 0)
            + (int) ($added['desk_booking'] ?? 0) + (int) ($added['room_booking'] ?? 0);

        $sentence = number_format($desks) . ' ' . ($desks === 1 ? 'desk' : 'desks')
            . ', ' . number_format($rooms) . ' ' . ($rooms === 1 ? 'room' : 'rooms')
            . ', ' . number_format($bookings) . ' ' . ($bookings === 1 ? 'booking' : 'bookings');

        if ($new === 0) {
            return $sentence . (($result['had_previous'] ?? false) ? ', and nothing new since last time.' : '.');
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
     *
     * @param list<string> $problems
     */
    private function importDesks(array &$problems): int
    {
        $db = $this->core->db;
        $existing = $this->mappedOldIds('desk');
        $count = 0;

        foreach ($db->select('SELECT * FROM DeskReservations_desks') ?: [] as $row) {
            $old_id = (int) $row['DeskReservations_desks_id'];
            if (isset($existing[$old_id])) {
                continue;
            }

            $label = $this->sourceDeskLabel($row);

            $new_id = $this->claimedInsert('desk', $old_id, static function () use ($db, $row): array {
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

                return [$new_id, false];
            }, $problems, "Desk {$label}");

            if ($new_id === null) {
                continue;
            }

            $existing[$old_id] = $new_id;
            $count++;
        }

        return $count;
    }

    /**
     * Deskreservations_holidays rows into spaces_holidays, keeping
     * `deleted`; a date already there (by an admin typing it into Spaces
     * directly, or an earlier partial run) is mapped to the existing row
     * rather than making a second one — spaces_holidays is UNIQUE on date
     * — and recorded `adopted = 1` rather than 0, since the importer did
     * not create that row.
     *
     * @param list<string> $problems
     */
    private function importHolidays(array &$problems): int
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

            $new_id = $this->claimedInsert('holiday', $old_id, static function () use ($db, $date, $row): array {
                $found = $db->select(
                    'SELECT spaces_holidays_id FROM spaces_holidays WHERE date = :date',
                    ['date' => $date],
                    true
                );

                if ($found) {
                    return [(int) $found['spaces_holidays_id'], true];
                }

                $new_id = (int) $db->insert(
                    'INSERT INTO spaces_holidays (date, deleted) VALUES (:date, :deleted)',
                    ['date' => $date, 'deleted' => (int) ($row['deleted'] ?? 0)],
                    true
                );

                return [$new_id, false];
            }, $problems, 'The holiday for ' . self::chicagoDate($date));

            if ($new_id === null) {
                continue;
            }

            $existing[$old_id] = $new_id;
            $count++;
        }

        return $count;
    }

    /**
     * DeskReservations_offsite rows into spaces_offsite, same columns; a
     * (user_id, date) already there is mapped to it rather than making a
     * second one — spaces_offsite is UNIQUE on (user_id, date) — recorded
     * `adopted = 1`.
     *
     * @param list<string> $problems
     */
    private function importOffsite(array &$problems): int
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

            $new_id = $this->claimedInsert('offsite', $old_id, static function () use ($db, $user_id, $date, $row): array {
                $found = $db->select(
                    'SELECT spaces_offsite_id FROM spaces_offsite WHERE user_id = :user_id AND date = :date',
                    ['user_id' => $user_id, 'date' => $date],
                    true
                );

                if ($found) {
                    return [(int) $found['spaces_offsite_id'], true];
                }

                $new_id = (int) $db->insert(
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

                return [$new_id, false];
            }, $problems, 'The off-site day for ' . self::chicagoDate($date));

            if ($new_id === null) {
                continue;
            }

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
     * side-by-side check) — then slot_key NULL, status 'canceled', totaled
     * into one problem line per desk rather than one per row (Fix round 1
     * minor). google_event_id is the source's google_calendar_id, except a
     * stale `claim:` token (NULL); users_external_id 0 -> NULL; date_added
     * copied.
     *
     * @param list<string> $problems
     */
    private function importDeskBookings(array &$problems): int
    {
        $db = $this->core->db;
        $desk_map = $this->mappedOldIds('desk');
        $existing = $this->mappedOldIds('desk_booking');
        $count = 0;
        /** @var array<string,list<string>> desk label => the colliding dates */
        $collisions = [];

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
                $collisions[$this->deskLabel($new_desk_id)][] = $date;
            } else {
                $status = 'booked';
                $use_slot_key = $slot_key;
            }

            $google_calendar_id = $row['google_calendar_id'] ?? null;
            $event_id = ($google_calendar_id !== null && $google_calendar_id !== ''
                    && !str_starts_with((string) $google_calendar_id, DeskBookings::CLAIM_PREFIX))
                ? (string) $google_calendar_id
                : null;

            $label = $this->deskLabel($new_desk_id);

            $new_id = $this->claimedInsert('desk_booking', $old_id, static function () use (
                $db, $new_desk_id, $user_id, $submitter_id, $external_id, $starts_at, $ends_at, $status, $use_slot_key, $event_id, $row
            ): array {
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

                return [$new_id, false];
            }, $problems, "Desk {$label}'s booking for " . self::chicagoDate($date));

            if ($new_id === null) {
                continue;
            }

            $existing[$old_id] = $new_id;
            $count++;
        }

        foreach ($collisions as $label => $dates) {
            $problems[] = count($dates) === 1
                ? "Desk {$label}: the booking for " . self::chicagoDate($dates[0]) . ' was already held in Spaces, so it was imported as canceled.'
                : "Desk {$label}: " . count($dates) . ' bookings were already held in Spaces, so they were imported as canceled.';
        }

        return $count;
    }

    /**
     * assets rows of $room_type_id, deleted ones included, into spaces:
     * kind 'room', name = title, approval 'overnight' (Checkout's own
     * rule), google_calendar_id = $room_calendar ?: NULL, user_id and
     * deleted copied.
     *
     * @param list<string> $problems
     */
    private function importRooms(int $room_type_id, string $room_calendar, array &$problems): int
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

            $label = (string) ($row['title'] ?? '');

            $new_id = $this->claimedInsert('room', $old_id, static function () use ($db, $row, $calendar): array {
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

                return [$new_id, false];
            }, $problems, "Room {$label}");

            if ($new_id === null) {
                continue;
            }

            $existing[$old_id] = $new_id;
            $count++;
        }

        return $count;
    }

    /**
     * asset_checkout rows of every mapped room (not only the ones mapped
     * this run — a site that keeps choosing 'None' after an earlier run
     * already brought rooms in still gets their new bookings) that are
     * really bookings. `to_date IS NULL` OR `indefinite_lease = 1` marks an
     * owner assignment rather than a booking — AssetManager's
     * unassign_asset() ends one by setting to_date and leaving
     * indefinite_lease untouched at 1, so a row with a real to_date can
     * still be an assignment (Fix round 1 finding I1) — and is totaled into
     * one problem line per room rather than one per row (Fix round 1
     * minor). starts_at/ends_at from from_date/to_date, reason =
     * checkout_reason, user_id/users_external_id 0 -> NULL, google_event_id
     * = google_calendar_id (the same event, never a new one), approved_by =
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
        /** @var array<string,int> room label => how many owner assignments were left out */
        $owner_assignments = [];

        foreach ($db->select("SELECT * FROM asset_checkout WHERE assets_id IN ({$in_sql})", $in_params) ?: [] as $row) {
            $old_id = (int) $row['asset_checkout_id'];
            if (isset($existing[$old_id])) {
                continue;
            }

            $new_room_id = $room_map[(int) $row['assets_id']];

            $to_date_blank    = $row['to_date'] === null || (string) $row['to_date'] === '';
            $indefinite_lease = (int) ($row['indefinite_lease'] ?? 0) === 1;

            if ($to_date_blank || $indefinite_lease) {
                $label = $this->roomLabel($new_room_id);
                $owner_assignments[$label] = ($owner_assignments[$label] ?? 0) + 1;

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
            $label       = $this->roomLabel($new_room_id);

            $new_id = $this->claimedInsert('room_booking', $old_id, static function () use (
                $db, $new_room_id, $user_id, $external_id, $row, $status, $authorized, $deny_reason, $deleted
            ): array {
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

                return [$new_id, false];
            }, $problems, "The booking of {$label}");

            if ($new_id === null) {
                continue;
            }

            $existing[$old_id] = $new_id;
            $count++;
        }

        foreach ($owner_assignments as $label => $n) {
            $problems[] = "{$label}: {$n} owner assignment" . ($n === 1 ? ' left out.' : 's left out.');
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

    /**
     * The room type and calendar chosen, for next time's default — every
     * run, win or no new rooms. "None" is saved as ROOM_TYPE_NONE rather
     * than cleared, and the calendar's own "a choice was saved" flag is set
     * every time, blank or not (Fix round 1 finding I2).
     */
    private function saveChoice(?int $room_type_id, string $room_calendar): void
    {
        $core = $this->core;

        Settings::set($core, self::ROOM_TYPE_SETTING, $room_type_id !== null ? (string) $room_type_id : self::ROOM_TYPE_NONE);

        Settings::set($core, self::ROOM_CALENDAR_SET_SETTING, '1');
        $calendar = trim($room_calendar);
        Settings::set($core, self::ROOM_CALENDAR_SETTING, $calendar !== '' ? $calendar : null);
    }

    /** Map rows per source, after this run — new_id <= 0 (a claim nothing ever finished) never counts. */
    private function totals(): array
    {
        $db = $this->core->db;
        $out = [];

        foreach (self::SOURCES as $source) {
            $row = $db->select(
                'SELECT COUNT(*) AS n FROM spaces_import_map WHERE source = :source AND new_id > 0',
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
     * its own role for cars). That is all run() ever grants (Fix round 1,
     * finding I3, decided): [Spaces] User waits for Switchover's own Switch
     * (Task 15), which calls user_grantees() below to learn who gets it and
     * grants/records it itself. Every grant checks user_roles_lu first
     * (unique on user_id + user_roles_id since core 2.70.2), so a second
     * run grants nothing twice.
     *
     * @param list<string> $problems
     */
    private function grantRoles(array &$problems): int
    {
        $spaces_admin    = $this->roleId(Spaces::ROLE_ADMIN, 'Spaces');
        $spaces_approver = $this->roleId(Spaces::ROLE_APPROVER, 'Spaces');

        $dr_admin    = $this->roleId('[Desk Reservations] Admin', 'DeskReservations');
        $car_approve = $this->roleId('[Car & Room] Checkout Approver', 'Checkout');

        $granted = 0;

        if ($spaces_admin > 0 && $dr_admin > 0) {
            $granted += $this->grantHoldersOf($dr_admin, $spaces_admin, $problems);
        }

        if ($spaces_approver > 0 && $car_approve > 0) {
            $granted += $this->grantHoldersOf($car_approve, $spaces_approver, $problems);
        }

        return $granted;
    }

    /**
     * Everyone who would get [Spaces] User at Switch (Fix round 1, finding
     * I3, decided): holders of [Desk Reservations] User, [Desk
     * Reservations] Admin, [Car and Room] User and [Car & Room] Checkout
     * Approver, union with everyone who could open the live Desk
     * Reservations page(s). The importer itself never grants this role —
     * Switchover (Task 15) calls this, then grants and records each one
     * (source 'role_grant', same as grantOne() below) at Switch time.
     *
     * @return list<int>
     */
    public function user_grantees(): array
    {
        $dr_admin    = $this->roleId('[Desk Reservations] Admin', 'DeskReservations');
        $dr_user     = $this->roleId('[Desk Reservations] User', 'DeskReservations');
        $car_user    = $this->roleId('[Car and Room] User', 'Checkout');
        $car_approve = $this->roleId('[Car & Room] Checkout Approver', 'Checkout');

        $ids = [];

        foreach ([$dr_user, $dr_admin, $car_user, $car_approve] as $source_role) {
            if ($source_role <= 0) {
                continue;
            }

            foreach ($this->core->db->select(
                'SELECT DISTINCT user_id FROM user_roles_lu WHERE user_roles_id = :role',
                ['role' => $source_role]
            ) ?: [] as $row) {
                $ids[(int) $row['user_id']] = true;
            }
        }

        foreach ($this->oldPageUserIds() as $id) {
            $ids[$id] = true;
        }

        return array_keys($ids);
    }

    /**
     * Every user_id who could open a live, PUBLISHED Desk Reservations
     * page: the UNION of every core_pages row with module_id =
     * 'DeskReservations' AND deleted = 0 AND is_published = 1 (Fix round 1
     * finding I3: the old code read only one such page; Fix round 2 finding
     * N7: an unpublished page grants nobody, even one with blank roles,
     * which would otherwise read as "everyone") — a page with blank roles,
     * or roles holding '3' (Authenticated User), means every active,
     * not-deleted account; any other page means holders of each role id it
     * lists.
     *
     * @return list<int>
     */
    private function oldPageUserIds(): array
    {
        $db = $this->core->db;
        $ids = [];

        foreach ($db->select(
            "SELECT roles FROM core_pages WHERE module_id = 'DeskReservations' AND deleted = 0 AND is_published = 1"
        ) ?: [] as $page) {
            $raw = trim((string) ($page['roles'] ?? ''));
            $role_ids = array_values(array_filter(array_map('trim', explode(',', $raw)), static fn (string $v): bool => $v !== ''));

            if ($raw === '' || in_array('3', $role_ids, true)) {
                foreach ($db->select('SELECT user_id FROM user_registry WHERE active = 1 AND deleted = 0') ?: [] as $row) {
                    $ids[] = (int) $row['user_id'];
                }

                continue;
            }

            foreach ($role_ids as $role_id) {
                foreach ($db->select(
                    'SELECT DISTINCT user_id FROM user_roles_lu WHERE user_roles_id = :role',
                    ['role' => (int) $role_id]
                ) ?: [] as $row) {
                    $ids[] = (int) $row['user_id'];
                }
            }
        }

        return array_values(array_unique($ids));
    }

    /** @param list<string> $problems */
    private function grantHoldersOf(int $source_role_id, int $target_role_id, array &$problems): int
    {
        $granted = 0;

        foreach ($this->core->db->select(
            'SELECT DISTINCT user_id FROM user_roles_lu WHERE user_roles_id = :role',
            ['role' => $source_role_id]
        ) ?: [] as $row) {
            $granted += $this->grantOne((int) $row['user_id'], $target_role_id, $problems);
        }

        return $granted;
    }

    /**
     * Grants $role_id to $user_id unless already held — user_roles_lu is
     * unique; check before inserting — and records the grant in
     * spaces_import_map (source $source, defaulting to 'role_grant'; old_id
     * the new user_roles_lu row's own id, new_id the role id, adopted 0) in
     * the SAME transaction as the grant itself (Fix round 1 finding I3:
     * Switchover's rollback needs this to undo exactly what the importer
     * granted). Switchover (Task 15) reuses this with $source
     * 'role_grant_switch' for the [Spaces] User grants it makes at Switch,
     * so its own rollback can tell those apart from the importer's own
     * Admin/Approver grants and undo only its own. Counts only when the
     * grant's own insert AND its map row AND the commit all succeeded (Fix
     * round 2 finding N1: the map insert and the commit were both
     * unchecked) — any failure rolls the whole grant back, so a user never
     * ends up holding a role with no map row to undo it by.
     * begin_transaction() returning false reports once, same as
     * claimedInsert() (Fix round 2 finding N3), rather than silently
     * granting nothing.
     *
     * Important 4 (final review): the urlu_id insert failing and the map
     * insert/commit failing used to roll back silently, with no problem
     * line at all — a grant could fail and nobody would know. Both now
     * report a plain line and count as a hard failure, the same as a
     * claimedInsert() row that could not be brought in — Switchover reads
     * hardFailures() (this is the SAME Importer instance it calls
     * grantOne() through for its own Spaces User grants at Switch) to stop
     * before Step 2 rather than carry on over a grant that never happened.
     *
     * @param list<string> $problems
     */
    public function grantOne(int $user_id, int $role_id, array &$problems, string $source = 'role_grant'): int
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

        if (!$db->begin_transaction()) {
            $this->reportTransactionProblem($problems);

            return 0;
        }

        $urlu_id = (int) $db->insert(
            'INSERT INTO user_roles_lu (user_id, user_roles_id) VALUES (:user, :role)',
            ['user' => $user_id, 'role' => $role_id],
            true
        );

        if ($urlu_id <= 0) {
            $db->roll_back();
            $this->reportGrantProblem($user_id, $problems);

            return 0;
        }

        if (!$db->insert(
            'INSERT INTO spaces_import_map (source, old_id, new_id, imported_at, adopted) VALUES (:source, :old_id, :new_id, :at, 0)',
            ['source' => $source, 'old_id' => $urlu_id, 'new_id' => $role_id, 'at' => date('Y-m-d H:i:s')]
        ) || !$db->commit()) {
            $db->roll_back();
            $this->reportGrantProblem($user_id, $problems);

            return 0;
        }

        return 1;
    }

    /** @param list<string> $problems */
    private function reportGrantProblem(int $user_id, array &$problems): void
    {
        $message = "Could not grant a Spaces role to user #{$user_id}.";
        $problems[] = $message;
        $this->hard_failures[] = $message;
    }

    /**
     * A role's id, found by name AND app_owner (root CLAUDE.md, "Roles and
     * identity") — never by a literal id. Public so Switchover (Task 15)
     * can resolve [Spaces] User at Switch time without duplicating this
     * lookup.
     */
    public function roleId(string $name, string $owner): int
    {
        $row = $this->core->db->select(
            'SELECT user_roles_id FROM user_roles WHERE role_name = :name AND app_owner = :owner AND deleted = 0',
            ['name' => $name, 'owner' => $owner],
            true
        );

        return (int) ($row['user_roles_id'] ?? 0);
    }

    /* =====================================================================
     * THE ATOMIC CLAIM
     * ================================================================== */

    /**
     * Claims a map row for ($source, $old_id) and inserts (or finds/adopts)
     * its target row in ONE transaction (Fix round 1 finding C1), so a
     * crash or a genuine insert failure between the two can never leave an
     * orphan map row pointing at new_id 0 — either both happen, or neither
     * does and the row is left for the next run to try again.
     *
     * The claim is a placeholder row (new_id 0) inserted FIRST: its UNIQUE
     * (source, old_id) failing means this row is already claimed — by an
     * earlier successful run (filtered out by the caller's own $existing
     * check before this is ever reached), by another request racing this
     * one, or by a map row a past failure left behind at new_id 0. Fix
     * round 2 finding N1 tells these two apart rather than staying silent
     * either way: a row still sitting at new_id <= 0 is reported by
     * $subject as claimed by a run that never finished, so a stuck row is
     * never silent; a row the SELECT finds at new_id > 0 (another request
     * won the race properly, between the caller's own $existing check and
     * this claim) stays a silent skip, since nothing went wrong.
     *
     * $make() returns [new_id, adopted]; a new_id <= 0, or the UPDATE/commit
     * that records it failing (Fix round 2 finding N1 — both were
     * previously unchecked), rolls the whole claim back and reports
     * $subject (when given) rather than leaving a bad map row behind, so
     * the row is retried, not stuck, next time. $make() itself runs inside
     * a try/catch that rolls back before rethrowing (Fix round 2 finding
     * N3), so a thrown error never leaves the claim half-made.
     * begin_transaction() returning false reports one line, not one per
     * row (Fix round 2 finding N3).
     *
     * @param callable(): array{0:int,1:bool} $make
     * @param list<string> $problems
     */
    private function claimedInsert(string $source, int $old_id, callable $make, array &$problems, ?string $subject = null): ?int
    {
        $db = $this->core->db;

        if (!$db->begin_transaction()) {
            $this->reportTransactionProblem($problems);

            return null;
        }

        $claimed = $db->insert(
            'INSERT INTO spaces_import_map (source, old_id, new_id, imported_at, adopted) VALUES (:source, :old_id, 0, :at, 0)',
            ['source' => $source, 'old_id' => $old_id, 'at' => date('Y-m-d H:i:s')]
        );

        if (!$claimed) {
            $db->roll_back();

            if ($subject !== null) {
                $stuck = $db->select(
                    'SELECT new_id FROM spaces_import_map WHERE source = :source AND old_id = :old_id',
                    ['source' => $source, 'old_id' => $old_id],
                    true
                );

                if ($stuck && (int) $stuck['new_id'] <= 0) {
                    $message = "{$subject} was claimed by an earlier run that never finished.";
                    $problems[] = $message;
                    $this->hard_failures[] = $message;
                }
            }

            return null;
        }

        try {
            [$new_id, $adopted] = $make();
        } catch (\Throwable $e) {
            $db->roll_back();

            throw $e;
        }

        $new_id = (int) $new_id;

        if ($new_id <= 0) {
            $db->roll_back();

            if ($subject !== null) {
                $message = "{$subject} could not be brought in and was left for next time.";
                $problems[] = $message;
                $this->hard_failures[] = $message;
            }

            return null;
        }

        if (!$db->update(
            'UPDATE spaces_import_map SET new_id = :new_id, adopted = :adopted WHERE source = :source AND old_id = :old_id',
            ['new_id' => $new_id, 'adopted' => $adopted ? 1 : 0, 'source' => $source, 'old_id' => $old_id]
        ) || !$db->commit()) {
            $db->roll_back();

            if ($subject !== null) {
                $message = "{$subject} could not be brought in and was left for next time.";
                $problems[] = $message;
                $this->hard_failures[] = $message;
            }

            return null;
        }

        return $new_id;
    }

    /**
     * One problem line for a begin_transaction() failure, added at most
     * once per run (Fix round 2 finding N3) rather than once per row —
     * and a hard failure (Important 4, final review): nothing changed,
     * which is exactly what must stop Switch before Step 2.
     */
    private function reportTransactionProblem(array &$problems): void
    {
        $message = 'the import could not start a transaction; nothing was changed.';

        if (!in_array($message, $problems, true)) {
            $problems[] = $message;
        }
        if (!in_array($message, $this->hard_failures, true)) {
            $this->hard_failures[] = $message;
        }
    }

    /* =====================================================================
     * SMALL HELPERS
     * ================================================================== */

    /**
     * @return array<int,int> old_id => new_id, for every row already
     *     copied in for $source — a new_id <= 0 (a claim nothing ever
     *     finished) is never included, so it reads as "not yet imported"
     *     everywhere this is used (Fix round 1 finding C1).
     */
    private function mappedOldIds(string $source): array
    {
        $rows = $this->core->db->select(
            'SELECT old_id, new_id FROM spaces_import_map WHERE source = :source',
            ['source' => $source]
        ) ?: [];

        $map = [];
        foreach ($rows as $row) {
            $new_id = (int) $row['new_id'];
            if ($new_id <= 0) {
                continue;
            }
            $map[(int) $row['old_id']] = $new_id;
        }

        return $map;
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

    /** The same label deskLabel() would give, read straight off the SOURCE row — for a desk that failed to insert and so has no spaces row yet. */
    private function sourceDeskLabel(array $row): string
    {
        return trim((string) ($row['room_number'] ?? '') . '-' . (string) ($row['desk_number'] ?? ''), '-');
    }

    private function roomLabel(int $spaces_id): string
    {
        $row = $this->core->db->select('SELECT name FROM spaces WHERE spaces_id = :id', ['id' => $spaces_id], true);
        $name = trim((string) ($row['name'] ?? ''));

        return $name !== '' ? $name : "#{$spaces_id}";
    }

    /** A date, Chicago style: "December 5, 2026" — full month name, no leading zero. */
    private static function chicagoDate(string $date): string
    {
        $time = strtotime($date);

        return $time === false ? $date : date('F j, Y', $time);
    }
}
