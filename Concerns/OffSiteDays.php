<?php
declare(strict_types=0);

namespace estuaries_modules\Spaces\Concerns;

use estuaries\Templater;
use estuaries_modules\Spaces\Holidays;
use estuaries_modules\Spaces\Inventory;
use estuaries_modules\Spaces\OffSite;

/**
 * Off-Site days (moved from Desk Reservations 1.14.0, spec
 * docs/superpowers/specs/2026-11-20-desk-reservations-offsite-design.md):
 * the day panel (offsite_panel), saving and removing an entry (save_offsite,
 * remove_offsite), opened in the core modal by javascript.js' OffSitePanel.
 * Storage and the hours/location rules live in OffSite (Task 5); who may
 * write whose entry, and which days, is decided here. The grid's own
 * Off-Site row — reading OffSite::week(), drawing the row, showing desk
 * hours on a cell when its holder is also off-site — is already built in
 * Concerns\Desks::week_table() (Task 6); this trait is only the panel and
 * its two writes.
 *
 * Part of the Spaces class, split out by topic; runs as Spaces, with its
 * db, session, module_path, links, answer_week, access(), desk_bookings(),
 * person_name(), booking_answer(), default_to_me() and Forms'
 * csrf()/type_ahead_select() belonging to the host class, plus the private
 * json() at the bottom of Spaces.php.
 */
trait OffSiteDays
{
    /**
     * The day panel, which javascript.js opens in the core modal. Gated on
     * may_use() like the other two handlers here and add_desk_booking()
     * (Task 5) — an off-site day is a Spaces thing to see or set, not
     * something any signed-in person gets for free, unlike the week grid
     * itself (week_navigator()/get_week_ajax(), Concerns\Desks, which any
     * signed-in person may look at).
     */
    public function offsite_panel($get = [], $post = []): string
    {
        if (!$this->access()->may_use()) {
            return $this->login_prompt();
        }

        $date = $this->offsite_day((string) ($post['date'] ?? ''));
        if ($date === null) {
            return '<p class="es_sp_message es_sp_message_error">That is not a day on the desk grid.</p>';
        }

        $for = $this->offsite_for($post);
        if ($for === null) {
            return '<p class="es_sp_message es_sp_message_error">That person could not be found.</p>';
        }

        return $this->offsite_panel_html($date, $for);
    }

    public function save_offsite($get = [], $post = []): string
    {
        if (!$this->access()->may_use()) {
            return $this->json(['signed_out' => $this->login_prompt()]);
        }

        $this->answer_week = max(0, (int) ($post['week_start'] ?? 0));
        $me  = $this->access()->me();
        $for = $this->offsite_for($post);
        if ($for === null) {
            return $this->json(['message' => ['text' => 'That person could not be found.', 'type' => 'error']]);
        }
        $date     = (string) ($post['date'] ?? '');
        $location = OffSite::clean_location((string) ($post['location'] ?? ''));
        $day      = $this->offsite_day($date);
        $has_desk = $day !== null && $this->desk_on($for, $day) !== null;

        if ($refusal = $this->offsite_refusal($date, $location, $has_desk, $post['desk_from'] ?? null, $post['desk_to'] ?? null)) {
            //A day the panel can be drawn for gets the panel back with the
            //reason and what was typed; anything else is a plain message.
            if ($day !== null && $day >= date('Y-m-d')) {
                return $this->json(['panel' => $this->offsite_panel_html($day, $for, $refusal, [
                    'location' => $location, 'desk_from' => $post['desk_from'] ?? null, 'desk_to' => $post['desk_to'] ?? null,
                ])]);
            }

            return $this->json(['message' => ['text' => $refusal, 'type' => 'error']]);
        }

        $from = $has_desk ? OffSite::time_value($post['desk_from'] ?? null) : null;
        $to   = $has_desk ? OffSite::time_value($post['desk_to'] ?? null) : null;

        if (!(new OffSite($this->db))->save($for, $me, $date, $location, $from, $to)) {
            return $this->json(['message' => ['text' => 'That did not save. Try again in a minute.', 'type' => 'error']]);
        }

        $short = date('D M j', strtotime($date));
        $text  = $for === $me ? "Saved: off-site {$short}." : 'Saved for ' . $this->person_name($for) . ": off-site {$short}.";

        return $this->booking_answer(['text' => $text, 'type' => 'success'], $this->default_to_me($post), $date);
    }

