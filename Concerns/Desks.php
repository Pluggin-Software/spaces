<?php
declare(strict_types=0);

namespace estuaries_modules\Spaces\Concerns;

use estuaries\Authentication;
use estuaries\Settings;
use estuaries\Templater;
use estuaries\User;
use estuaries_modules\Spaces\Holidays;
use estuaries_modules\Spaces\Importer;
use estuaries_modules\Spaces\OffSite;
use estuaries_modules\Spaces\Switchover;

/**
 * The desk week and the booking page's tabs, moved from Desk Reservations
 * (get_current_date_range(), get_this_week_range(), week_navigator(),
 * day_of_week_array_generator(), display_form_list(), initial_week(),
 * get_week_ajax(), week_days(), viewer(), week_table(),
 * first_open_column(), booking_answer(), desk_row(), desk_view(),
 * person_name(), upcoming_strip()), with `DeskReservations_desks` renamed
 * to the shared `spaces` table (Inventory::all('desk')) and
 * `DeskReservations`/`Deskreservations_holidays` renamed to
 * `spaces_bookings`/`spaces_holidays` (DeskBookings::between(),
 * Holidays::between()).
 *
 * Part of the Spaces class, split out by topic; runs as Spaces, with all of
 * its properties and methods — db, core, session, links, module_path,
 * is_admin, $answer_week, access(), inventory(), desk_bookings(),
 * users_external(), default_to_me() — belonging to the host class, plus
 * Forms' csrf()/attr() (Spaces::class uses Forms directly) and the private
 * json() at the bottom of Spaces.php.
 *
 * The floor plan under the week is Concerns\Plan's floor_plan(), handed
 * every live space (desks and rooms).
 */
trait Desks
{
    /** @var array<string,string> names looked up this request (person_name()) */
    private array $desk_names = [];

    /*
     * ------------------------------------------------------------- the week
     */

    /** The week holding $this_unix_timestamp, as a title and the days under it. */
    public function get_current_date_range($this_unix_timestamp = null)
    {
        $this_unix_timestamp = $this_unix_timestamp ?? time();

        $first_week_startd = $this->get_this_week_range($this_unix_timestamp);
        $first_week_start = $first_week_startd['start'];
        $pay_period['week'] = $this->day_of_week_array_generator($first_week_start);
        $pay_period['datestart'] = $first_week_start;

        $pay_period['title'] = date('l M d, Y', strtotime('+1 day', $first_week_start)) . ' - ' . date('l M d, Y', strtotime('+5 days', $first_week_start));

        return $pay_period;
    }

    /** The Sunday that starts the week holding $current_timestamp, midnight. */
    public function get_this_week_range($current_timestamp = null)
    {
        if ($current_timestamp === '' || !isset($current_timestamp)) {
            $current_timestamp = time();
        }

        //week_navigator() posts this back from the rendered data-datestart, so
        //it arrives as a numeric string.
        $current_timestamp = (int) $current_timestamp;

        if (date('D', $current_timestamp) <> 'Sun') {
            $current_week_start = strtotime('last sunday', $current_timestamp);
        } else {
            $current_week_start = strtotime('today', $current_timestamp);
        }

        return ['start' => $current_week_start];
    }

    /**
     * The week bar's Previous/Next click, and the strip's "Show": whom the
     * grid is drawn for is read the same way everything else reads it
     * (default_to_me()), so changing week never loses who is being booked
     * for. Any signed-in person may look — the same bar everyone sees.
     */
    public function week_navigator($get = [], $post = [])
    {
        if (!$this->access()->signed_in()) {
            return $this->login_prompt();
        }
        $post = $this->default_to_me($post);

        $now = $post['current_week_start'] ?? time();
        $direction = $post['direction'] ?? 'next';
        $current_date = $this->get_this_week_range($now);

        //"Show" in the strip: straight to the week holding that date.
        $week_of = \DateTime::createFromFormat('!Y-m-d', (string) ($post['week_of'] ?? ''));
        if ($week_of && $week_of->format('Y-m-d') === $post['week_of']) {
            $new_week_start = $this->get_this_week_range($week_of->getTimestamp())['start'];
        } elseif ($direction === 'next') {
            $new_week_start = strtotime('next sunday', $current_date['start']);
        } else {
            $new_week_start = strtotime('last sunday', $current_date['start']);
        }

        $date_range_array = $this->get_current_date_range($new_week_start);

        return $this->display_form_list($date_range_array, $post);
    }

