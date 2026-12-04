<?php
declare(strict_types=0);

namespace estuaries_modules\Spaces\Concerns;

use estuaries\ListView;
use estuaries\Search;
use estuaries\Templater;
use estuaries_modules\Spaces\OffSite;
use estuaries_modules\Spaces\Spaces;

/**
 * My bookings (one list of the signed-in person's desk days and room
 * bookings, their own plus any guest they booked) and the dashboard widget,
 * moved from Desk Reservations' widget() and gaining rooms.
 *
 * Part of the Spaces class, split out by topic; runs as Spaces, with all of
 * its properties and methods — db, core, session, links, base_url,
 * module_path, modules_folder, module_name, internal_links, access(),
 * desk_bookings(), room_bookings(), tabs_nav(), when_text() (Concerns\
 * Rooms, private but reachable — a trait's private method is private to the
 * CLASS it is used in, not the trait that declared it, so a sibling trait
 * on the same class may call it) — belonging to the host class or a
 * sibling trait, plus Forms' attr() (Spaces::class uses Forms directly).
 */
trait Mine
{
    /** Sort key the list may be asked for => the column it orders by. The request names a key, never a column. */
    private const MINE_SORTS = ['when' => 'b.starts_at', 'what' => 's.name'];

    private const MINE_TARGET = 'es_sp_mine_table';

    /*
     * ------------------------------------------------------------- the page
     */

    /**
     * My bookings: one search/sort/paged list (ListView) of the signed-in
     * person's own desk days and room bookings, and anyone they booked as a
     * guest. Filter tabs are Upcoming (default) and Past. Gate: may_use().
     */
    public function rout_mine($get = [], $post = []): string
    {
        $this->set_area_flag('mine');

        if (!$this->access()->signed_in()) {
            return $this->login_prompt();
        }
        if (!$this->access()->may_use()) {
            return '<div class="es_sp_page"><p>My bookings is for Spaces users.</p></div>';
        }

        $tab  = $this->mine_tab($get);
        $list = $this->mine_list($tab);

        return $this->get_admin_wrapper([
            'tabs'    => $this->tabs_nav('mine'),
            'content' => Templater::fill_template($this->module_path . '/assets/templates/content-mine.twig', null, [
                'tab_upcoming' => $this->mine_tab_button('Upcoming', 'upcoming', $tab, $list),
                'tab_past'     => $this->mine_tab_button('Past', 'past', $tab, $list),
                'search_box'   => $list->search_box(ListView::query($get), 'Search your bookings…', ['tab' => $tab], 'Search your bookings'),
                'target_id'    => $list->target(),
                'table_html'   => $this->mine_table($get),
            ]),
        ]);
    }

    /** The table alone, for the live search/sort/pager and the tab buttons (ListView). Its own role check: PostRouter skips rout_mine(). */
    public function ajax_mine_table($get = [], $post = []): string
    {
        if (!$this->access()->may_use()) {
            return $this->access()->signed_in() ? '<p>My bookings is for Spaces users.</p>' : $this->login_prompt();
        }

        return $this->mine_table($post);
    }

    /**
     * Every live desk day and room booking belonging to the signed-in
     * person, or booked by them for a guest — searched, sorted and paged
     * in SQL (ListView; root CLAUDE.md, "Any list of rows gets live
     * search, sortable headers and a pager"). Built once, used by the
     * page and the ajax refresh alike.
     */
    public function mine_table(array $src): string
    {
        $tab  = $this->mine_tab($src);
        $list = $this->mine_list($tab);
        $me   = $this->access()->me();

        [$where, $bind] = $this->mine_where($src, $tab, $me);

        $from = 'spaces_bookings b
                   JOIN spaces s ON s.spaces_id = b.spaces_id
                   LEFT JOIN users_external ue ON ue.users_external_id = b.users_external_id';

        $count = $this->db->select("SELECT COUNT(*) AS n FROM {$from} {$where}", $bind, true);
        $state = $list->state($src, (int) ($count['n'] ?? 0));

        $column    = self::MINE_SORTS[$state['sort']] ?? self::MINE_SORTS['when'];
        $direction = $state['dir'] === 'asc' ? 'ASC' : 'DESC';

        $rows = $this->db->select(
            "SELECT b.spaces_bookings_id, b.spaces_id, b.user_id, b.users_external_id, b.submitter_user_id,
                    b.starts_at, b.ends_at, b.status, b.reason, b.deny_reason,
                    s.kind, s.name AS space_name, s.room_number, s.desk_number, ue.username
               FROM {$from} {$where}
           ORDER BY {$column} {$direction}, b.spaces_bookings_id {$direction}
              LIMIT " . (int) $state['limit'] . ' OFFSET ' . (int) $state['offset'],
            $bind
        ) ?: [];

        $rows = array_map(fn (array $r): array => $this->decorate_mine_row($r), $rows);

        return Templater::fill_template($this->module_path . '/assets/templates/mine-table.twig', null, [
            'rows'     => $rows,
            'list'     => $list->controls($state, ['tab' => $tab]),
            'target'   => $list->target(),
            'useclass' => Spaces::class,
            'url'      => $this->links['mine'] ?? $this->base_url,
            'tab'      => $tab,
        ]);
    }

