<?php
declare(strict_types=0);

namespace estuaries_modules\Spaces;

use estuaries\Core;

/**
 * The PHP API other modules call for rooms: what Meetings used Checkout's
 * free_rooms(), room_busy(), book_room(), move_room_booking() and
 * release_room_booking() for.
 *
 * It trusts its caller, as Checkout's did: the caller has already decided
 * who is asking. It is never a request handler (REQUEST_METHODS is empty),
 * only a library a module builds and calls.
 *
 * Approval: a room that would wait for an approver for a window is never
 * offered for it and never booked through here — Meetings sends its invite
 * the moment it books, and a pending room is not a room. 'always' rooms are
 * therefore left out altogether (room_busy() included); an 'overnight' room
 * is offered for any same-day window.
 *
 * Never call these inside a transaction of your own: a booking or a move
 * takes the room's lock in a short transaction of its own (RoomBookings'
 * class comment), and DB cannot nest one. Called inside one, book_room()
 * answers null and move_booking() false, having changed nothing.
 */
final class RoomApi
{
    /** Never a request handler. */
    public const REQUEST_METHODS = [];

    private Core $core;

    private Inventory $inventory;

    private RoomBookings $bookings;

    public function __construct(Core $core, ?Calendar $calendar = null)
    {
        $this->core      = $core;
        $this->inventory = new Inventory($core->db);
        $this->bookings  = new RoomBookings($core, $calendar ?? new GoogleCalendar($core), $this->inventory);
    }

    /**
     * Rooms (kind room, not deleted) free for the whole window AND needing
     * no approval for it, by name.
     *
     * @return list<array{spaces_id:int, name:string}>
     */
    public function free_rooms(string $from, string $to): array
    {
        $rooms = array_values(array_filter(
            $this->inventory->all('room'),
            static fn (array $r): bool => !RoomBookings::needs_approval((string) ($r['approval'] ?? 'never'), $from, $to)
        ));

        if ($rooms === []) {
            return [];
        }

        $busy = array_map('intval', array_column(
            $this->bookings->busy(array_map('intval', array_column($rooms, 'spaces_id')), $from, $to),
            'spaces_id'
        ));

        $free = array_values(array_filter($rooms, static fn (array $r): bool => !in_array((int) $r['spaces_id'], $busy, true)));

        usort($free, static fn (array $a, array $b): int => [(string) $a['name'], (int) $a['spaces_id']] <=> [(string) $b['name'], (int) $b['spaces_id']]);

        return array_map(static fn (array $r): array => ['spaces_id' => (int) $r['spaces_id'], 'name' => (string) $r['name']], $free);
    }

    /**
     * Every room the API can book (kind room, not deleted, not 'always') =>
     * its live blocks within [from, to), as [starts_at, ends_at] pairs. A
     * room with nothing booked is still a key, with [], so a caller can tell
     * "free" from "not a room".
     *
     * @return array<int, list<array{0:string,1:string}>>
     */
    public function room_busy(string $from, string $to): array
    {
        //Which rooms are listed is decided for the whole range, not per slot:
        //an 'overnight' room is listed even when the range crosses midnight.
        //That is fine while Meetings' slots stay within one day (the
        //9:30–3:30 rule); a slot that crossed midnight would be offered an
        //overnight room that book_room() then refuses.
        $ids = [];
        foreach ($this->inventory->all('room') as $r) {
            if (($r['approval'] ?? 'never') !== 'always') {
                $ids[] = (int) $r['spaces_id'];
            }
        }

        if ($ids === []) {
            return [];
        }

        $busy = array_fill_keys($ids, []);
        foreach ($this->bookings->busy($ids, $from, $to) as $b) {
            $busy[(int) $b['spaces_id']][] = [(string) $b['starts_at'], (string) $b['ends_at']];
        }

        return $busy;
    }

    /**
     * Book a room for a person, with its event on the room's calendar. The
     * new spaces_bookings_id, or null: not a live room, the time is taken,
     * the window would need approval, or the calendar refused.
     */
    public function book_room(int $spaces_id, int $user_id, string $from, string $to, string $reason): ?int
    {
        $room = $this->inventory->live($spaces_id);

        if ($room === null || ($room['kind'] ?? '') !== 'room'
            || RoomBookings::needs_approval((string) ($room['approval'] ?? 'never'), $from, $to)) {
            return null;
        }

        $r = $this->bookings->book($room, ['user_id' => $user_id, 'users_external_id' => null], $user_id, $from, $to, $reason);

        return ($r['ok'] ?? false) && ($r['status'] ?? '') === 'booked' ? (int) $r['id'] : null;
    }

    /**
     * Move a booking to a new window: refused when another booking clashes
     * (its own old time does not) or when the move would make it need
     * approval it did not need where it was (a same-day booking of an
     * 'overnight' room moved across midnight). A booked row whose room was
     * switched to approval after it was booked — its current window needs
     * approval too — still moves: the move adds no need that was not
     * already waived, and Meetings' Change keeps working.
     */
    public function move_booking(int $spaces_bookings_id, string $from, string $to): bool
    {
        $row = $this->bookings->get($spaces_bookings_id);

        if ($row === null) {
            return false;
        }

        $approval = (string) ($row['approval'] ?? 'never');
        $was      = RoomBookings::needs_approval($approval, (string) $row['starts_at'], (string) $row['ends_at']);

        if (RoomBookings::needs_approval($approval, $from, $to) && !($was && ($row['status'] ?? '') === 'booked')) {
            return false;
        }

        return $this->bookings->move($spaces_bookings_id, $from, $to);
    }

    /**
     * Free a booking's room: its event deleted, then the row canceled — the
     * row is canceled even when the calendar refuses (the event is logged as
     * orphaned), since no caller in Meetings reads this answer.
     */
    public function release_booking(int $spaces_bookings_id): bool
    {
        return $this->bookings->release($spaces_bookings_id);
    }
}
