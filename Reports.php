<?php
declare(strict_types=1);

namespace estuaries_modules\Spaces;

use estuaries\DB;

/**
 * Spaces Reports (1.0.0, moved from Desk Reservations 1.15.0, spec
 * docs/superpowers/specs/2026-11-20-desk-reservations-reports-design.md,
 * and gaining rooms): how full the office is, how often each person is in
 * or off-site, and how much each room is used.
 *
 * Numbers only. Concerns\ReportScreens decides who may see which report
 * and draws it. Each report reads a few row sets (desk bookings, off-site
 * entries, desks, holidays, room bookings) and aggregates them here, in
 * PHP: a year is about 1,500 bookings, so there is no query per day or per
 * person.
 *
 * Desks and rooms share one table, spaces_bookings. A desk day carries a
 * slot_key ("{spaces_id}:{date}", UNIQUE — DeskBookings' own doc comment);
 * a room booking's slot_key is always NULL. "A live desk booking" is read
 * everywhere here as slot_key IS NOT NULL (canceling one clears slot_key,
 * so a canceled desk day never appears); "a live room booking" is read as
 * status = 'booked' AND deleted = 0 — a pending, denied or canceled one is
 * not usage and must never be counted (root CLAUDE.md, cross-task rule).
 */
final class Reports
{
    /** Never a request handler. */
    public const REQUEST_METHODS = [];