    /**
     * Monday through Friday of the week starting $week_start_date (a
     * Sunday), each a plain date or, for a holiday, ['holiday' => date].
     * Holidays come from Holidays::between(), Monday through Friday only —
     * the only five dates this ever checks.
     */
    public function day_of_week_array_generator($week_start_date)
    {
        $dayoff = (new Holidays($this->db))->between(
            date('Y-m-d', strtotime('+1 day', $week_start_date)),
            date('Y-m-d', strtotime('+5 days', $week_start_date))
        );

        $return_array = ['days' => []];
        $this_day = $week_start_date;
        for ($n = 1; $n < 7; $n++) {
            if (!in_array(date('D', $this_day), ['Sat', 'Sun'], true)) {
                if (!in_array(date('Y-m-d', $this_day), $dayoff, true)) {
                    $return_array['days'][] = date('Y-m-d', $this_day);
                } else {
                    $return_array['days'][]['holiday'] = date('Y-m-d', $this_day);
                }
            }
            $this_day = strtotime('+1 DAY', $this_day);
        }

        return $return_array;
    }

    /** The week bar and the week's table, drawn together so the page needs no second request. */
    public function display_form_list($date_range = [], array $post = []): string
    {
        $temp['content'] = $date_range;
        $temp['table']   = $this->week_table($this->week_days((int) $date_range['datestart']), $post);

        return Templater::fill_template($this->module_path . '/assets/templates/desk-form.twig', null, $temp);
    }

    /** The week bar and week table for right now, as rout_index() draws it. */
    public function initial_week()
    {
        $date_range_array = $this->get_current_date_range(time());

        return $this->display_form_list($date_range_array, $this->default_to_me([]));
    }

    /**
     * The week the page is showing, as one table, in one request
     * (javascript.js' 30-second poll). Posts `week_start`, the unix time
     * the page rendered as data-datestart. Answers JSON:
     * {"table": "<html>", "strip": "<html>"}, or {"signed_out": "<prompt html>"}.
     */
    public function get_week_ajax($get = [], $post = []): string
    {
        if (!$this->access()->signed_in()) {
            return $this->json(['signed_out' => $this->login_prompt()]);
        }

        $post  = $this->default_to_me($post);
        $start = (int) ($post['week_start'] ?? 0);

        return $this->json([
            'table' => $this->week_table($this->week_days($start > 0 ? $start : time()), $post),
            'strip' => $this->upcoming_strip($post),
        ]);
    }

    /**
     * Monday to Friday of the week holding $timestamp.
     *
     * @return list<array{date: string, holiday: bool}>
     */
    public function week_days(int $timestamp): array
    {
        $start = $this->get_this_week_range($timestamp)['start'];
        $days  = [];

        foreach ($this->day_of_week_array_generator($start)['days'] ?? [] as $day) {
            $days[] = is_array($day)
                ? ['date' => $day['holiday'], 'holiday' => true]
                : ['date' => $day, 'holiday' => false];
        }

        return $days;
    }

    /**
     * Whom the grid is drawn for: a staff member, or a guest named by email.
     *
     * @return array{0: array{type: string, id: mixed}, 1: string} who, and a note to show
     */
    private function viewer(array $post): array
    {
        if (isset($post['user_other_email']) && trim((string) $post['user_other_email']) > '') {
            //they exist: view the week as this guest
            if ($extuser = $this->users_external()->get_user_by_email($post['user_other_email'])) {
                return [['type' => 'external', 'id' => $extuser[0]['users_external_id']], ''];
            }

            //They don't exist yet; booking a desk for them creates them. Until
            //then the grid is drawn for the staff member.
            $safe_email = htmlspecialchars((string) $post['user_other_email'], ENT_QUOTES);

            return [
                ['type' => 'internal', 'id' => $post['user_id'] ?? null],
                "<p class='es_sp_message es_sp_message_info'>There is no guest with the email {$safe_email} yet. Booking a desk for them adds them.</p>",
            ];
        }

        return [['type' => 'internal', 'id' => $post['user_id'] ?? null], ''];
    }