    public function remove_offsite($get = [], $post = []): string
    {
        if (!$this->access()->may_use()) {
            return $this->json(['signed_out' => $this->login_prompt()]);
        }

        $this->answer_week = max(0, (int) ($post['week_start'] ?? 0));
        $me  = $this->access()->me();
        $for = $this->offsite_for($post);
        if ($for === null) {
            return $this->json(['message' => ['text' => 'That person could not be found.', 'type' => 'error']]);
        }
        $date = (string) ($post['date'] ?? '');
        $day  = $this->offsite_day($date);

        if ($day === null) {
            return $this->json(['message' => ['text' => 'That is not a day on the desk grid.', 'type' => 'error']]);
        }
        if ($day < date('Y-m-d')) {
            return $this->json(['message' => ['text' => 'That day has passed, so it can no longer be changed.', 'type' => 'error']]);
        }

        (new OffSite($this->db))->remove($for, $day);

        $text = $for === $me ? 'Removed. Your desk booking, if any, stays.' : 'Removed ' . $this->person_name($for) . "'s off-site entry.";

        return $this->booking_answer(['text' => $text, 'type' => 'success'], $this->default_to_me($post), $day);
    }

    /**
     * Whose entry a request is about: the caller's own, unless an admin
     * names someone. Null when an admin named an id with no live account —
     * a stale or made-up id is never trusted as a real account (Desk
     * Reservations 1.14.0 review).
     */
    private function offsite_for(array $post): ?int
    {
        $me    = $this->access()->me();
        $named = (int) ($post['offsite_user_id'] ?? 0);

        if (!$this->access()->is_admin() || $named <= 0) {
            return $me;
        }

        $row = $this->db->select('SELECT user_id FROM user_registry WHERE user_id = :id AND deleted = 0', ['id' => $named], true);

        return !empty($row['user_id']) ? $named : null;
    }

    /** $date when it is a real Monday-to-Friday date, else null. Past days pass: the caller decides. */
    private function offsite_day(string $date): ?string
    {
        $parsed = \DateTime::createFromFormat('!Y-m-d', $date);

        return $parsed && $parsed->format('Y-m-d') === $date && (int) $parsed->format('N') <= 5 ? $date : null;
    }

    /** Why this entry cannot be saved, in words, or null. */
    private function offsite_refusal(string $date, string $location, bool $has_desk, $from, $to): ?string
    {
        if ($this->offsite_day($date) === null) {
            return 'That is not a day on the desk grid.';
        }
        if ($date < date('Y-m-d')) {
            return 'That day has passed, so it can no longer be changed.';
        }
        if ((new Holidays($this->db))->is_holiday($date)) {
            return 'The office is closed that day.';
        }
        if ($location === '') {
            return 'Say where you will be, so people know where to find you.';
        }
        if ($has_desk) {
            return OffSite::hours_problem(is_string($from) ? $from : null, is_string($to) ? $to : null);
        }

        return null;
    }

    /**
     * The desk $user_id has booked on $date, as the grid names it
     * ("0101-A"), or null. Moved from Desk Reservations' own desk_on(),
     * which read get_reservation() directly; now DeskBookings::for_person_on()
     * (Task 5) plus Inventory::label() (Task 2).
     */
    private function desk_on(int $user_id, string $date): ?string
    {
        foreach ($this->desk_bookings()->for_person_on($date, ['user_id' => $user_id]) as $r) {
            return Inventory::label(['kind' => 'desk', 'room_number' => $r['room_number'] ?? '', 'desk_number' => $r['desk_number'] ?? '']);
        }

        return null;
    }

