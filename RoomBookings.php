<?php
declare(strict_types=0);

namespace estuaries_modules\Spaces;

use estuaries\Core;
use estuaries\DB;

/**
 * Room windows: parsing a window, the overlap rule, the claim, approval,
 * cancel and move — what Checkout did for conference rooms (free_rooms(),
 * bookings_between(), book_room(), move_room_booking(),
 * release_room_booking(), requires_auth, create_title()).
 *
 * A room booking is a spaces_bookings row for a kind = 'room' space running
 * from starts_at to ends_at (site-local 'Y-m-d H:i:s', on the quarter hour).
 * It HOLDS the room while its status is 'booked' or 'pending' (LIVE) and it
 * is not deleted; slot_key is always NULL (that is a desk day's).
 *
 * Two bookings clash when they overlap: starts_at < other's ends_at AND
 * ends_at > other's starts_at. Back to back (one ends at ten, the next
 * starts at ten) does not clash.
 *
 * The race. A desk day has a UNIQUE slot_key; a time window cannot. So
 * every write that can make two live bookings overlap — book(), move(),
 * approve() — runs in a short transaction that first LOCKS THE ROOM'S ROW
 * (`UPDATE spaces SET spaces_id = spaces_id WHERE spaces_id = :id`: InnoDB
 * takes the row lock on a matched row whether or not anything changes;
 * SQLite takes its write lock). A second request for the same room waits
 * on that UPDATE until the first commits, and its busy() then sees the
 * first's row (InnoDB's REPEATABLE READ snapshot starts at the first
 * plain read, which comes after the lock). Portable SQL, no FOR UPDATE,
 * and the SQLite harness runs the very same path.
 *
 * The transaction commits BEFORE any Google call: the committed row (its
 * google_event_id a claim token) holds the room while Google runs, and a
 * refusal then cancels it. claim_wins() stays as a second guard: of two
 * live overlapping bookings the smaller id keeps the room.
 *
 * None of these may run inside a caller's own transaction (DB has no
 * nesting): when begin_transaction() says one is already open, the write
 * is refused with "try again" rather than committing the caller's work.
 *
 * Every calendar call goes through the Calendar seam with the room's own
 * google_calendar_id (NULL or '' = no calendar: bookings save with no
 * event). Who may book which room is the caller's to decide (Access, or
 * RoomApi's caller); this class applies the rules that hold for anyone.
 *
 * Never a request handler.
 */
final class RoomBookings
{
    /** Never a request handler. */
    public const REQUEST_METHODS = [];

    public const STEP_MINUTES = 15;

    public const MAX_DAYS = 30;

    /** Statuses that hold a room. */
    public const LIVE = ['booked', 'pending'];

    /** What a claim carries in google_event_id until its event is made (as DeskBookings::CLAIM_PREFIX). */
    public const CLAIM_PREFIX = 'claim:';

    public const MSG_STEP     = 'Pick a start and end time on the quarter hour.';
    public const MSG_ORDER    = 'The end has to come after the start.';
    public const MSG_TOO_LONG = 'A room can be booked for up to 30 days at a time.';
    public const MSG_NO_ROOM  = 'That room could not be found. Reload the page and try again.';
    public const MSG_GOOGLE   = 'The room calendar did not respond, so nothing was booked. Try again in a minute.';
    public const MSG_RETRY    = 'The room could not be booked just now, so nothing was booked. Try again in a minute.';

    /** "status IN ('booked','pending') AND deleted = 0 AND slot_key IS NULL", for a table aliased b. */
    private const LIVE_SQL = "b.status IN ('booked', 'pending') AND b.deleted = 0 AND b.slot_key IS NULL";

    private Core $core;

    private DB $db;

    private Calendar $calendar;

    private Inventory $inventory;

    public function __construct(Core $core, Calendar $calendar, Inventory $inventory)
    {
        $this->core      = $core;
        $this->db        = $core->db;
        $this->calendar  = $calendar;
        $this->inventory = $inventory;
    }