    /**
     * The week as a table: desks down the side, days across the top. One
     * real <table> with row and column headers, role="grid" — see
     * week-table.twig's own doc comment for the keyboard model.
     *
     * Reads the week in three places — Inventory::all('desk'), the
     * viewer's assigned desk (Inventory::assigned_desk()), the week's
     * bookings (DeskBookings::between(), one call for the whole week, not
     * one per day) — plus Off-Site's own one-call week().
     *
     * @param list<array{date: string, holiday: bool}> $days
     */
    public function week_table(array $days, array $post, ?array $message = null): string
    {
        [$reservingfor, $note] = $this->viewer($post);

        $today = date('Y-m-d');
        $open  = array_values(array_filter($days, fn ($d) => !$d['holiday']));

        $desks_db = $this->inventory()->all('desk');

        //The assigned desk of the person the grid is drawn for. A guest has
        //none.
        $mydesk = null;
        if ($reservingfor['type'] === 'internal' && (int) $reservingfor['id'] > 0) {
            $assigned = $this->inventory()->assigned_desk((int) $reservingfor['id']);
            $mydesk   = $assigned['spaces_id'] ?? null;
        }

        //Oldest first within a day (DeskBookings::between()'s own order), so
        //a double-booked desk shows whoever took it first.
        $bookings = [];
        if ($open) {
            foreach ($this->desk_bookings()->between($open[0]['date'], end($open)['date']) as $reserve) {
                $date    = $reserve['date'];
                $desk_id = $reserve['spaces_id'];
                if (isset($bookings[$date][$desk_id])) {
                    continue;
                }
                $external = (int) ($reserve['users_external_id'] ?? 0) > 0;
                $holder   = (int) ($reserve['user_id'] ?? 0) ?: (int) $reserve['submitter_user_id'];

                $bookings[$date][$desk_id] = [
                    'user_id'           => $external ? null : $holder,
                    'users_external_id' => $external ? (int) $reserve['users_external_id'] : null,
                    // Minor 5 (final review): carried so desk_view() can
                    // tell whether the SIGNED-IN viewer (not merely the
                    // person the grid is drawn for) may cancel this
                    // particular booking.
                    'submitter_user_id' => (int) ($reserve['submitter_user_id'] ?? 0),
                    'name'              => $external
                        ? $this->person_name(null, (int) $reserve['users_external_id']) . ' (guest)'
                        : $this->person_name($holder),
                ];
            }
        }

        //Off-Site: the week's entries, one read, for the row under the
        //desks and for the hours a desk cell shows when its holder is both.
        $off = $open ? (new OffSite($this->db))->week($open[0]['date'], end($open)['date']) : [];
        $me  = $this->access()->me();

        //the column headers
        $columns = [];
        foreach ($days as $i => $day) {
            $columns[$i] = [
                'col'     => $i + 1,
                'date'    => $day['date'],
                'short'   => date('D M j', strtotime($day['date'])),
                'long'    => date('l, F j', strtotime($day['date'])),
                'weekday' => date('l', strtotime($day['date'])),
                'holiday' => $day['holiday'],
                'today'   => $day['date'] === $today,
                'past'    => $day['date'] < $today,
                'free'    => 0,
            ];
        }

        //one row per desk, one cell per day
        $rows  = [];
        $first = null;
        foreach ($desks_db as $desk) {
            $row = $this->desk_row($desk);
            foreach ($columns as $i => $col) {
                if ($col['holiday']) {
                    $row['cells'][] = ['holiday' => true, 'col' => $col['col']];
                    continue;
                }
                $cell = $this->desk_view($desk, $bookings[$col['date']] ?? [], $reservingfor, $mydesk, $col['past'], $col['date']);
                //the holder is off-site that day too: their desk hours, shown and spoken
                $holder = $bookings[$col['date']][(int) $desk['spaces_id']]['user_id'] ?? null;
                $away   = $holder ? ($off[$col['date']][(int) $holder] ?? null) : null;
                if ($away && $away['desk_from'] && $away['desk_to']) {
                    $cell['hours']      = htmlspecialchars(OffSite::hours_short($away['desk_from'], $away['desk_to']), ENT_QUOTES);
                    $cell['hours_long'] = htmlspecialchars(', at the desk ' . OffSite::hours_long($away['desk_from'], $away['desk_to']), ENT_QUOTES);
                }
                $cell['col']  = $col['col'];
                $cell['day']  = $col['long'];
                $cell['desk'] = $row['name'];
                if ($cell['state'] === 'free' && !$col['past']) {
                    $columns[$i]['free']++;
                }
                //The table's one tab stop, until javascript.js takes over: the
                //first desk that can be pressed.
                if ($first === null && $cell['bookable']) {
                    $first = true;
                    $cell['tabstop'] = true;
                }
                $row['cells'][] = $cell;
            }
            $rows[] = $row;
        }

        //The Off-Site row: plain text, printed autoescaped by the template.
        $offsite_row = [];
        foreach ($columns as $col) {
            if ($col['holiday']) {
                $offsite_row[] = ['holiday' => true, 'col' => $col['col']];
                continue;
            }

            $list   = $off[$col['date']] ?? [];
            $mine   = isset($list[$me]);
            $count  = count($list);
            $others = array_values(array_filter(array_keys($list), fn ($u) => $u !== $me));
            $names  = implode(', ', array_map(fn ($u) => explode(' ', $this->person_name((int) $u))[0], $others));

            $state = match (true) {
                $mine         => 'off-you',
                $count > 0    => 'off-some',
                $col['past']  => 'off-none',
                default       => 'off-add',
            };
            $short = match ($state) {
                'off-you'  => 'You',
                'off-some' => "{$count} off-site",
                'off-none' => 'None',
                default    => 'Add',
            };
            $before = "{$col['long']}, Off-Site: ";
            $after  = match ($state) {
                'off-you'  => ($others
                        ? ', with ' . count($others) . (count($others) === 1 ? ' other' : ' others')
                        : ', at ' . $list[$me]['location'])
                    . ($col['past'] ? '.' : '. Select to see or change.'),
                'off-some' => $col['past'] ? '.' : '. Select to see who, or add yourself.',
                'off-none' => '.',
                default    => '. Select to add yourself.',
            };

            $offsite_row[] = [
                'col'       => $col['col'],
                'date'      => $col['date'],
                'state'     => $state,
                'short'     => $short,
                'names'     => $mine && !$others ? $list[$me]['location'] : ($mine ? '+ ' . count($others) . ' more' : $names),
                'before'    => $before,
                'after'     => $after,
                'pressable' => $state !== 'off-none',
                'past'      => $col['past'],
            ];
        }

        return Templater::fill_template($this->module_path . '/assets/templates/week-table.twig', null, [
            'columns'      => $columns,
            'rows'         => $rows,
            //every live space, desks then rooms (Concerns\Plan)
            'plan'         => $this->floor_plan($this->inventory()->all(), $rows, $columns),
            'desk_count'   => count($rows),
            'note'         => $note,
            'message'      => $message['text'] ?? null,
            'message_type' => $message['type'] ?? null,
            //the day a phone shows first: today, else the first day still to come
            'show_col'     => $this->first_open_column($columns),
            'offsite'      => $offsite_row,
        ]);
    }