    public const WEEKDAYS  = [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri'];
    public const WEEK_SPAN = 92;
    public const MAX_SPAN  = 1100;
    public const PRESETS   = [
        'month'      => 'This month',
        'last_month' => 'Last month',
        'fy'         => 'This fiscal year',
        'last_fy'    => 'Last fiscal year',
        'cy'         => 'Calendar year',
    ];
    public const STAFF_ONLY_NOTE = 'Reports for the whole office and for other people are for Spaces admins.';
    public const CSV_HEADER = ['Date', 'Weekday', 'Person', 'Type', 'Space', 'Place', 'Hours', 'Booked by'];

    public function __construct(private DB $db)
    {
    }

    /** @return array{from: string, to: string} */
    public static function preset(string $name, \DateTimeImmutable $today, int $fy_start = 7): array
    {
        $y = (int) $today->format('Y');

        return match ($name) {
            'month'      => ['from' => $today->format('Y-m-01'), 'to' => $today->format('Y-m-t')],
            'last_month' => ['from' => $today->modify('first day of last month')->format('Y-m-d'), 'to' => $today->modify('last day of last month')->format('Y-m-d')],
            'last_fy'    => \estuaries\FiscalYear::range($fy_start, $today, -1),
            'cy'         => ['from' => $y . '-01-01', 'to' => $y . '-12-31'],
            default      => \estuaries\FiscalYear::range($fy_start, $today),
        };
    }

    /**
     * What a request asked for, made safe. A preset wins; else readable From
     * and To (swapped when backwards, capped at MAX_SPAN days ending at
     * min(To, today));
     * else this fiscal year. Anyone but an admin always gets themselves.
     */
    public function filters(array $get, \DateTimeImmutable $today, bool $is_admin, int $me, int $fy_start = 7): array
    {
        $preset = (string) ($get['preset'] ?? '');
        $from   = self::date_or_null($get['from'] ?? null);
        $to     = self::date_or_null($get['to'] ?? null);

        $today_ymd = $today->format('Y-m-d');

        if (isset(self::PRESETS[$preset])) {
            ['from' => $from, 'to' => $to] = self::preset($preset, $today, $fy_start);
        } elseif ($from !== null && $to !== null) {
            $preset = '';
            if ($from > $to) {
                [$from, $to] = [$to, $from];
            }
            //The span is capped ending at THROUGH (min(To, today)), not at
            //To itself: a far-future To (2099-12-31, say) otherwise moved
            //the cap — and therefore From — out to the future as well, and
            //the report came back silently empty. To is kept exactly as
            //asked; only From moves.
            $through_cap = min($to, $today_ymd);
            $earliest    = (new \DateTimeImmutable($through_cap))->modify('-' . (self::MAX_SPAN - 1) . ' days')->format('Y-m-d');
            $from        = max($from, $earliest);
        } else {
            $preset = 'fy';
            ['from' => $from, 'to' => $to] = self::preset('fy', $today, $fy_start);
        }

        $through = min($to, $today_ymd);
        $span    = $through >= $from ? (int) (new \DateTimeImmutable($from))->diff(new \DateTimeImmutable($through))->days + 1 : 0;

        $asked = array_key_exists('person', $get) ? (int) $get['person'] : null;
        if ($is_admin) {
            $person = max(0, (int) $asked);
            $note   = null;
        } else {
            $person = $me;
            $note   = $asked !== null && $asked !== $me ? self::STAFF_ONLY_NOTE : null;
        }

        return [
            'from' => $from, 'to' => $to, 'through' => $through, 'preset' => $preset,
            'person' => $person, 'note' => $note,
            'by' => $span <= self::WEEK_SPAN ? 'week' : 'month', 'span' => $span,
        ];
    }

    /** @return list<string> Monday–Friday dates from..through that are not holidays */
    public function office_days(array $f): array
    {
        if ($f['through'] < $f['from']) {
            return [];
        }

        $holidays = array_flip(array_map(static fn (array $r): string => (string) $r['date'], $this->db->select(
            "SELECT `date` FROM spaces_holidays WHERE deleted = 0 AND `date` BETWEEN :from AND :through",
            ['from' => $f['from'], 'through' => $f['through']]
        ) ?: []));

        $days = [];
        for ($d = new \DateTimeImmutable($f['from']), $end = $f['through']; $d->format('Y-m-d') <= $end; $d = $d->modify('+1 day')) {
            $ymd = $d->format('Y-m-d');
            if ((int) $d->format('N') <= 5 && !isset($holidays[$ymd])) {
                $days[] = $ymd;
            }
        }

        return $days;
    }

    private static function date_or_null(mixed $value): ?string
    {
        $value  = is_string($value) ? trim($value) : '';
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $parsed && $parsed->format('Y-m-d') === $value ? $value : null;
    }

    /**
     * Every live desk booking from $f['from'] through $f['through'],
     * grouped by day. "Live" is slot_key IS NOT NULL — a canceled desk day
     * clears its slot_key, so nothing more is asked of status here.
     *
     * @return array<string, array<string, array{desks: array<int,true>, staff: array<int,true>, guests: array<int,true>, booked_guests: array<int,int>}>>
     */
    private function bookings(array $f): array
    {
        $through_next = self::day_after($f['through']);

        $rows = $this->db->select(
            "SELECT b.spaces_id, b.user_id, b.users_external_id, b.submitter_user_id, b.starts_at
               FROM spaces_bookings b
              WHERE b.slot_key IS NOT NULL
                AND b.starts_at >= :from AND b.starts_at < :through_next
                AND (b.user_id > 0 OR b.users_external_id > 0 OR b.submitter_user_id > 0)",
            ['from' => $f['from'], 'through_next' => $through_next]
        ) ?: [];

        $by_date = [];
        foreach ($rows as $r) {
            $d     = substr((string) $r['starts_at'], 0, 10);
            $desk  = (int) $r['spaces_id'];
            $guest = (int) ($r['users_external_id'] ?? 0);
            $by_date[$d]['desks'][$desk] = true;
            if ($guest > 0) {
                $by_date[$d]['guests'][$guest] = true;
                $booker = (int) ($r['submitter_user_id'] ?? 0);
                $by_date[$d]['booked_guests'][$booker] = ($by_date[$d]['booked_guests'][$booker] ?? 0) + 1;
            } else {
                $person = (int) ($r['user_id'] ?? 0) ?: (int) $r['submitter_user_id'];
                $by_date[$d]['staff'][$person][] = $desk;
            }
        }

        return $by_date;
    }

    /** @return array<string, array<int, array{location: string, hours: string}>> date => user => entry */
    private function offsite(array $f): array
    {
        $out = [];
        foreach ($this->db->select(
            "SELECT user_id, `date`, location, desk_from, desk_to FROM spaces_offsite
              WHERE deleted = 0 AND `date` BETWEEN :from AND :through",
            ['from' => $f['from'], 'through' => $f['through']]
        ) ?: [] as $r) {
            $from = OffSite::time_value(isset($r['desk_from']) ? (string) $r['desk_from'] : null);
            $to   = OffSite::time_value(isset($r['desk_to']) ? (string) $r['desk_to'] : null);
            $out[(string) $r['date']][(int) $r['user_id']] = [
                'location' => (string) $r['location'],
                'hours'    => $from && $to ? OffSite::hours_long($from, $to) : '',
            ];
        }

        return $out;
    }

    /** @return array{labels: array<int,string>, live: list<int>} */
    private function desk_labels(): array
    {
        $labels = [];
        $live   = [];
        foreach ($this->db->select("SELECT spaces_id, room_number, desk_number, deleted FROM spaces WHERE kind = 'desk' ORDER BY room_number, desk_number", []) ?: [] as $d) {
            $id = (int) $d['spaces_id'];
            $labels[$id] = trim($d['room_number'] . '-' . $d['desk_number']);
            if (empty($d['deleted'])) {
                $live[] = $id;
            }
        }

        return ['labels' => $labels, 'live' => $live];
    }

    /** The period a date falls in: the Monday of its week, or the first of its month. */
    private static function period(string $date, string $by): array
    {
        $d = new \DateTimeImmutable($date);
        if ($by === 'week') {
            $monday = $d->modify('-' . ((int) $d->format('N') - 1) . ' days');

            return ['key' => $monday->format('Y-m-d'), 'label' => $monday->format('M j')];
        }

        return ['key' => $d->format('Y-m'), 'label' => $d->format('M Y')];
    }

    public function office(array $f, callable $name): array
    {
        $days    = $this->office_days($f);
        $desks   = $this->desk_labels();
        $book    = $days ? $this->bookings($f) : [];
        $away    = $days ? $this->offsite($f) : [];
        $n_desks = count($desks['live']);

        $total = 0;
        $busiest = null;
        $periods = $weekdays = $offsite_periods = $desk_days = $people = [];
        $staff_seen = [];
        $guests = 0;
        $offsite_days = 0;
        // A day's desk count, and by_desk, only ever count desks still in use
        // (the spec's definition of "a desk"); a booking on a since-deleted
        // desk still counts toward a person's own day in person(), below,
        // where the booking is their day regardless of the desk's fate.
        $live = array_flip($desks['live']);

        foreach (self::WEEKDAYS as $w => $label) {
            $weekdays[$w] = ['label' => $label, 'sum' => 0, 'days' => 0];
        }

        foreach ($days as $d) {
            $live_desks = array_intersect_key($book[$d]['desks'] ?? [], $live);
            $count = count($live_desks);
            $total += $count;
            if ($count > 0 && ($busiest === null || $count > $busiest['count'])) {
                $busiest = ['date' => $d, 'count' => $count];
            }

            $p = self::period($d, $f['by']);
            $periods[$p['key']] ??= ['label' => $p['label'], 'key' => $p['key'], 'sum' => 0, 'days' => 0];
            $periods[$p['key']]['sum'] += $count;
            $periods[$p['key']]['days']++;

            $w = (int) (new \DateTimeImmutable($d))->format('N');
            $weekdays[$w]['sum'] += $count;
            $weekdays[$w]['days']++;

            foreach (array_keys($live_desks) as $desk) {
                $desk_days[$desk] = ($desk_days[$desk] ?? 0) + 1;
            }
            foreach (array_keys($book[$d]['staff'] ?? []) as $person) {
                $staff_seen[$person] = true;
                $people[$person]['days_in'] = ($people[$person]['days_in'] ?? 0) + 1;
            }
            foreach ($book[$d]['booked_guests'] ?? [] as $booker => $n) {
                $people[$booker]['guests_booked'] = ($people[$booker]['guests_booked'] ?? 0) + $n;
            }
            $guests += count($book[$d]['guests'] ?? []);

            $offsite_periods[$p['key']] ??= ['label' => $p['label'], 'key' => $p['key'], 'count' => 0];
            foreach (array_keys($away[$d] ?? []) as $person) {
                $offsite_days++;
                $offsite_periods[$p['key']]['count']++;
                $people[$person]['offsite'] = ($people[$person]['offsite'] ?? 0) + 1;
            }
        }

        $n_days = count($days);
        $avg    = $n_days ? round($total / $n_days, 1) : 0.0;

        $by_desk = [];
        foreach ($desks['live'] as $id) {
            $booked = $desk_days[$id] ?? 0;
            $by_desk[] = ['desk' => $desks['labels'][$id], 'days' => $booked, 'pct' => $n_days ? (int) round($booked * 100 / $n_days) : 0];
        }
        usort($by_desk, static fn ($a, $b) => [$b['days'], $a['desk']] <=> [$a['days'], $b['desk']]);

        $rows = [];
        foreach ($people as $user_id => $p) {
            if ($user_id <= 0) {
                continue;
            }
            $rows[] = [
                'user_id' => $user_id, 'name' => $name($user_id, null),
                'days_in' => $p['days_in'] ?? 0, 'offsite' => $p['offsite'] ?? 0, 'guests_booked' => $p['guests_booked'] ?? 0,
            ];
        }
        usort($rows, static fn ($a, $b) => [$b['days_in'], $a['name']] <=> [$a['days_in'], $b['name']]);

        return [
            'office_days' => $n_days,
            'desks'       => $n_desks,
            'avg'         => (float) $avg,
            'pct'         => $n_desks && $n_days ? (int) round($total * 100 / ($n_days * $n_desks)) : 0,
            'busiest'     => $busiest,
            'people_in'   => count($staff_seen),
            'offsite_days' => $offsite_days,
            'by_period'   => array_values(array_map(static fn ($p) => ['label' => $p['label'], 'key' => $p['key'], 'avg' => round($p['sum'] / $p['days'], 1), 'days' => $p['days']], $periods)),
            'by_weekday'  => array_values(array_map(static fn ($w) => ['label' => $w['label'], 'avg' => $w['days'] ? round($w['sum'] / $w['days'], 1) : 0.0], $weekdays)),
            'by_desk'     => $by_desk,
            'offsite_by_period' => array_values($offsite_periods),
            'people'      => $rows,
            'guests'      => $guests,
        ];
    }

    public function person(array $f, int $user_id): array
    {
        $days  = $this->office_days($f);
        $desks = $this->desk_labels();
        $book  = $days ? $this->bookings($f) : [];
        $away  = $days ? $this->offsite($f) : [];

        $in = 0;
        $off = 0;
        $periods = $weekdays = $desk_days = $list = [];
        foreach (self::WEEKDAYS as $w => $label) {
            $weekdays[$w] = ['label' => $label, 'in' => 0, 'offsite' => 0, 'days' => 0];
        }

        foreach ($days as $d) {
            $p = self::period($d, $f['by']);
            $periods[$p['key']] ??= ['label' => $p['label'], 'key' => $p['key'], 'in' => 0, 'offsite' => 0];
            $w = (int) (new \DateTimeImmutable($d))->format('N');
            $weekdays[$w]['days']++;

            // Unlike office()'s counts, a person's own day in still counts a
            // booking on a since-deleted desk, and its label still shows.
            $mine  = array_values(array_unique($book[$d]['staff'][$user_id] ?? []));
            $entry = $away[$d][$user_id] ?? null;

            if ($mine) {
                $in++;
                $periods[$p['key']]['in']++;
                $weekdays[$w]['in']++;
                foreach ($mine as $desk) {
                    $desk_days[$desk] = ($desk_days[$desk] ?? 0) + 1;
                }
            }
            if ($entry) {
                $off++;
                $periods[$p['key']]['offsite']++;
                $weekdays[$w]['offsite']++;
            }
            if ($mine || $entry) {
                $labels = array_map(static fn ($id) => $desks['labels'][$id] ?? '?', $mine);
                sort($labels);
                $list[] = [
                    'date'  => $d,
                    'label' => (new \DateTimeImmutable($d))->format('D M j, Y'),
                    'desk'  => implode(', ', $labels),
                    'place' => $entry['location'] ?? '',
                    'hours' => $mine && $entry ? $entry['hours'] : '',
                ];
            }
        }

        $usual = [];
        foreach ($weekdays as $w) {
            if ($w['days'] > 0 && $w['in'] * 2 >= $w['days']) {
                $usual[] = $w['label'];
            }
        }

        $top = null;
        foreach ($desk_days as $id => $n) {
            $label = $desks['labels'][$id] ?? '?';
            if ($top === null || $n > $top['days'] || ($n === $top['days'] && strcmp($label, $top['desk']) < 0)) {
                $top = ['desk' => $label, 'days' => $n];
            }
        }

        return [
            'office_days'  => count($days),
            'days_in'      => $in,
            'pct'          => $days ? (int) round($in * 100 / count($days)) : 0,
            'offsite_days' => $off,
            'usual'        => $usual,
            'desk'         => $top,
            'by_period'    => array_values($periods),
            'by_weekday'   => array_values(array_map(static fn ($w) => ['label' => $w['label'], 'in' => $w['in'], 'offsite' => $w['offsite']], $weekdays)),
            'days'         => array_reverse($list),
            'rooms'        => $this->person_rooms($f, $user_id),
        ];
    }

    /**
     * This person's own live room bookings (status 'booked', not deleted)
     * whose window touches the period, newest first — "Your room
     * bookings". Not limited to office_days(): a room may be booked on a
     * weekend or a holiday, unlike a desk day.
     *
     * @return list<array{date: string, room: string, from: string, to: string}>
     */
    private function person_rooms(array $f, int $user_id): array
    {
        if ($user_id <= 0) {
            return [];
        }

        $rows = $this->db->select(
            "SELECT r.starts_at, r.ends_at, s.name
               FROM spaces_bookings r
               JOIN spaces s ON s.spaces_id = r.spaces_id
              WHERE r.status = 'booked' AND r.deleted = 0 AND r.slot_key IS NULL
                AND r.user_id = :user
                AND r.starts_at < :period_end AND r.ends_at > :period_start
              ORDER BY r.starts_at",
            ['user' => $user_id, 'period_start' => $f['from'], 'period_end' => self::day_after($f['through'])]
        ) ?: [];

        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                'date' => substr((string) $r['starts_at'], 0, 10),
                'room' => (string) $r['name'],
                'from' => date('g:i A', (int) strtotime((string) $r['starts_at'])),
                'to'   => date('g:i A', (int) strtotime((string) $r['ends_at'])),
            ];
        }