    /**
     * The panel for one day: who is off-site, and the form for $for's entry.
     * $typed is what a refused save carried, so nothing typed is lost.
     */
    private function offsite_panel_html(string $date, int $for, ?string $error = null, ?array $typed = null): string
    {
        $me       = $this->access()->me();
        $offsite  = new OffSite($this->db);
        $entries  = $offsite->week($date, $date)[$date] ?? [];
        $entry    = $entries[$for] ?? null;
        $editable = $date >= date('Y-m-d');
        $desk     = $editable ? $this->desk_on($for, $date) : null;

        $list = [];
        foreach ($entries as $user_id => $e) {
            $list[] = [
                'name'  => $this->person_name($user_id),
                'where' => $e['location'],
                'hours' => $e['desk_from'] && $e['desk_to'] ? OffSite::hours_long($e['desk_from'], $e['desk_to']) : '',
                'you'   => $user_id === $me,
            ];
        }
        usort($list, fn ($a, $b) => strcasecmp($a['name'], $b['name']));

        return Templater::fill_template($this->module_path . '/assets/templates/offsite-panel.twig', null, [
            'date'      => $date,
            'long'      => date('l, F j', strtotime($date)),
            'list'      => $list,
            'editable'  => $editable,
            'is_me'     => $for === $me,
            'for_name'  => $this->person_name($for),
            'for_id'    => $for,
            //built by Forms::type_ahead_select(); its OPTION TEXT is left
            //alone by that method, so offsite_person_picker() escapes it
            //itself before this ever reaches the template
            'picker'    => $this->access()->is_admin() && $editable
                ? $this->offsite_person_picker($for)
                : '',
            'has_entry' => $entry !== null,
            'location'  => $typed['location'] ?? ($entry['location'] ?? ''),
            'recent'    => $offsite->recent_places($for),
            'desk'      => $desk,
            'desk_from' => OffSite::time_value($typed['desk_from'] ?? null) ?? ($entry['desk_from'] ?? OffSite::DEFAULT_FROM),
            'desk_to'   => OffSite::time_value($typed['desk_to'] ?? null) ?? ($entry['desk_to'] ?? OffSite::DEFAULT_TO),
            'error'     => $error,
            'max'       => OffSite::MAX_LOCATION,
        ]);
    }

    /**
     * The admin's person picker: every active, live account, by name, as a
     * type-ahead box (least friction on a real staff list, root CLAUDE.md,
     * "Conventions") rather than a plain `<select>`.
     *
     * Desk Reservations built this with estuaries\User::user_drop(). Two
     * things rule that out here, neither of them Search::searchable() (no
     * search term is ever passed, so that code path never runs):
     *
     *   - User's constructor chain (UserRegistry::__construct()) reads
     *     `$core->domain` directly (`$this->domain = $core->domain;`) — a
     *     typed property the test harness's constructorless stub Core
     *     never initializes, so merely constructing a User there is a
     *     fatal "must not be accessed before initialization" error, not
     *     something a query shape could work around.
     *   - user_drop()'s default call reaches User::get_users() with
     *     `show_all: $include_inactive_users`, and that parameter's own
     *     default is `false` — a bool, not null. get_users()'s active/
     *     deleted filter is gated on `isset($show_all)`, which is TRUE for
     *     `false` (isset() only excludes null), so the filter is skipped
     *     entirely on exactly the call user_drop() makes by default. A
     *     picker built this way would list inactive and deleted accounts
     *     right alongside everyone else.
     *
     * Spaces already keeps its own plain SQL against `users` for everything
     * else it reads there (DeskBookings::title(), person_name() in both
     * DeskBookings and Concerns\Desks), so the picker does the same, with
     * the active/deleted filter applied directly rather than left to a
     * parameter that does not reliably apply it.
     */
    private function offsite_person_picker(int $selected): string
    {
        $rows = $this->db->select(
            'SELECT u.user_id, u.user_first, u.user_last FROM users u
               JOIN user_registry ur ON ur.user_id = u.user_id
              WHERE ur.active = 1 AND ur.deleted = 0
              ORDER BY u.user_last, u.user_first'
        ) ?: [];

        $options = [];
        foreach ($rows as $r) {
            $options[(int) $r['user_id']] = htmlspecialchars(trim($r['user_last'] . ', ' . $r['user_first']), ENT_QUOTES);
        }

        return $this->type_ahead_select('Person', 'offsite_user_id', $options, $selected, 'es_sp_off_person', noselect_label: 'Choose a person');
    }
}