    /** The column a phone opens on: today if open, else the next open day, else the first. */
    private function first_open_column(array $columns): int
    {
        foreach ($columns as $col) {
            if (!$col['holiday'] && !$col['past']) {
                return $col['col'];
            }
        }

        return $columns[0]['col'] ?? 1;
    }

    /**
     * What a click answers: the outcome, and the week redrawn around it.
     * JSON {"message": {"text", "type"}, "date", "table", "strip"}.
     * Replaces Task 5's stub, which left table/strip empty.
     */
    private function booking_answer(?array $message, array $view_post, ?string $date): string
    {
        $date = $date ?: date('Y-m-d');
        //The week on screen, when the page said which: a Cancel in the
        //strip can be for a date in another week, and redrawing THAT week
        //would put the wrong days under the week bar.
        $ts = $this->answer_week ?: (strtotime($date) ?: time());

        return $this->json([
            'message' => $message,
            'date'    => $date,
            'table'   => $this->week_table($this->week_days($ts), $view_post, $message),
            'strip'   => $this->upcoming_strip($view_post),
        ]);
    }

    /**
     * A desk's row header: its name, what it has, whose it is, and its
     * note. Said once per row rather than in every cell.
     */
    private function desk_row(array $desk): array
    {
        $e  = fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES);
        $id = (int) $desk['spaces_id'];

