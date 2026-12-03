<?php
declare(strict_types=0);

namespace estuaries_modules\Spaces;

use estuaries\DB;

/**
 * Holiday rows (`spaces_holidays`) and the standard holiday generator,
 * moved from Desk Reservations (DeskReservations::standard_holidays(),
 * observed_date(), and the select/update/insert that used to live inline in
 * generate_standard_holidays()).
 *
 * Reads and writes go through here rather than straight SQL in
 * Concerns\HolidayScreens, so DeskBookings (Task 5) and anything else that
 * needs "is this day a holiday" has one place to ask, not a query copied
 * into every caller.
 */
final class Holidays
{
    public function __construct(private DB $db)
    {
    }

    /**
     * The nine holidays that fall on a date a rule can work out.
     *
     * Verified against a published university calendar for 2024, 2025 and
     * 2026: all 27 observed dates come out of these rules exactly, weekend
     * shift included — July 4 2026 is a Saturday and both that calendar and
     * this say Friday July 3.
     *
     * WHAT IS DELIBERATELY ABSENT is the more interesting half. Many
     * employers bank a holiday or two into late December and pick the date
     * afresh each year; breaks, administrative leave and days tied to an
     * election move outright, and some do not even keep the same rule from
     * one year to the next. None of that is derivable — it is published
     * annually and has to be typed in, which is what the generator's own
     * note says.
     *
     * @return array<string,string> holiday name => Y-m-d observed date
     */
    public static function standard(int $year): array
    {
        $thanksgiving = strtotime("fourth thursday of november {$year}");

        return [
            "New Year's Day"         => self::observed("{$year}-01-01"),
            'Martin Luther King Day' => date('Y-m-d', strtotime("third monday of january {$year}")),
            'Memorial Day'           => date('Y-m-d', strtotime("last monday of may {$year}")),
            'Juneteenth'             => self::observed("{$year}-06-19"),
            'Independence Day'       => self::observed("{$year}-07-04"),
            'Labor Day'              => date('Y-m-d', strtotime("first monday of september {$year}")),
            'Thanksgiving Day'       => date('Y-m-d', $thanksgiving),
            'Thanksgiving Holiday'   => date('Y-m-d', strtotime('+1 day', $thanksgiving)),
            'Christmas Day'          => self::observed("{$year}-12-25"),
        ];
    }

    /**
     * A fixed-date holiday moves off the weekend: Saturday back to the
     * Friday, Sunday forward to the Monday. Moved from
     * DeskReservations::observed_date() unchanged, public now since
     * standard() (static) and the generator both need it and neither is an
     * instance of this class's own state.
     *
     * Can legitimately cross a year boundary: Jan 1 2028 is a Saturday, so
     * it is observed Dec 31 2027.
     */
    public static function observed(string $ymd): string
    {
        $stamp = strtotime($ymd);

        return match ((int) date('N', $stamp)) {
            6       => date('Y-m-d', strtotime('-1 day', $stamp)),
            7       => date('Y-m-d', strtotime('+1 day', $stamp)),
            default => date('Y-m-d', $stamp),
        };
    }

    /** Is $date a live (not deleted) holiday? */
    public function is_holiday(string $date): bool
    {
        return (bool) $this->db->select(
            'SELECT 1 FROM spaces_holidays WHERE deleted = 0 AND `date` = :date',
            ['date' => $date],
            1
        );
    }

    /**
     * Where $date stands, without changing anything: 'live' (listed, not
     * deleted — add() would leave it alone), 'deleted' (listed but
     * soft-deleted — add() would restore it) or 'absent' (never listed —
     * add() would insert it).
     *
     * Lets a caller report which of those three happened (added, restored,
     * already listed) around a call to add(), which only ever answers
     * whether the date is listed afterward — not which of the three it
     * found.
     */
    public function state(string $date): string
    {
        $existing = $this->db->select(
            'SELECT deleted FROM spaces_holidays WHERE `date` = :date',
            ['date' => $date],
            1
        );

        if (!$existing) {
            return 'absent';
        }

        return ((int) $existing['deleted']) ? 'deleted' : 'live';
    }

    /**
     * Every live holiday date from $from through $to, inclusive.
     *
     * @return list<string>
     */
    public function between(string $from, string $to): array
    {
        $rows = $this->db->select(
            'SELECT `date` FROM spaces_holidays WHERE deleted = 0 AND `date` >= :from AND `date` <= :to',
            ['from' => $from, 'to' => $to]
        ) ?: [];

        return array_column($rows, 'date');
    }

    /**
     * Every live holiday dated $today or later. Moved from
     * DeskReservations::sweep_future_holidays()'s own SELECT.
     *
     * @return list<string>
     */
    public function future(string $today): array
    {
        $rows = $this->db->select(
            'SELECT `date` FROM spaces_holidays WHERE deleted = 0 AND `date` >= :today',
            ['today' => $today]
        ) ?: [];

        return array_column($rows, 'date');
    }

    /**
     * Put $date on the list: restores a deleted row rather than duplicating
     * it (1.8's unique index on `date` is why — a blind insert would be
     * rejected), inserts if it has never been listed, and leaves an
     * already-live row untouched. True whenever $date is listed afterward,
     * so pressing the generator's button twice changes nothing the second
     * time.
     *
     * Moved from DeskReservations::generate_standard_holidays()'s own
     * select/update/insert.
     */
    public function add(string $date): bool
    {
        $existing = $this->db->select(
            'SELECT spaces_holidays_id, deleted FROM spaces_holidays WHERE `date` = :date',
            ['date' => $date],
            1
        );

        if ($existing) {
            if (!((int) $existing['deleted'])) {
                return true;
            }

            return (bool) $this->db->update(
                'UPDATE spaces_holidays SET deleted = 0 WHERE spaces_holidays_id = :id',
                ['id' => (int) $existing['spaces_holidays_id']]
            );
        }

        return (bool) $this->db->insert(
            'INSERT INTO spaces_holidays (`date`, deleted) VALUES (:date, 0)',
            ['date' => $date]
        );
    }
}
