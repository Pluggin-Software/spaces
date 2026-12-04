<?php
declare(strict_types=0);

namespace estuaries_modules\Spaces;

use estuaries\Core;
use estuaries\DB;

/**
 * Desk days: the booking rules, the first-come claim, cancel, the upcoming
 * list and the holiday wipe — moved from Desk Reservations
 * (booking_refusal(), claim_desk(), release_claim(), delete() +
 * get_reservation(), create_title(), upcoming_bookings(), clear_holiday()).
 *
 * A desk booking is a spaces_bookings row for a kind = 'desk' space running
 * from {date} 00:00:00 to {date + 1} 00:00:00 (day_bounds()). It is LIVE
 * while slot_key ("{spaces_id}:{date}") is set: the UNIQUE index on slot_key
 * is what makes a claim first-come, and canceling a booking clears slot_key
 * (rather than deleting the row) so the day can be booked again while the
 * history stays. "A live desk booking" is read everywhere here as
 * `slot_key IS NOT NULL`; a room booking never has one.
 *
 * Every calendar call goes through the Calendar seam with the desk calendar
 * this was built with ('' = no calendar: bookings are saved with no event).
 * Who may book is the caller's to decide (Spaces::add_desk_booking() asks
 * Access); this class applies the rules that hold whoever is asking.
 *
 * Never a request handler.
 */
final class DeskBookings
{
    /** Never a request handler. */
    public const REQUEST_METHODS = [];

    /**
     * What a claim carries in google_event_id until its event is made: a
     * booking whose request died in between names no real event, and
     * Calendar::delete() is never asked to remove one.
     */
    public const CLAIM_PREFIX = 'claim:';

    private Core $core;

    private DB $db;

    private Calendar $calendar;

    private Inventory $inventory;

    private Holidays $holidays;

    private string $calendar_id;

    /** @var array<string,string> names looked up this request */
    private array $names = [];

    public function __construct(Core $core, Calendar $calendar, Inventory $inventory, Holidays $holidays, string $calendar_id)
    {
        $this->core        = $core;
        $this->db          = $core->db;
        $this->calendar    = $calendar;
        $this->inventory   = $inventory;
        $this->holidays    = $holidays;
        $this->calendar_id = $calendar_id;
    }

    /**
     * A desk day as starts_at/ends_at: midnight to the next midnight,
     * site-local.
     *
     * @return array{0:string,1:string}
     */
    public static function day_bounds(string $date): array
    {
        $next = date('Y-m-d', strtotime($date . ' +1 day'));

        return [$date . ' 00:00:00', $next . ' 00:00:00'];
    }

    /** What makes a desk day first-come: "{spaces_id}:{date}", UNIQUE in spaces_bookings. */
    public static function slot_key(int $spaces_id, string $date): string
    {
        return $spaces_id . ':' . $date;
    }