        $features = [];
        if (!empty($desk['standing_desk'])) {
            $features[] = ['icon' => 'fa-solid fa-person', 'text' => 'standing desk'];
        }
        $monitors = (int) ($desk['number_of_monitors'] ?? 0);
        if ($monitors > 0) {
            $features[] = ['icon' => 'fa-solid fa-tv', 'text' => $monitors === 1 ? '1 monitor' : "{$monitors} monitors", 'count' => $monitors > 1 ? $monitors : null];
        }
        if (!empty($desk['has_desktop_computer'])) {
            $features[] = ['icon' => 'fa-solid fa-computer-speaker', 'text' => 'desktop computer'];
        }
        if (!empty($desk['can_reserve_whole_office'])) {
            $features[] = ['icon' => 'fa-solid fa-house-user', 'text' => 'whole room can be booked'];
        }

        $owner = (int) ($desk['user_id'] ?? 0);

        return [
            'id'         => $id,
            'name'       => $e(trim($desk['room_number'] . '-' . $desk['desk_number'])),
            'owner'      => $owner > 0 ? $e($this->person_name($owner)) : '',
            'features'   => array_map(fn ($f) => ['icon' => $f['icon'], 'text' => $e($f['text']), 'count' => $f['count'] ?? null], $features),
            'comment'    => trim((string) ($desk['comments'] ?? '')) !== '' ? $e(trim($desk['comments'])) : '',
            'comment_id' => 'es_sp_note_' . $id,
            'cells'      => [],
        ];
    }

    /**
     * One desk on one day, as the person the grid is drawn for sees it.
     *
     * Exactly one state, each drawn differently AND named in words:
     *
     *   free         bookable                       "Free"
     *   mine         booked for this person         ✓ {name}
     *   taken        booked by someone else         {name}
     *   assigned-in  someone's assigned desk, in    "In office"
     *   assigned     someone's assigned desk, out   "Not in"
     *   unavailable  free, but this person has an assigned desk elsewhere
     *
     * A past day keeps the state and loses the action.
     */
    private function desk_view(array $desk, array $reservations, array $reservingfor, $mydesk, bool $past, string $date): array
    {
        $id    = (int) $desk['spaces_id'];
        $owner = (int) ($desk['user_id'] ?? 0);
        $held  = $reservations[$id] ?? null;

        $is_mine = $held && ($reservingfor['type'] === 'external'
            ? (int) $held['users_external_id'] === (int) $reservingfor['id']
            : $held['user_id'] !== null && (int) $held['user_id'] === (int) $reservingfor['id']);

        $owner_name = $owner > 0 ? $this->person_name($owner) : '';

        if ($held && $is_mine) {
            [$state, $before, $short] = ['mine', 'Booked for ', $held['name']];
        } elseif ($held && $owner > 0 && (int) $held['user_id'] === $owner) {
            [$state, $before, $short] = ['assigned-in', $owner_name . ', ', 'In office'];
        } elseif ($held) {
            [$state, $before, $short] = ['taken', 'Booked by ', $held['name']];
        } elseif ($owner > 0 && !($reservingfor['type'] === 'internal' && (int) $reservingfor['id'] === $owner)) {
            [$state, $before, $short] = ['assigned', 'Assigned to ' . $owner_name . ', ', 'Not in'];
        } elseif ($mydesk && (int) $mydesk !== $id) {
            [$state, $before, $short] = ['unavailable', '', 'Not available'];
        } else {
            [$state, $before, $short] = ['free', '', 'Free'];
        }

        $bookable = !$past && in_array($state, ['free', 'mine'], true);

        // Minor 5 (final review, Kevin 2026-12-07, "Own bookings only"):
        // 'mine' means the grid is drawn for the PICKER's target person,
        // not necessarily the signed-in viewer -- the two differ when
        // viewing/booking for a colleague. Offering a cancel action here
        // is only ever safe when the viewer could actually use it, so a
        // held desk the viewer may not cancel (not its own, not its
        // submitter's, not an admin) is shown but never bookable, the
        // same as 'taken'.
        if ($bookable && $state === 'mine' && !$this->access()->may_cancel($held['user_id'] ?? null, $held['submitter_user_id'] ?? null)) {
            $bookable = false;
        }

        $after = match (true) {
            $state === 'unavailable'     => ': they have an assigned desk.',
            !$bookable                   => '.',
            $state === 'mine'            => '. Select to cancel.',
            default                      => '. Select to book.',
        };

        $e = fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES);

        return [
            'id'       => $id,
            'date'     => $date,
            'state'    => $state,
            'short'    => $e($short),
            'before'   => $e($before),
            'after'    => $e($after),
            'status'   => $e($before . $short),
            'action'   => $state === 'mine' ? 'cancel' : 'book',
            'bookable' => $bookable,
            'past'     => $past,
        ];
    }

    /**
     * A person's display name: staff by user id ("First Last"), or a guest
     * by external id; "someone" when neither finds anyone. Looked up once
     * per request and cached here — DeskBookings::person_name() (Task 5)
     * keeps its own separate lookup for its own callers (title(), the
     * need_hours panel), since desk_bookings() is built fresh on every
     * call and so cannot cache across them.
     */
    public function person_name(?int $user_id, ?int $users_external_id = null): string
    {
        $key = $users_external_id ? "x{$users_external_id}" : "u{$user_id}";

        if (!isset($this->desk_names[$key])) {
            if ($users_external_id) {
                $row  = $this->db->select('SELECT username FROM users_external WHERE users_external_id = :id', ['id' => $users_external_id], true);
                $name = trim((string) ($row['username'] ?? ''));
            } else {
                $row  = $user_id ? $this->db->select('SELECT user_first, user_last FROM users WHERE user_id = :id', ['id' => $user_id], true) : [];
                $name = trim(($row['user_first'] ?? '') . ' ' . ($row['user_last'] ?? ''));
            }
            $this->desk_names[$key] = $name !== '' ? $name : 'someone';
        }

        return $this->desk_names[$key];
    }

    /**
     * "Your bookings" above the week: the upcoming bookings of whoever the
     * grid is drawn for, each with Show (jump the table to it) and Cancel.
     * Sent with every week answer, so it never disagrees with the table.
     */
    public function upcoming_strip(array $post): string
    {
        [$who] = $this->viewer($post);
        $me = $this->access()->me();

        $is_me = $who['type'] === 'internal' && (int) $who['id'] === $me;
        $name  = $who['type'] === 'external'
            ? $this->person_name(null, (int) $who['id'])
            : $this->person_name((int) $who['id']);

        $list = $this->desk_bookings()->upcoming($who);

        return Templater::fill_template($this->module_path . '/assets/templates/upcoming.twig', null, [
            'title' => $is_me ? 'Your upcoming bookings' : 'Upcoming bookings for ' . htmlspecialchars($name, ENT_QUOTES),
            'rows'  => $list['rows'],
            'more'  => $list['more'],
            //a later task's Reports screen; always the signed-in person's own
            'report_url' => $this->links['reports'] ?? '',
        ]);
    }

    /**
     * The "Booking for" picker's fields, shared by the desk page
     * (rout_index()) and the Rooms page (rout_rooms(), Concerns\Rooms):
     * the same ids and classes, so one BookingFor (javascript.js) binds to
     * whichever page rendered them — the two never share a page, so the
     * duplicate ids are never both in the DOM at once.
     *
     * @return array{userdrop:string,user_other_email:string,user_other_name:string,me_id:int,me_name:string}
     */
    private function booking_for_vars(): array
    {
        $usr = new User($this->core, $this->get, $this->post, $this->session);

        $vars = [];
        //null, not 0: select_drop() asks isset($required), so a 0 still drew
        //"Staff member *" — and the field is optional when booking for a guest.
        $vars['userdrop'] = $usr->user_drop(
            $this->session['user']['user_id'] ?? null,
            'Staff member',
            'user_id',
            null,
            select_id: 'useridd',
            alternate_no_select_label: 'Choose a staff member'
        );
        $vars['user_other_email'] = $this->text_type_ahead_autocomplete(
            'Guest email',
            'user_other_email',
            null,
            'user_other_email',
            'email',
            extra_attributes: ['placeholder' => 'Start typing to find a guest'],
            useclass_to_get_array: 'estuaries\\UsersExternal',
            usemethod_to_get_array: 'ajax_get_user_by_email'
        );
        $vars['user_other_name'] = $this->text(
            'Guest name',
            'user_other_name',
            null,
            'user_other_name',
            extra_attributes: ['placeholder' => 'First and last name', 'autocomplete' => 'off']
        );

        $me = $this->access()->me();
        $vars['me_id']   = $me;
        $vars['me_name'] = htmlspecialchars($this->person_name($me), ENT_QUOTES);

        return $vars;
    }

    /**
     * The booking page's tab bar (rout_index()): Desks (this screen),
     * Rooms (a later task) and My bookings (a later task). $current marks
     * which tab is where the page landed — Desks when the site has any
     * live desk, else Rooms (least friction: a site with only rooms never
     * lands on an empty grid).
     */
    private function tabs_nav(string $current): string
    {
        $tabs = [
            'desks' => ['href' => $this->links['index'] ?? '', 'label' => 'Desks', 'icon' => 'fa-chair-office'],
            'rooms' => ['href' => $this->links['rooms'] ?? '', 'label' => 'Rooms', 'icon' => 'fa-door-open'],
            'mine'  => ['href' => $this->links['mine'] ?? '', 'label' => 'My bookings', 'icon' => 'fa-calendar-check'],
        ];

        //no desks: the page opens on Rooms, and a Desks tab would only lead
        //back there
        if ($current !== 'desks' && !$this->inventory()->all('desk')) {
            unset($tabs['desks']);
        }

        $out = '<div class="es_sp_tabbar"><nav class="es_sp_tabs" aria-label="Spaces">';
        foreach ($tabs as $key => $tab) {
            $is_current = $key === $current;
            $out .= '<a class="es_sp_tab' . ($is_current ? ' es_sp_tab_current' : '') . '" href="' . self::attr($tab['href']) . '"'
                  . ($is_current ? ' aria-current="page"' : '')
                  . '><i class="fa-solid ' . $tab['icon'] . '" aria-hidden="true"></i> ' . self::attr($tab['label']) . '</a>';
        }

        return $out . '</nav>' . $this->tools_html() . '</div>';
    }

    /**
     * The admin and approver buttons, the same on every tab: Settings and
     * Holidays had been on the Desks screen only and Reports on none, so a
     * site with no desks could reach neither. The importer's own link
     * joins them for a Spaces admin only, and only while there is
     * something to import and the Switch has not happened yet. After the
     * Switch, while a rollback is still available (SWITCHED_AT set), the
     * same slot shows "Switch and rollback" instead — to a Super User or
     * Admin only ([1, 2], never [Spaces] Admin, the same gate
     * submit_switch()/submit_rollback() enforce themselves): a Spaces
     * admin who is not a site admin sees neither link once Spaces is live.
     * The same link also shows while a Switch stopped partway (Fix round
     * 1, I1: Switchover::partial() — something to roll back, but
     * SWITCHED_AT never got set), since that is exactly when rollback is
     * most needed and rout_import()'s own screen shows the panel for it
     * even though spaces_live() itself is still false.
     */
    private function tools_html(): string
    {
        $tools    = [];
        $is_admin = $this->access()->is_admin();

        if ($is_admin) {
            $tools[] = ['manage', 'fa-gear', 'Manage'];
            $tools[] = ['holidays', 'fa-calendar-xmark', 'Holidays'];
        }
        if ($this->access()->is_approver()) {
            $tools[] = ['approvals', 'fa-calendar-check', 'Approvals'];
        }
        if ($is_admin) {
            $tools[] = ['reports', 'fa-chart-column', 'Reports'];
            $tools[] = ['settings', 'fa-sliders', 'Settings'];

            if (!$this->spaces_live() && Importer::sources_present($this->core)) {
                $tools[] = ['import', 'fa-file-import', 'Bring in desks and rooms'];
            }
        }

        $site_admin = Authentication::is_allowed($this->session['user_roles'] ?? [], [1, 2]);
        if ($site_admin) {
            $switched = $this->spaces_live() && Settings::get($this->core, Switchover::SWITCHED_AT) !== null;
            // Fix round 2, N5: partial() is a query of its own
            // (spaces_import_map, PAGE_BEFORE) — skip it once $switched
            // already answers the question, rather than asking twice.
            $partial = !$switched && (new Switchover($this->core, new Importer($this->core)))->partial();

            if ($switched || $partial) {
                $tools[] = ['import', 'fa-rotate-left', 'Switch and rollback'];
            }
        }

        if (!$tools) {
            return '';
        }

        $out = '<div class="es_sp_tools">';
        foreach ($tools as [$route, $icon, $label]) {
            $out .= '<a class="es_sp_tool" href="' . self::attr($this->links[$route] ?? '') . '">'
                  . '<i class="fa-solid ' . $icon . '" aria-hidden="true"></i> ' . $label . '</a>';
        }

        return $out . '</div>';
    }
}