    /** 'upcoming' (default) or 'past'; anything else is 'upcoming' too — the request names a tab, never a clause. */
    private function mine_tab(array $src): string
    {
        return ($src['tab'] ?? '') === 'past' ? 'past' : 'upcoming';
    }

    /** One ListView per tab: Past's natural order is newest-past-first, which Upcoming's is not. */
    private function mine_list(string $tab): ListView
    {
        return new ListView(
            Spaces::class,
            'ajax_mine_table',
            self::MINE_TARGET,
            ['when' => 'When', 'what' => 'What'],
            'when',
            $tab === 'past' ? 'desc' : 'asc',
            50,
            'bookings'
        );
    }

    /** @return array{0:string,1:array} */
    private function mine_where(array $src, string $tab, int $me): array
    {
        $where = ['b.deleted = 0', '(b.user_id = :me OR (b.users_external_id > 0 AND b.submitter_user_id = :booker))'];
        $bind  = ['me' => $me, 'booker' => $me];

        //A canceled booking moves to Past regardless of when its window was
        //— canceling retires it, there is nothing left to act on; everything
        //else stays on whichever side of "now" its own end time puts it.
        if ($tab === 'past') {
            $where[] = "(b.status = 'canceled' OR b.ends_at <= :now)";
        } else {
            $where[] = "b.status != 'canceled' AND b.ends_at > :now";
        }
        $bind['now'] = date('Y-m-d H:i:s');

        [$clause, $clause_bind] = Search::where(ListView::query($src), ['s.name', 's.room_number', 's.desk_number', 'b.reason']);
        if ($clause !== '') {
            $where[] = $clause;
            $bind   += $clause_bind;
        }

        return ['WHERE ' . implode(' AND ', $where), $bind];
    }

    /** One row, decorated for the template: what, when, for_label, status_label, cancelable. */
    private function decorate_mine_row(array $row): array
    {
        $kind = (string) ($row['kind'] ?? '');

        $row['what'] = $kind === 'desk'
            ? 'Desk ' . trim(($row['room_number'] ?? '') . '-' . ($row['desk_number'] ?? ''))
            : (string) ($row['space_name'] ?? '');

        $row['when'] = $kind === 'desk'
            ? date('D M j, Y', strtotime((string) $row['starts_at']))
            : $this->when_text((string) $row['starts_at'], (string) $row['ends_at']);

        //A row only ever belongs to the viewer or a guest they booked (the
        //WHERE above), so "For" is blank for the viewer's own and the
        //guest's name otherwise — never a colleague's, since nobody else's
        //booking can reach this list.
        $guest = (int) ($row['users_external_id'] ?? 0) > 0;
        $row['for_label'] = $guest ? (trim((string) ($row['username'] ?? '')) ?: 'A guest') : '';

        $row['status_label'] = match ((string) ($row['status'] ?? '')) {
            'pending'  => 'Waiting for approval',
            'denied'   => 'Denied: ' . trim((string) ($row['deny_reason'] ?? '')),
            'canceled' => 'Canceled',
            default    => '',
        };

        //A desk booking is only ever 'booked' or 'canceled' (DeskBookings
        //never sets 'pending'/'denied'), so this naturally covers both kinds.
        $row['cancelable'] = in_array($row['status'] ?? '', ['booked', 'pending'], true);

        return $row;
    }

    /**
     * One filter tab, as an html_element_post button carrying 'tab' (and a
     * reset page/search) the same way ListView's own sort headers and
     * pager carry their state — the SAME target, useclass and usemethod a
     * sort or page click already uses, so a tab switch redraws the same
     * table in place.
     */
    private function mine_tab_button(string $label, string $tab_key, string $current, ListView $list): string
    {
        $is_current = $tab_key === $current;

        $attrs = [
            'useclass'  => Spaces::class,
            'usemethod' => 'ajax_mine_table',
            'targetdiv' => $list->targetdiv(),
            'tab'       => $tab_key,
            'page'      => '1',
            'q'         => '',
        ];

        $data = '';
        foreach ($attrs as $k => $v) {
            $data .= ' data-' . $k . '="' . self::attr($v) . '"';
        }

        return '<button type="button" class="es_sp_tab html_element_post onclick' . ($is_current ? ' es_sp_tab_current' : '') . '"'
            . ' aria-pressed="' . ($is_current ? 'true' : 'false') . '"'
            . $data . '>' . self::attr($label) . '</button>';
    }

    /*
     * ------------------------------------------------------------- the widget
     */