    /**
     * A window from the booking form's four fields: both dates Y-m-d, both
     * times H:i on the quarter hour, the end after the start, no longer than
     * MAX_DAYS. Site-local 'Y-m-d H:i:s' on success.
     *
     * @return array{ok:bool, from?:string, to?:string, message?:string}
     */
    public static function window(string $date_from, string $time_from, string $date_to, string $time_to): array
    {
        $from = self::moment(trim($date_from), trim($time_from));
        $to   = self::moment(trim($date_to), trim($time_to));

        if ($from === null || $to === null) {
            return ['ok' => false, 'message' => self::MSG_STEP];
        }

        if ($to <= $from) {
            return ['ok' => false, 'message' => self::MSG_ORDER];
        }

        if ($to > $from->modify('+' . self::MAX_DAYS . ' days')) {
            return ['ok' => false, 'message' => self::MSG_TOO_LONG];
        }

        return ['ok' => true, 'from' => $from->format('Y-m-d H:i:s'), 'to' => $to->format('Y-m-d H:i:s')];
    }

    /** A real Y-m-d date and an H:i time on the quarter hour, or null. */
    private static function moment(string $date, string $time): ?\DateTimeImmutable
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !preg_match('/^([01]\d|2[0-3]):(\d{2})$/', $time, $m)) {
            return null;
        }

        if ((int) $m[2] % self::STEP_MINUTES !== 0) {
            return null;
        }

        $at = \DateTimeImmutable::createFromFormat('!Y-m-d H:i', $date . ' ' . $time);

        //createFromFormat rolls 2026-02-30 over to March; a date that does not
        //come back as itself was never a date.
        if ($at === false || $at->format('Y-m-d H:i') !== $date . ' ' . $time) {
            return null;
        }

        return $at;
    }

    /**
     * Whether a window on a room with this approval setting waits for an
     * approver. 'overnight' (Checkout's requires_auth) = the window crosses
     * midnight: date(from) !== date(to - 1 second), so a booking that ends
     * at midnight is still a same-day booking.
     */
    public static function needs_approval(string $approval, string $from, string $to): bool
    {
        if ($approval === 'always') {
            return true;
        }

        if ($approval === 'overnight') {
            return date('Y-m-d', strtotime($from)) !== date('Y-m-d', strtotime($to) - 1);
        }

        return false;
    }

    /**
     * Live bookings of these rooms overlapping [from, to):
     * starts_at < :to AND ends_at > :from. Back to back does not clash.
     * $except_id leaves one booking out (a move does not clash with itself).
     *
     * @return list<array<string,mixed>>
     */
    public function busy(array $spaces_ids, string $from, string $to, int $except_id = 0): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $spaces_ids), static fn ($i) => $i > 0)));

        if ($ids === []) {
            return [];
        }

        $bind = ['from_at' => $from, 'to_at' => $to, 'except_id' => $except_id];
        $in   = [];
        foreach ($ids as $n => $id) {
            $in[]               = ':room' . $n;
            $bind['room' . $n]  = $id;
        }

        return $this->db->select(
            'SELECT b.spaces_bookings_id, b.spaces_id, b.user_id, b.users_external_id, b.submitter_user_id,
                    b.starts_at, b.ends_at, b.status, b.reason
               FROM spaces_bookings b
              WHERE b.spaces_id IN (' . implode(', ', $in) . ')
                AND ' . self::LIVE_SQL . '
                AND b.spaces_bookings_id <> :except_id
                AND b.starts_at < :to_at
                AND b.ends_at > :from_at
              ORDER BY b.starts_at, b.spaces_bookings_id',
            $bind
        ) ?: [];
    }

    /**
     * The claim is ours unless a live overlapping booking of the same room
     * has a SMALLER id (see the class comment).
     */
    public function claim_wins(int $spaces_bookings_id, int $spaces_id, string $from, string $to): bool
    {
        $row = $this->db->select(
            'SELECT COUNT(*) AS c FROM spaces_bookings b
              WHERE b.spaces_id = :room
                AND ' . self::LIVE_SQL . '
                AND b.spaces_bookings_id < :id
                AND b.starts_at < :to_at
                AND b.ends_at > :from_at',
            ['room' => $spaces_id, 'id' => $spaces_bookings_id, 'to_at' => $to, 'from_at' => $from],
            true
        );

        return (int) ($row['c'] ?? 0) === 0;
    }

    /**
     * Book a room for a window: refused when it is not a live room or when
     * anything live overlaps; 'pending' when the room's approval setting
     * asks for it (unless $skip_approval: an approver booking), else
     * 'booked'. Then the claim, then the event on the room's calendar.
     *
     * $who is ['user_id' => ?int, 'users_external_id' => ?int]; a guest's
     * booking stores user_id NULL and names its submitter.
     *
     * @return array{ok:bool, id?:int, status?:string, message?:string}
     */
    public function book(array $room, array $who, int $submitter, string $from, string $to, string $reason, bool $skip_approval = false): array
    {
        //window() is the form's check; this one holds for every caller,
        //RoomApi's included.
        $shape = self::shape_problem($from, $to);
        if ($shape !== null) {
            return ['ok' => false, 'message' => $shape];
        }

        $spaces_id = (int) ($room['spaces_id'] ?? 0);
        //The row as saved, not as handed in: a stale screen can carry a room
        //that has since been removed or had its approval changed.
        $room = $spaces_id > 0 ? $this->inventory->live($spaces_id) : null;

        if ($room === null || ($room['kind'] ?? '') !== 'room') {
            return ['ok' => false, 'message' => self::MSG_NO_ROOM];
        }

        $taken = Inventory::label($room) . ' is booked for some of that time. Pick another room or other times.';

        $user     = (int) ($who['user_id'] ?? 0);
        $external = (int) ($who['users_external_id'] ?? 0);
        $status   = self::needs_approval((string) ($room['approval'] ?? 'never'), $from, $to) && !$skip_approval ? 'pending' : 'booked';
        $token    = self::CLAIM_PREFIX . bin2hex(random_bytes(8));

        //Under the room's lock: the check and the insert are one step, so a
        //second request for this room waits here and then sees this row.
        if (!$this->lock_room($spaces_id)) {
            return ['ok' => false, 'message' => self::MSG_RETRY];
        }

        if ($this->busy([$spaces_id], $from, $to) !== []) {
            $this->db->roll_back();

            return ['ok' => false, 'message' => $taken];
        }

        $id = (int) $this->db->insert(
            "INSERT INTO spaces_bookings
                    (spaces_id, submitter_user_id, user_id, users_external_id, starts_at, ends_at, reason, status, slot_key, google_event_id, date_added)
             VALUES (:spaces_id, :submitter, :user_id, :users_external_id, :starts_at, :ends_at, :reason, :status, NULL, :token, NOW())",
            [
                'spaces_id'         => $spaces_id,
                'submitter'         => $submitter,
                'user_id'           => $external > 0 ? null : ($user > 0 ? $user : null),
                'users_external_id' => $external > 0 ? $external : null,
                'starts_at'         => $from,
                'ends_at'           => $to,
                'reason'            => $reason,
                'status'            => $status,
                'token'             => $token,
            ],
            true
        );

        //The second guard: of two live overlapping bookings the smaller id
        //keeps the room (a row written outside this lock — an import, a
        //hand edit — still cannot make two).
        if ($id <= 0 || !$this->claim_wins($id, $spaces_id, $from, $to)) {
            $this->db->roll_back();

            return ['ok' => false, 'message' => $id <= 0 ? self::MSG_RETRY : $taken];
        }

        //Committed before Google is asked: the claim holds the room meanwhile.
        if (!$this->db->commit()) {
            $this->db->roll_back();

            return ['ok' => false, 'message' => self::MSG_RETRY];
        }

        $row   = $this->get($id) ?? [];
        $event = $this->calendar->create($this->calendar_of($room), $this->title($row), $from, $to, $reason, false);

        if ($event === false) {
            $this->set_canceled($id);

            return ['ok' => false, 'message' => self::MSG_GOOGLE];
        }

        $this->attach_event($id, $event);

        return ['ok' => true, 'id' => $id, 'status' => $status];
    }

    /**
     * The claim's calendar event, in place of its token. '' (no calendar:
     * the booking has no event) is stored as NULL.
     */
    public function attach_event(int $spaces_bookings_id, string $event_id): bool
    {
        return (bool) $this->db->update(
            'UPDATE spaces_bookings SET google_event_id = :event WHERE spaces_bookings_id = :id',
            ['event' => $event_id === '' ? null : $event_id, 'id' => $spaces_bookings_id]
        );
    }

    /**
     * One room booking, any status, joined with its room's name, kind,
     * approval and google_calendar_id. Null for no such row, or a desk day.
     */
    public function get(int $spaces_bookings_id): ?array
    {
        $row = $this->db->select(
            "SELECT b.*, s.name, s.kind, s.approval, s.google_calendar_id, s.deleted AS room_deleted
               FROM spaces_bookings b
               JOIN spaces s ON s.spaces_id = b.spaces_id
              WHERE b.spaces_bookings_id = :id AND s.kind = 'room'",
            ['id' => $spaces_bookings_id],
            true
        );

        return empty($row['spaces_bookings_id']) ? null : $row;
    }

    /**
     * Cancel a live room booking: its calendar event first, then the row
     * (canceled). When the calendar refuses, nothing changes and the answer
     * is false — a booking still on the room's calendar must still show
     * here (the desk rule). Not live, or no such booking: false.
     */
    public function cancel(int $spaces_bookings_id): bool
    {
        $row = $this->live_row($spaces_bookings_id);

        if ($row === null) {
            return false;
        }

        if (!$this->calendar->delete($this->calendar_of($row), (string) ($row['google_event_id'] ?? ''))) {
            return false;
        }

        return $this->set_canceled($spaces_bookings_id);
    }

    /**
     * Free the room whatever the calendar says — the path Meetings takes
     * (RoomApi::release_booking(); none of its callers reads the answer, so a
     * refusal there would leave a room held for a meeting that no longer
     * wants it). The event is asked to go first; one the calendar refuses is
     * logged as orphaned (DeskBookings::release_claim()'s pattern) and the
     * row is canceled anyway. The person-facing cancel() keeps the strict
     * rule. Not live, or no such booking: false.
     */
    public function release(int $spaces_bookings_id): bool
    {
        $row = $this->live_row($spaces_bookings_id);

        if ($row === null) {
            return false;
        }

        $event = (string) ($row['google_event_id'] ?? '');

        if (!$this->calendar->delete($this->calendar_of($row), $event)) {
            $this->core->logger(serialize([
                'Spaces'                  => 'release',
                'orphaned_calendar_event' => $event,
            ]));
        }

        return $this->set_canceled($spaces_bookings_id);
    }

    /**
     * Move a live booking to a new window. Under the room's lock: no OTHER
     * live booking of the room may overlap the new window, then the new
     * times are written and committed — so a move never lands on a rival.
     * Then the event moves; a calendar that refuses keeps the move (the
     * room is what the database says) and the stale event is logged.
     */
    public function move(int $spaces_bookings_id, string $from, string $to): bool
    {
        if (self::shape_problem($from, $to) !== null) {
            return false;
        }

        $row = $this->live_row($spaces_bookings_id);

        if ($row === null) {
            return false;
        }

        $spaces_id = (int) $row['spaces_id'];

        if (!$this->lock_room($spaces_id)) {
            return false;
        }

        //Re-read under the lock: canceled or moved meanwhile is not ours to move.
        $row = $this->live_row($spaces_bookings_id);

        if ($row === null || $this->busy([$spaces_id], $from, $to, $spaces_bookings_id) !== []) {
            $this->db->roll_back();

            return false;
        }

        if (!$this->db->update(
            'UPDATE spaces_bookings SET starts_at = :from_at, ends_at = :to_at WHERE spaces_bookings_id = :id',
            ['from_at' => $from, 'to_at' => $to, 'id' => $spaces_bookings_id]
        ) || !$this->db->commit()) {
            $this->db->roll_back();

            return false;
        }

        $moved = ['starts_at' => $from, 'ends_at' => $to] + $row;

        if (!$this->calendar->update(
            $this->calendar_of($row),
            $this->event_of($row),
            $this->title($moved),
            $from,
            $to,
            (string) ($row['reason'] ?? ''),
            false
        )) {
            $this->core->logger(serialize([
                'Spaces'           => 'move',
                'stale_event_time' => (string) ($row['google_event_id'] ?? ''),
            ]));
        }

        return true;
    }

    /**
     * pending → booked, naming the approver. Under the room's lock, and
     * refused while another live booking overlaps it (approving would make
     * two; deny one of them). The event loses its "(pending approval)"; a
     * calendar that does not take the new title is logged rather than
     * undoing the approval — the room was already held on it.
     */
    public function approve(int $spaces_bookings_id, int $approver): bool
    {
        $row = $this->get($spaces_bookings_id);

        if ($row === null || !$this->lock_room((int) $row['spaces_id'])) {
            return false;
        }

        $row = $this->get($spaces_bookings_id);

        if ($row === null || ($row['status'] ?? '') !== 'pending' || (int) ($row['deleted'] ?? 0) !== 0
            || $this->busy([(int) $row['spaces_id']], (string) $row['starts_at'], (string) $row['ends_at'], $spaces_bookings_id) !== []) {
            $this->db->roll_back();

            return false;
        }

        if (!$this->db->update(
            "UPDATE spaces_bookings SET status = 'booked', approved_by = :approver
              WHERE spaces_bookings_id = :id AND status = 'pending'",
            ['approver' => $approver, 'id' => $spaces_bookings_id]
        ) || !$this->db->commit()) {
            $this->db->roll_back();

            return false;
        }

        $row['status'] = 'booked';

        if (!$this->calendar->update(
            $this->calendar_of($row),
            $this->event_of($row),
            $this->title($row),
            (string) $row['starts_at'],
            (string) $row['ends_at'],
            (string) ($row['reason'] ?? ''),
            false
        )) {
            $this->core->logger(serialize([
                'Spaces'           => 'approve',
                'stale_event_title' => (string) ($row['google_event_id'] ?? ''),
            ]));
        }

        return true;
    }

    /**
     * pending → denied, with the reason and who denied it; the event is
     * deleted first, and a calendar that refuses leaves it pending (the
     * cancel rule).
     */
    public function deny(int $spaces_bookings_id, int $approver, string $reason): bool
    {
        $row = $this->get($spaces_bookings_id);

        if ($row === null || ($row['status'] ?? '') !== 'pending' || (int) ($row['deleted'] ?? 0) !== 0) {
            return false;
        }

        if (!$this->calendar->delete($this->calendar_of($row), (string) ($row['google_event_id'] ?? ''))) {
            return false;
        }

        return (bool) $this->db->update(
            "UPDATE spaces_bookings SET status = 'denied', deny_reason = :reason, approved_by = :approver, google_event_id = NULL
              WHERE spaces_bookings_id = :id AND status = 'pending'",
            ['reason' => $reason, 'approver' => $approver, 'id' => $spaces_bookings_id]
        );
    }

    /**
     * Every pending room booking, oldest start first, each with its room's
     * name and `clashes`: how many other live bookings of that room overlap
     * it (another pending one, or a booking an approver made over it).
     *
     * @return list<array>
     */
    public function pending(): array
    {
        $rows = $this->db->select(
            "SELECT b.*, s.name, s.approval, s.google_calendar_id
               FROM spaces_bookings b
               JOIN spaces s ON s.spaces_id = b.spaces_id
              WHERE b.status = 'pending' AND b.deleted = 0 AND b.slot_key IS NULL AND s.kind = 'room'
              ORDER BY b.starts_at, b.spaces_bookings_id"
        ) ?: [];

        foreach ($rows as &$r) {
            $r['clashes'] = count($this->busy(
                [(int) $r['spaces_id']],
                (string) $r['starts_at'],
                (string) $r['ends_at'],
                (int) $r['spaces_bookings_id']
            ));
        }
        unset($r);

        return $rows;
    }

    /**
     * That day's live bookings of each room — every booking overlapping
     * {date} 00:00 to {date + 1} 00:00 — for the Rooms screen. Every room
     * asked about is a key, with [] when nothing is booked.
     *
     * @return array<int, list<array>>
     */
    public function day(array $spaces_ids, string $date): array
    {
        [$start, $end] = DeskBookings::day_bounds($date);

        $out = [];
        foreach ($spaces_ids as $id) {
            if ((int) $id > 0) {
                $out[(int) $id] = [];
            }
        }

        foreach ($this->busy(array_keys($out), $start, $end) as $b) {
            $out[(int) $b['spaces_id']][] = $b;
        }

        return $out;
    }

    /**
     * Live room bookings still to finish (ends_at after $now), soonest first:
     * this person's own, and the guests they booked. Each row carries the
     * room's name and, for a guest, the guest's name; strings are as stored
     * (templates autoescape).
     *
     * @return array{rows: list<array>, more: bool}
     */
    public function upcoming(int $user_id, int $limit = 8, ?string $now = null): array
    {
        if ($user_id <= 0) {
            return ['rows' => [], 'more' => false];
        }

        $now = $now ?? date('Y-m-d H:i:s');

        //LIMIT cannot be bound; it is an int this method was handed. One more
        //than shown, to know whether there are more.
        $rows = $this->db->select(
            "SELECT b.spaces_bookings_id, b.spaces_id, b.user_id, b.users_external_id, b.submitter_user_id,
                    b.starts_at, b.ends_at, b.status, b.reason, s.name
               FROM spaces_bookings b
               JOIN spaces s ON s.spaces_id = b.spaces_id
              WHERE " . self::LIVE_SQL . " AND s.kind = 'room'
                AND b.ends_at > :now
                AND (b.user_id = :me OR (b.users_external_id > 0 AND b.submitter_user_id = :booker))
              ORDER BY b.starts_at, b.spaces_bookings_id
              LIMIT " . (max(0, $limit) + 1),
            ['now' => $now, 'me' => $user_id, 'booker' => $user_id]
        ) ?: [];

        $more = count($rows) > $limit;
        $out  = [];

        foreach (array_slice($rows, 0, $limit) as $r) {
            $external = (int) ($r['users_external_id'] ?? 0);
            $r['guest'] = $external > 0 ? $this->guest_name($external) : '';
            $out[]      = $r;
        }

        return ['rows' => $out, 'more' => $more];
    }

    /**
     * The calendar event's title, Checkout's create_title(): "{name} has
     * {room}", and " (pending approval)" while pending. Staff are "First
     * Last"; a guest is their own name marked "(guest)", as on desk events
     * (Kevin, 2026-12-03): "Jane Doe (guest) has Chesapeake Room".
     */
    public function title(array $booking): string
    {
        $room = (string) ($booking['name'] ?? '');
        if ($room === '' && !empty($booking['spaces_id'])) {
            $room = (string) ($this->inventory->get((int) $booking['spaces_id'])['name'] ?? '');
        }

        $external = (int) ($booking['users_external_id'] ?? 0);

        if ($external > 0) {
            $name = $this->guest_name($external);
            $who  = ($name !== '' ? $name : 'Someone') . ' (guest)';
        } else {
            $user = (int) ($booking['user_id'] ?? 0);
            $row  = $user > 0 ? $this->db->select('SELECT user_first, user_last FROM users WHERE user_id = :id', ['id' => $user], true) : [];
            $name = trim(($row['user_first'] ?? '') . ' ' . ($row['user_last'] ?? ''));
            $who  = $name !== '' ? $name : 'Someone';
        }

        $title = $who . ' has ' . $room;

        if (($booking['status'] ?? '') === 'pending') {
            $title .= ' (pending approval)';
        }

        return $title;
    }

    /* --------------------------------------------------------------- inside */

    /** A live room booking (booked or pending, not deleted), joined; null otherwise. */
    private function live_row(int $spaces_bookings_id): ?array
    {
        $row = $this->get($spaces_bookings_id);

        if ($row === null || !in_array($row['status'] ?? '', self::LIVE, true) || (int) ($row['deleted'] ?? 0) !== 0) {
            return null;
        }

        return $row;
    }

    private function set_canceled(int $spaces_bookings_id): bool
    {
        return (bool) $this->db->update(
            "UPDATE spaces_bookings SET status = 'canceled', google_event_id = NULL WHERE spaces_bookings_id = :id",
            ['id' => $spaces_bookings_id]
        );
    }

    /**
     * Open a transaction and lock the room's row in it (see the class
     * comment). False — nothing open, nothing locked — when the caller
     * already has a transaction open, or the lock could not be had (a lock
     * wait that timed out; on SQLite, another connection writing).
     */
    private function lock_room(int $spaces_id): bool
    {
        if (!$this->db->begin_transaction()) {
            return false;
        }

        if (!$this->db->update('UPDATE spaces SET spaces_id = spaces_id WHERE spaces_id = :id', ['id' => $spaces_id])) {
            $this->db->roll_back();

            return false;
        }

        return true;
    }

    /**
     * What window() refuses about a window's shape that every caller must
     * respect: the end after the start, and no longer than MAX_DAYS. Null
     * when it is fine. (The quarter-hour step is the form's rule; RoomApi's
     * callers hand over whole minutes of their own.)
     */
    private static function shape_problem(string $from, string $to): ?string
    {
        $f = strtotime($from);
        $t = strtotime($to);

        if ($f === false || $t === false || $t <= $f) {
            return self::MSG_ORDER;
        }

        if ((new \DateTimeImmutable($to)) > (new \DateTimeImmutable($from))->modify('+' . self::MAX_DAYS . ' days')) {
            return self::MSG_TOO_LONG;
        }

        return null;
    }

    /** The room's own calendar, '' for none. */
    private function calendar_of(array $room_or_booking): string
    {
        return trim((string) ($room_or_booking['google_calendar_id'] ?? ''));
    }

    /** The booking's event id; '' for none and for a claim that never got one (nothing to update). */
    private function event_of(array $booking): string
    {
        $event = (string) ($booking['google_event_id'] ?? '');

        return str_starts_with($event, self::CLAIM_PREFIX) ? '' : $event;
    }

    private function guest_name(int $users_external_id): string
    {
        $row = $this->db->select('SELECT username FROM users_external WHERE users_external_id = :id', ['id' => $users_external_id], true);

        return trim((string) ($row['username'] ?? ''));
    }
}