    /**
     * Every live desk booking from $from through $through (Y-m-d, both
     * included), oldest booking first within a day — so of two rows on one
     * desk (history from before the UNIQUE slot), the one booked first is
     * the one shown. Rows that belong to nobody (no person, no guest, no
     * submitter) stay hidden, as Desk Reservations' day panel hid them.
     *
     * @return list<array{spaces_bookings_id:int, spaces_id:int, user_id:?int, users_external_id:?int, submitter_user_id:int, date:string}>
     */
    public function between(string $from, string $through): array
    {
        [$start] = self::day_bounds($from);
        [, $end] = self::day_bounds($through);

        $rows = $this->db->select(
            'SELECT spaces_bookings_id, spaces_id, user_id, users_external_id, submitter_user_id, starts_at
               FROM spaces_bookings
              WHERE slot_key IS NOT NULL
                AND starts_at >= :start AND starts_at < :end
                AND (user_id > 0 OR users_external_id > 0 OR submitter_user_id > 0)
              ORDER BY starts_at, spaces_bookings_id',
            ['start' => $start, 'end' => $end]
        ) ?: [];

        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                'spaces_bookings_id' => (int) $r['spaces_bookings_id'],
                'spaces_id'          => (int) $r['spaces_id'],
                'user_id'            => $r['user_id'] !== null ? (int) $r['user_id'] : null,
                'users_external_id'  => $r['users_external_id'] !== null ? (int) $r['users_external_id'] : null,
                'submitter_user_id'  => (int) $r['submitter_user_id'],
                'date'               => substr((string) $r['starts_at'], 0, 10),
            ];
        }

        return $out;
    }

    /**
     * This person's live desk bookings that day, each with its desk's
     * room_number, desk_number and can_reserve_whole_office. A guest is
     * matched by users_external_id, staff by user_id; neither is nobody,
     * and nobody holds nothing.
     *
     * @param array{user_id?:?int, users_external_id?:?int} $who
     * @return list<array<string,mixed>>
     */
    public function for_person_on(string $date, array $who): array
    {
        $external = (int) ($who['users_external_id'] ?? 0);
        $user     = (int) ($who['user_id'] ?? 0);

        if ($external > 0) {
            $match = 'b.users_external_id = :who';
            $id    = $external;
        } elseif ($user > 0) {
            $match = 'b.user_id = :who';
            $id    = $user;
        } else {
            return [];
        }

        [$start, $end] = self::day_bounds($date);

        return $this->db->select(
            "SELECT b.spaces_bookings_id, b.spaces_id, b.user_id, b.users_external_id, b.submitter_user_id,
                    b.google_event_id, b.starts_at,
                    s.room_number, s.desk_number, s.can_reserve_whole_office
               FROM spaces_bookings b
               JOIN spaces s ON s.spaces_id = b.spaces_id
              WHERE b.slot_key IS NOT NULL
                AND b.starts_at >= :start AND b.starts_at < :end
                AND {$match}
              ORDER BY b.spaces_bookings_id",
            ['start' => $start, 'end' => $end, 'who' => $id]
        ) ?: [];
    }

    /**
     * Why this desk cannot be booked for this person on this day, or null.
     *
     * The same rules the week grid draws as a desk that cannot be pressed
     * (moved from Desk Reservations' booking_refusal(), where until 1.10.4
     * the grid was the ONLY place they existed: a request could book a
     * holiday, a removed desk, someone's assigned desk, or a desk already
     * taken). Whether the person asking may book this space at all is
     * Access's question, asked by the caller first.
     *
     * @param array{user_id?:?int, users_external_id?:?int} $who
     */
    public function refusal(array $desk, array $who, string $date): ?string
    {
        if (!empty($desk['deleted'])) {
            return 'That desk is no longer in use.';
        }

        if ($this->holidays->is_holiday($date)) {
            return 'The office is closed that day.';
        }

        $owner = (int) ($desk['user_id'] ?? 0);
        $for   = (int) ($who['user_id'] ?? 0);
        $guest = (int) ($who['users_external_id'] ?? 0) > 0;

        //An assigned desk is its owner's to book, and nobody else's.
        if ($owner > 0 && ($guest || $for !== $owner)) {
            return 'That desk is assigned to someone else.';
        }

        //Someone with an assigned desk books that one ("you greedy thing", as
        //the old day panel put it).
        if (!$guest && $for > 0 && $owner !== $for && $this->inventory->assigned_desk($for) !== null) {
            return 'They have an assigned desk, so that is the one to book.';
        }

        //Taken already. A stale screen is the common way here; the UNIQUE
        //slot_key catches the rest.
        if ($this->db->select(
            'SELECT spaces_bookings_id FROM spaces_bookings WHERE slot_key = :slot',
            ['slot' => self::slot_key((int) $desk['spaces_id'], $date)]
        )) {
            return 'Someone else booked that desk a moment ago. Pick another one.';
        }

        return null;
    }

    /**
     * Take the desk for the day, or learn that someone else has it.
     *
     * INSERT IGNORE against the UNIQUE slot_key: of two simultaneous claims
     * the database keeps one and quietly drops the other. Quietly matters —
     * a plain INSERT would raise a duplicate-key error, which DB records and
     * Core shows the loser as a red "Database Error" banner on their next
     * page.
     *
     * LAST_INSERT_ID() cannot say which happened: an ignored insert leaves it
     * at whatever this connection inserted last. So the claim carries a token
     * of its own in google_event_id, and is ours only if a row with that
     * token is there to be read back. The calendar event id replaces it
     * (attach_event()).
     *
     * @param array{user_id?:?int, users_external_id?:?int} $who
     * @return int|false the new row's id, or false when the desk was taken
     */
    public function claim(array $desk, array $who, int $submitter, string $date): int|false
    {
        $token = self::CLAIM_PREFIX . bin2hex(random_bytes(8));
        [$start, $end] = self::day_bounds($date);

        $user     = (int) ($who['user_id'] ?? 0);
        $external = (int) ($who['users_external_id'] ?? 0);

        $this->db->insert(
            "INSERT IGNORE INTO spaces_bookings
                    (spaces_id, submitter_user_id, user_id, users_external_id, starts_at, ends_at, status, slot_key, google_event_id, date_added)
             VALUES (:spaces_id, :submitter, :user_id, :users_external_id, :starts_at, :ends_at, 'booked', :slot, :token, NOW())",
            [
                'spaces_id'         => (int) $desk['spaces_id'],
                'submitter'         => $submitter,
                'user_id'           => $user > 0 ? $user : null,
                'users_external_id' => $external > 0 ? $external : null,
                'starts_at'         => $start,
                'ends_at'           => $end,
                'slot'              => self::slot_key((int) $desk['spaces_id'], $date),
                'token'             => $token,
            ]
        );

        $row = $this->db->select(
            'SELECT spaces_bookings_id FROM spaces_bookings WHERE google_event_id = :token',
            ['token' => $token],
            true
        );

        return !empty($row['spaces_bookings_id']) ? (int) $row['spaces_bookings_id'] : false;
    }

    /**
     * The claim's calendar event, in place of its token. '' (no calendar
     * set: the booking has no event) is stored as NULL.
     */
    public function attach_event(int $spaces_bookings_id, string $event_id): bool
    {
        return (bool) $this->db->update(
            'UPDATE spaces_bookings SET google_event_id = :event WHERE spaces_bookings_id = :id',
            ['event' => $event_id === '' ? null : $event_id, 'id' => $spaces_bookings_id]
        );
    }

    /**
     * Undo a claim that could not be completed. The booking is canceled
     * whatever the calendar says, so the desk is free again; an event left
     * behind is logged.
     */
    public function release_claim(int $spaces_bookings_id, ?string $event_id): void
    {
        if ($event_id !== null && !$this->calendar->delete($this->calendar_id, $event_id)) {
            $this->core->logger(serialize([
                'Spaces'                  => 'release_claim',
                'orphaned_calendar_event' => $event_id,
            ]));
        }

        $this->db->update(
            "UPDATE spaces_bookings SET status = 'canceled', slot_key = NULL, google_event_id = NULL
              WHERE spaces_bookings_id = :id",
            ['id' => $spaces_bookings_id]
        );
    }

    /**
     * Cancel a live desk booking: its calendar event first, then the row
     * (canceled, slot freed). When the calendar refuses, nothing changes and
     * the answer is false — a booking that still shows on the calendar must
     * still show here. A booking that is not live (already canceled, or no
     * such id) answers false too.
     */
    public function cancel(int $spaces_bookings_id): bool
    {
        $row = $this->db->select(
            'SELECT spaces_bookings_id, google_event_id FROM spaces_bookings
              WHERE spaces_bookings_id = :id AND slot_key IS NOT NULL',
            ['id' => $spaces_bookings_id],
            true
        );

        if (empty($row['spaces_bookings_id'])) {
            return false;
        }

        //A blank event id (164 Desk Reservations bookings from 2021-24, and
        //every booking made with no calendar set) or a claim token has
        //nothing on the calendar; Calendar::delete() answers true for both.
        if (!$this->calendar->delete($this->calendar_id, (string) ($row['google_event_id'] ?? ''))) {
            return false;
        }

        return (bool) $this->db->update(
            "UPDATE spaces_bookings SET status = 'canceled', slot_key = NULL, google_event_id = NULL
              WHERE spaces_bookings_id = :id",
            ['id' => $spaces_bookings_id]
        );
    }

    /**
     * The calendar event's title: "{name} at desk {label}". Staff are their
     * first name and last initial (a shared calendar, read at a glance); a
     * guest is their own name marked "(guest)": "Jane Doe (guest) at desk
     * 0101-A" (Kevin, 2026-12-03).
     *
     * @param array{user_id?:?int, users_external_id?:?int} $who
     */
    public function title(array $desk, array $who): string
    {
        $external = (int) ($who['users_external_id'] ?? 0);

        if ($external > 0) {
            $row  = $this->db->select('SELECT username FROM users_external WHERE users_external_id = :id', ['id' => $external], true);
            $name = trim((string) ($row['username'] ?? ''));
            //Kevin, 2026-12-03: a guest stays marked on the shared calendar.
            return ($name !== '' ? $name : 'Someone') . ' (guest) at desk ' . Inventory::label($desk);
        }

        $row  = $this->db->select('SELECT user_first, user_last FROM users WHERE user_id = :id', ['id' => (int) ($who['user_id'] ?? 0)], true);
        $name = trim(($row['user_first'] ?? '') . ' ' . strtoupper(mb_substr((string) ($row['user_last'] ?? ''), 0, 1)));

        return ($name !== '' ? $name : 'Someone') . ' at desk ' . Inventory::label($desk);
    }

    /**
     * A person's display name: staff by user id ("First Last"), or a guest
     * by external id; "someone" when neither finds anyone. Looked up once
     * per request.
     */
    public function person_name(?int $user_id, ?int $users_external_id = null): string
    {
        $key = $users_external_id ? "x{$users_external_id}" : "u{$user_id}";

        if (!isset($this->names[$key])) {
            if ($users_external_id) {
                $row  = $this->db->select('SELECT username FROM users_external WHERE users_external_id = :id', ['id' => $users_external_id], true);
                $name = trim((string) ($row['username'] ?? ''));
            } else {
                $row  = $user_id ? $this->db->select('SELECT user_first, user_last FROM users WHERE user_id = :id', ['id' => $user_id], true) : [];
                $name = trim(($row['user_first'] ?? '') . ' ' . ($row['user_last'] ?? ''));
            }
            $this->names[$key] = $name !== '' ? $name : 'someone';
        }

        return $this->names[$key];
    }

    /**
     * Upcoming desk bookings, today onward, soonest first — what the "Your
     * bookings" strip and the dashboard widget list (moved from Desk
     * Reservations' upcoming_bookings(), 1.12.0).
     *
     * $who is the grid's viewer: ['type' => 'internal'|'external', 'id' => N]
     * (or ['user_id' => …, 'users_external_id' => …], read the same way). A
     * staff member's own bookings, or a guest's. $with_my_guests adds the
     * guests a staff member booked, which the widget shows and the strip
     * does not (the strip's Cancel acts as the person the grid is drawn for,
     * and a guest's booking is not theirs to cancel).
     *
     * Every string in a row is already escaped for HTML.
     *
     * @return array{rows: list<array>, more: bool}
     */
    public function upcoming(array $who, bool $with_my_guests = false, int $limit = 8, ?string $today = null): array
    {
        $today = $today ?? date('Y-m-d');

        if (isset($who['type'])) {
            $external = $who['type'] === 'external';
            $id       = (int) ($who['id'] ?? 0);
        } else {
            $external = (int) ($who['users_external_id'] ?? 0) > 0;
            $id       = (int) ($external ? $who['users_external_id'] : ($who['user_id'] ?? 0));
        }

        if ($id <= 0) {
            return ['rows' => [], 'more' => false];
        }

        if ($external) {
            $match = 'b.users_external_id = :who';
            $bind  = ['who' => $id];
        } else {
            $match = $with_my_guests
                ? '(b.user_id = :who OR (b.users_external_id > 0 AND b.submitter_user_id = :booker))'
                : 'b.user_id = :who';
            $bind  = $with_my_guests ? ['who' => $id, 'booker' => $id] : ['who' => $id];
        }

        [$start] = self::day_bounds($today);

        //LIMIT cannot be bound; it is an int this method was handed. One more
        //than shown, to know whether there are more.
        $rows = $this->db->select(
            "SELECT b.spaces_bookings_id, b.starts_at, b.user_id, b.users_external_id,
                    s.spaces_id, s.room_number, s.desk_number
               FROM spaces_bookings b
               JOIN spaces s ON s.spaces_id = b.spaces_id
              WHERE b.slot_key IS NOT NULL AND b.starts_at >= :today AND {$match}
              ORDER BY b.starts_at, s.room_number, s.desk_number
              LIMIT " . (max(0, $limit) + 1),
            ['today' => $start] + $bind
        ) ?: [];

        $more = count($rows) > $limit;
        $e    = static fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES);
        $out  = [];

        foreach (array_slice($rows, 0, $limit) as $r) {
            $date  = substr((string) $r['starts_at'], 0, 10);
            $guest = (int) ($r['users_external_id'] ?? 0) > 0 && !$external;
            $out[] = [
                'date'      => $date,
                'short'     => date('D M j', strtotime($date)),
                'long'      => date('l, F j', strtotime($date)),
                'today'     => $date === $today,
                'spaces_id' => (int) $r['spaces_id'],
                'desk'      => $e(trim($r['room_number'] . '-' . $r['desk_number'])),
                //a guest this person booked, named so the line is not mistaken for theirs
                'guest'     => $guest ? $e($this->person_name(null, (int) $r['users_external_id'])) : '',
            ];
        }

        return ['rows' => $out, 'more' => $more];
    }

    /**
     * A new holiday's desk bookings and off-site entries, removed (moved from
     * Desk Reservations' clear_holiday(), Kevin 2026-11-20). Each live desk
     * booking that day is canceled through cancel(), calendar event first:
     * one the calendar refuses stays and is counted failed. That day's
     * off-site entries are soft-deleted and lose their desk hours. A past
     * date does nothing at all — history stays as it happened.
     *
     * No notice is sent to anyone whose booking or entry this removes; the
     * caller surfaces the totals to the admin instead.
     *
     * @return array{desks:int, offsite:int, failed:int}
     */
    public function clear_day(string $date, string $today): array
    {
        if ($date < $today) {
            return ['desks' => 0, 'offsite' => 0, 'failed' => 0];
        }

        $desks  = 0;
        $failed = 0;

        foreach ($this->between($date, $date) as $row) {
            if ($this->cancel($row['spaces_bookings_id'])) {
                $desks++;
            } else {
                $failed++;
            }
        }

        $offsite = (int) ($this->db->select(
            'SELECT COUNT(*) AS c FROM spaces_offsite WHERE `date` = :date AND deleted = 0',
            ['date' => $date],
            true
        )['c'] ?? 0);

        if ($offsite > 0) {
            $this->db->update(
                'UPDATE spaces_offsite SET deleted = 1, desk_from = NULL, desk_to = NULL WHERE `date` = :date AND deleted = 0',
                ['date' => $date]
            );
        }

        return ['desks' => $desks, 'offsite' => $offsite, 'failed' => $failed];
    }
}