    /**
     * The dashboard widget, moved from Desk Reservations' widget() and
     * gaining rooms: the signed-in person's next desk days, room bookings
     * (their own, plus guests they booked) and off-site days, soonest
     * first, at most six — DeskBookings::upcoming(), RoomBookings::
     * upcoming() and OffSite::upcoming(), interleaved. '' for anyone
     * without a Spaces role (Dashboard's own protocol,
     * docs/architecture/dashboard-widgets.md).
     */
    public function widget($get = [], $post = []): string
    {
        if (!$this->access()->may_use()) {
            return '';
        }

        $me    = $this->access()->me();
        $today = date('Y-m-d');
        $e     = static fn ($v): string => htmlspecialchars((string) $v, ENT_QUOTES);

        //DeskBookings::upcoming() already hands back a row with every
        //string pre-escaped (its own doc comment), so these print |raw.
        $desks = $this->desk_bookings()->upcoming(['type' => 'internal', 'id' => $me], true, 6);
        $rows  = array_map(static fn (array $r): array => $r + ['kind' => 'desk'], $desks['rows']);

        //RoomBookings::upcoming() hands back its name/guest strings AS
        //STORED (its own doc comment says so plainly) — escaped here, once,
        //so this row can print |raw exactly like a desk row rather than
        //needing its own unescaped branch in the template.
        $roomsUpcoming = $this->room_bookings()->upcoming($me, 6);
        foreach ($roomsUpcoming['rows'] as $r) {
            $start = strtotime((string) $r['starts_at']);
            $date  = $start !== false ? date('Y-m-d', $start) : $today;

            $rows[] = [
                'kind'    => 'room',
                'date'    => $date,
                'short'   => $start !== false ? date('D M j', $start) : '',
                'long'    => $start !== false ? date('l, F j', $start) : '',
                'today'   => $date === $today,
                'room'    => $e($r['name'] ?? ''),
                'time'    => $e(self::widget_room_time((string) $r['starts_at'], (string) $r['ends_at'])),
                'pending' => ($r['status'] ?? '') === 'pending',
                'guest'   => $e($r['guest'] ?? ''),
            ];
        }

        //Off-Site days beside desk days and room bookings, soonest first; a
        //desk, a room and an off-site entry on one day all show, desk
        //first (Desk Reservations' own ordering, carried over), room next.
        $away = (new OffSite($this->db))->upcoming($me, $today, 7);
        foreach ($away as $o) {
            $rows[] = [
                'kind'  => 'offsite',
                'date'  => $o['date'],
                'short' => date('D M j', strtotime($o['date'])),
                'long'  => date('l, F j', strtotime($o['date'])),
                'today' => $o['date'] === $today,
                'place' => $o['location'],
            ];
        }

        $order = ['desk' => 0, 'room' => 1, 'offsite' => 2];
        usort($rows, static fn (array $a, array $b): int => [$a['date'], $order[$a['kind']] ?? 9]
            <=> [$b['date'], $order[$b['kind']] ?? 9]);

        return Templater::fill_template($this->module_path . '/assets/templates/widget.twig', null, [
            'rows'      => array_slice($rows, 0, 6),
            //$desks['more']/$roomsUpcoming['more'] catches a source that was
            //itself truncated before the merge; count($rows) > 6 catches
            //three sources that each fit alone but not together.
            'more'      => $desks['more'] || $roomsUpcoming['more'] || count($rows) > 6,
            'url'       => $this->internal_links['index'] ?? '',
            'index_url' => $this->internal_links['index'] ?? '',
            'rooms_url' => $this->internal_links['rooms'] ?? '',
            'css_url'   => $this->widget_css_url(),
        ]);
    }

    /**
     * modules_folder/module_name/assets/css/widget.css?v={filemtime}, built
     * the way Desk Reservations' own widget builds its CSS link (its own
     * styles.css, versioned the same way every other asset is — root
     * CLAUDE.md, "Assets versioned by mtime") — except Spaces keeps the
     * widget's few rules in their own small sheet rather than reloading
     * the whole booking-page stylesheet over AJAX.
     */
    private function widget_css_url(): string
    {
        $path  = $this->modules_folder . '/' . $this->module_name . '/assets/css/widget.css';
        $file  = ($this->core->app_root ?? '') . $path;
        $mtime = is_file($file) ? @filemtime($file) : false;

        return $mtime ? $path . '?v=' . $mtime : $path;
    }

    /** "9:00–10:00 a.m." (one period when both ends share it) or "11:30 a.m.–12:30 p.m." (when they do not). */
    private static function widget_room_time(string $starts_at, string $ends_at): string
    {
        $s = strtotime($starts_at);
        $e = strtotime($ends_at);

        if ($s === false || $e === false) {
            return '';
        }

        $s_period = date('A', $s) === 'AM' ? 'a.m.' : 'p.m.';
        $e_period = date('A', $e) === 'AM' ? 'a.m.' : 'p.m.';
        $s_time   = date('g:i', $s);
        $e_time   = date('g:i', $e);

        return $s_period === $e_period
            ? "{$s_time}–{$e_time} {$e_period}"
            : "{$s_time} {$s_period}–{$e_time} {$e_period}";
    }
}
