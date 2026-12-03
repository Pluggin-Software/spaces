<?php
declare(strict_types=1);

namespace estuaries_modules\Spaces;

use estuaries\DB;

/**
 * Off-Site (moved from Desk Reservations 1.14.0, spec
 * docs/superpowers/specs/2026-11-20-desk-reservations-offsite-design.md):
 * where a person is on a day they are working but not at a desk.
 *
 * One row per person per day in spaces_offsite (Desk Reservations'
 * DeskReservations_offsite, renamed), apart from the bookings table on
 * purpose: an off-site day must never read as a day in the office.
 *
 * This class reads and writes rows and applies the rules that need no request;
 * who may write whose entry, and which days, is Spaces' to decide.
 */
final class OffSite
{
    /** Never a request handler. */
    public const REQUEST_METHODS = [];

    public const MAX_LOCATION = 120;
    public const DEFAULT_FROM = '08:00';
    public const DEFAULT_TO   = '17:00';

    public function __construct(private DB $db)
    {
    }

    /** @return array<string, array<int, array>> date => user_id => entry */
    public function week(string $from, string $to): array
    {
        $rows = $this->db->select(
            "SELECT user_id, `date`, location, desk_from, desk_to
               FROM spaces_offsite
              WHERE deleted = 0 AND `date` BETWEEN :from AND :to
              ORDER BY `date`, spaces_offsite_id",
            ['from' => $from, 'to' => $to]
        ) ?: [];

        $out = [];
        foreach ($rows as $r) {
            $out[(string) $r['date']][(int) $r['user_id']] = self::shape($r);
        }

        return $out;
    }

    public function entry(int $user_id, string $date): ?array
    {
        $row = $this->db->select(
            "SELECT user_id, location, desk_from, desk_to, deleted FROM spaces_offsite
              WHERE user_id = :user AND `date` = :date",
            ['user' => $user_id, 'date' => $date],
            1
        );

        return is_array($row) && $row !== [] && empty($row['deleted']) ? self::shape($row) : null;
    }

    /**
     * A new row, the day's live row updated, or a removed one revived. The
     * caller has already checked the day, the person and the hours.
     */
    public function save(int $user_id, int $submitter, string $date, string $location, ?string $from, ?string $to): bool
    {
        $existing = $this->db->select(
            "SELECT spaces_offsite_id FROM spaces_offsite WHERE user_id = :user AND `date` = :date",
            ['user' => $user_id, 'date' => $date],
            1
        );

        if (!empty($existing['spaces_offsite_id'])) {
            return (bool) $this->db->update(
                "UPDATE spaces_offsite
                    SET location = :location, desk_from = :from, desk_to = :to, submitter_user_id = :submitter, deleted = 0
                  WHERE spaces_offsite_id = :id",
                ['location' => $location, 'from' => $from, 'to' => $to, 'submitter' => $submitter, 'id' => (int) $existing['spaces_offsite_id']]
            );
        }

        return (bool) $this->db->insert(
            "INSERT INTO spaces_offsite (user_id, submitter_user_id, `date`, location, desk_from, desk_to)
             VALUES (:user, :submitter, :date, :location, :from, :to)",
            ['user' => $user_id, 'submitter' => $submitter, 'date' => $date, 'location' => $location, 'from' => $from, 'to' => $to]
        );
    }

    public function remove(int $user_id, string $date): bool
    {
        return (bool) $this->db->update(
            "UPDATE spaces_offsite SET deleted = 1, desk_from = NULL, desk_to = NULL
              WHERE user_id = :user AND `date` = :date AND deleted = 0",
            ['user' => $user_id, 'date' => $date]
        );
    }

    /** Hours onto the day's live entry; null and null clears them (the desk was canceled). */
    public function set_desk_hours(int $user_id, string $date, ?string $from, ?string $to): bool
    {
        return (bool) $this->db->update(
            "UPDATE spaces_offsite SET desk_from = :from, desk_to = :to
              WHERE user_id = :user AND `date` = :date AND deleted = 0",
            ['from' => $from, 'to' => $to, 'user' => $user_id, 'date' => $date]
        );
    }

    /** The person's own last distinct places, newest first, for the panel's suggestions. */
    public function recent_places(int $user_id, int $limit = 5): array
    {
        //LIMIT cannot be bound; it is an int this method was handed.
        $rows = $this->db->select(
            "SELECT location FROM spaces_offsite
              WHERE user_id = :user AND deleted = 0
              GROUP BY location
              ORDER BY MAX(spaces_offsite_id) DESC
              LIMIT " . max(1, $limit),
            ['user' => $user_id]
        ) ?: [];

        return array_values(array_map(static fn (array $r): string => (string) $r['location'], $rows));
    }

    /** @return list<array{date: string, location: string}> today onward, soonest first */
    public function upcoming(int $user_id, string $today, int $limit): array
    {
        $rows = $this->db->select(
            "SELECT `date`, location FROM spaces_offsite
              WHERE user_id = :user AND deleted = 0 AND `date` >= :today
              ORDER BY `date`
              LIMIT " . max(1, $limit),
            ['user' => $user_id, 'today' => $today]
        ) ?: [];

        return array_values(array_map(static fn (array $r): array => ['date' => (string) $r['date'], 'location' => (string) $r['location']], $rows));
    }

    public static function clean_location(string $text): string
    {
        return mb_substr(trim((string) preg_replace('/\s+/u', ' ', $text)), 0, self::MAX_LOCATION);
    }

    /** "13:00" from "13:00" or "13:00:00"; null for anything else. */
    public static function time_value(?string $value): ?string
    {
        if ($value === null || !preg_match('/^([01]\d|2[0-3]):([0-5]\d)(?::[0-5]\d)?\z/', trim($value), $m) || str_contains($value, "\n")) {
            return null;
        }

        return $m[1] . ':' . $m[2];
    }

    /** null when from–to is a usable pair of desk hours, else why not, in words. */
    public static function hours_problem(?string $from, ?string $to): ?string
    {
        $f = self::time_value($from);
        $t = self::time_value($to);

        if ($f === null || $t === null) {
            return 'Say when you will be at the desk: a from and a to time.';
        }

        return $f < $t ? null : 'The desk "from" time must be earlier than the "to" time.';
    }

    /** "1–4:30", as a desk cell shows it. */
    public static function hours_short(string $from, string $to): string
    {
        $one = static function (string $t): string {
            [$h, $m] = explode(':', $t);
            $h12 = ((int) $h % 12) ?: 12;

            return $m === '00' ? (string) $h12 : $h12 . ':' . $m;
        };

        return $one($from) . '–' . $one($to);
    }

    /** "1:00 PM to 4:30 PM", as a screen reader and the panel say it. */
    public static function hours_long(string $from, string $to): string
    {
        $one = static fn (string $t): string => date('g:i A', (int) strtotime('2000-01-01 ' . $t));

        return $one($from) . ' to ' . $one($to);
    }

    private static function shape(array $r): array
    {
        return [
            'user_id'   => (int) ($r['user_id'] ?? 0),
            'location'  => (string) ($r['location'] ?? ''),
            'desk_from' => self::time_value(isset($r['desk_from']) ? (string) $r['desk_from'] : null),
            'desk_to'   => self::time_value(isset($r['desk_to']) ? (string) $r['desk_to'] : null),
        ];
    }
}