        return array_reverse($out);
    }

    /**
     * Room usage over the period: every live room booking (status =
     * 'booked', deleted = 0 — a pending, denied or canceled booking is
     * never usage) whose window overlaps [from, through], the part of it
     * INSIDE the period counted (clipped in PHP, never DATEDIFF/DATE_ADD —
     * root CLAUDE.md, "SQL must run on MySQL 8 and on SQLite").
     *
     * busiest is the single day (within the period) this room had the most
     * clipped hours on, formatted for display; '' when the room had none.
     *
     * @return array{rows: list<array{spaces_id:int, name:string, bookings:int, hours:float, busiest:string}>, total_hours: float}
     */
    public function rooms(array $f): array
    {
        $period_start = $f['from'];
        $period_end   = self::day_after($f['through']);

        $rows = $this->db->select(
            "SELECT r.spaces_id, r.starts_at, r.ends_at, s.name
               FROM spaces_bookings r
               JOIN spaces s ON s.spaces_id = r.spaces_id
              WHERE r.status = 'booked' AND r.deleted = 0 AND r.slot_key IS NULL
                AND r.starts_at < :period_end AND r.ends_at > :period_start",
            ['period_start' => $period_start, 'period_end' => $period_end]
        ) ?: [];

        $period_start_ts = (int) strtotime($period_start . ' 00:00:00');
        $period_end_ts   = (int) strtotime($period_end . ' 00:00:00');

        $rooms = [];
        $total_hours = 0.0;

        foreach ($rows as $r) {
            $id       = (int) $r['spaces_id'];
            $start_ts = max($period_start_ts, (int) strtotime((string) $r['starts_at']));
            $end_ts   = min($period_end_ts, (int) strtotime((string) $r['ends_at']));
            $hours    = max(0, $end_ts - $start_ts) / 3600;

            $rooms[$id]['name']            ??= (string) $r['name'];
            $rooms[$id]['bookings']          = ($rooms[$id]['bookings'] ?? 0) + 1;
            $rooms[$id]['hours']             = ($rooms[$id]['hours'] ?? 0.0) + $hours;
            //Bucketed by the clipped window's own start day — a booking
            //that crosses midnight counts toward the day it started, same
            //as a desk day or an off-site entry never splits across two.
            $day                             = date('Y-m-d', $start_ts);
            $rooms[$id]['by_day'][$day]      = ($rooms[$id]['by_day'][$day] ?? 0.0) + $hours;

            $total_hours += $hours;
        }

        $out = [];
        foreach ($rooms as $id => $r) {
            $out[] = [
                'spaces_id' => $id,
                'name'      => $r['name'],
                'bookings'  => $r['bookings'],
                'hours'     => round($r['hours'], 1),
                'busiest'   => self::busiest_day_label($r['by_day']),
            ];
        }
        usort($out, static fn ($a, $b) => [$b['hours'], $a['name']] <=> [$a['hours'], $b['name']]);

        return ['rows' => $out, 'total_hours' => round($total_hours, 1)];
    }

    /** @param array<string,float> $by_day date (Y-m-d) => hours that day */
    private static function busiest_day_label(array $by_day): string
    {
        $best_day   = null;
        $best_hours = -1.0;
        foreach ($by_day as $day => $hours) {
            if ($hours > $best_hours || ($hours === $best_hours && ($best_day === null || $day < $best_day))) {
                $best_hours = $hours;
                $best_day   = $day;
            }
        }

        return $best_day !== null ? date('D M j, Y', (int) strtotime($best_day)) : '';
    }

    /**
     * One row per desk booking (Type Desk), per off-site entry (Type
     * Off-site, office days only) and per room booking (Type Room, any
     * day) in the period; $f['person'] > 0 keeps only that person's rows.
     * Sorted by date, then person, then type.
     *
     * @return list<array{0:string,1:string,2:string,3:string,4:string,5:string,6:string,7:string}>
     */
    public function csv_rows(array $f, callable $name): array
    {
        $only = (int) $f['person'];
        $rows = [];

        $days = $this->office_days($f);
        if ($days) {
            $desks  = $this->desk_labels()['labels'];
            $is_day = array_flip($days);

            //Like person(), and unlike office()'s counts: a booking on a
            //since-deleted desk is still that person's day and is still
            //listed here (as '?' if the desk's own label is gone too).
            foreach ($this->db->select(
                "SELECT b.spaces_id, b.user_id, b.users_external_id, b.submitter_user_id, b.starts_at
                   FROM spaces_bookings b
                  WHERE b.slot_key IS NOT NULL
                    AND b.starts_at >= :from AND b.starts_at < :through_next
                    AND (b.user_id > 0 OR b.users_external_id > 0 OR b.submitter_user_id > 0)",
                ['from' => $f['from'], 'through_next' => self::day_after($f['through'])]
            ) ?: [] as $r) {
                $d = substr((string) $r['starts_at'], 0, 10);
                if (!isset($is_day[$d])) {
                    continue;
                }
                $guest  = (int) ($r['users_external_id'] ?? 0);
                $person = $guest > 0 ? 0 : ((int) ($r['user_id'] ?? 0) ?: (int) $r['submitter_user_id']);
                if ($only > 0 && $person !== $only) {
                    continue;
                }
                $rows[] = [$d, self::WEEKDAYS[(int) (new \DateTimeImmutable($d))->format('N')],
                    $guest > 0 ? $name(0, $guest) . ' (guest)' : $name($person, null), 'Desk',
                    $desks[(int) $r['spaces_id']] ?? '?', '', '', $name((int) $r['submitter_user_id'], null)];
            }

            foreach ($this->offsite($f) as $d => $people) {
                if (!isset($is_day[$d])) {
                    continue;
                }
                foreach ($people as $user_id => $e) {
                    if ($only > 0 && $user_id !== $only) {
                        continue;
                    }
                    $rows[] = [$d, self::WEEKDAYS[(int) (new \DateTimeImmutable($d))->format('N')], $name($user_id, null), 'Off-site', '', $e['location'], $e['hours'], ''];
                }
            }
        }

        //Room bookings: any day in the period, not just office days — a
        //room can be booked on a weekend. Never pending/denied/canceled.
        foreach ($this->db->select(
            "SELECT r.user_id, r.users_external_id, r.submitter_user_id, r.starts_at, r.ends_at, s.name
               FROM spaces_bookings r
               JOIN spaces s ON s.spaces_id = r.spaces_id
              WHERE r.status = 'booked' AND r.deleted = 0 AND r.slot_key IS NULL
                AND r.starts_at < :period_end AND r.ends_at > :period_start",
            ['period_start' => $f['from'], 'period_end' => self::day_after($f['through'])]
        ) ?: [] as $r) {
            $guest  = (int) ($r['users_external_id'] ?? 0);
            $person = $guest > 0 ? 0 : ((int) ($r['user_id'] ?? 0) ?: (int) $r['submitter_user_id']);
            if ($only > 0 && $person !== $only) {
                continue;
            }
            $d = substr((string) $r['starts_at'], 0, 10);
            $rows[] = [$d, self::weekday_label($d),
                $guest > 0 ? $name(0, $guest) . ' (guest)' : $name($person, null), 'Room',
                (string) $r['name'], '', self::room_hours((string) $r['starts_at'], (string) $r['ends_at']), $name((int) $r['submitter_user_id'], null)];
        }

        usort($rows, static fn ($a, $b) => [$a[0], $a[2], $a[3]] <=> [$b[0], $b[2], $b[3]]);

        return $rows;
    }

    /** "Mon".."Sun" — unlike WEEKDAYS (Monday–Friday only), a room booking can fall on any day. */
    private static function weekday_label(string $date): string
    {
        return match ((int) (new \DateTimeImmutable($date))->format('N')) {
            1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', default => 'Sun',
        };
    }

    /** "9:00–10:30", the CSV's plain (no AM/PM) room-hours cell. */
    private static function room_hours(string $starts_at, string $ends_at): string
    {
        return date('g:i', (int) strtotime($starts_at)) . '–' . date('g:i', (int) strtotime($ends_at));
    }

    /** $date's calendar day plus one, Y-m-d — computed in PHP, never DATE_ADD. */
    private static function day_after(string $date): string
    {
        return date('Y-m-d', (int) strtotime($date . ' +1 day'));
    }

    /**
     * A CSV a spreadsheet opens cleanly, copied from Bluesheets\Reports::csv().
     */
    public static function csv(array $header, array $rows): string
    {
        $out = fopen('php://temp', 'r+');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, $header, escape: '');
        foreach ($rows as $row) {
            fputcsv($out, array_map([self::class, 'csv_cell'], $row), escape: '');
        }
        rewind($out);
        $csv = (string) stream_get_contents($out);
        fclose($out);

        return $csv;
    }

    /** Copied from Bluesheets\Reports::csv_cell(). */
    public static function csv_cell(mixed $value): string
    {
        $value = (string) $value;

        return (!is_numeric($value) && preg_match('/^[=+\-@\t\r]/', $value) === 1) ? "'" . $value : $value;
    }
}
