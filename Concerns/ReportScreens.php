<?php
declare(strict_types=0);

namespace estuaries_modules\Spaces\Concerns;

use estuaries\Export;
use estuaries\FiscalYear;
use estuaries\ListView;
use estuaries\Search;
use estuaries\Templater;
use estuaries_modules\Spaces\Reports;
use estuaries_modules\Spaces\ReportChart;
use estuaries_modules\Spaces\Spaces;

/**
 * Reports (1.0.0, moved from Desk Reservations 1.15.0/1.16.0 and gaining
 * rooms): how full the office is, how often each person is in or
 * off-site, and how much each room is used, with CSV and PDF downloads.
 * The numbers are Reports'; this draws the page around them.
 *
 * Part of the Spaces class, split out by topic; runs as Spaces, with all of
 * its properties and methods — db, core, session, get, links, module_path,
 * access(), person_name(), get_admin_wrapper(), type_ahead_select() (Forms)
 * — belonging to the host class or a sibling trait.
 *
 * An admin sees the office or anyone; everyone else always gets their own
 * report (Reports::filters() decides), and both list handlers check that
 * again for themselves, since PostRouter reaches them by name.
 */
trait ReportScreens
{
    /** The teal, gold, navy and room-purple of the module's own palette (styles.css: #3F2A60 is already the floor plan's room color). */
    private const REPORT_COLORS = ['in' => '#1A607A', 'offsite' => '#C99A00', 'desk' => '#084359', 'room' => '#3F2A60'];

    /** clean_html() strips class attributes, so the PDF's table and heading layout is declared here (docs/architecture/exports.md, "Layout for a module's PDF"). */
    private const REPORT_PDF_CSS = 'table{border-collapse:collapse;width:100%;font-size:10pt} th,td{border-bottom:1px solid #d5e3e7;padding:3px 6px;text-align:left} h2{font-size:12pt;margin:14pt 0 4pt}';

    /*
     * ------------------------------------------------------------- the page
     */

    /** The Reports page: the filters, the headline tiles, the charts and the lists. */
    public function rout_reports($get = [], $post = []): string
    {
        $this->set_area_flag('reports');

        return $this->get_admin_wrapper(['content' => $this->reports_content($this->get)]);
    }

    /** The page's content, unwrapped: the seam a page test renders. */
    public function reports_content(array $get): string
    {
        if (!$this->access()->signed_in()) {
            return $this->login_prompt();
        }

        $f      = $this->report_filters($get);
        $office = $f['person'] === 0;
        $is_admin = $this->access()->is_admin();
        $me     = $this->access()->me();
        $report = $office ? $this->reports()->office($f, $this->report_name()) : $this->reports()->person($f, $f['person']);
        //A person's own view never reads the office-wide rooms aggregate
        //(their "Your room bookings" comes from $report['rooms'] instead).
        $rooms  = $office ? $this->reports()->rooms($f) : ['rows' => [], 'total_hours' => 0.0];
        $list   = $office ? $this->people_list() : $this->days_list();
        $carry  = ['from' => $f['from'], 'to' => $f['to'], 'person' => $f['person']];
        $query  = '?' . http_build_query($carry);

        $presets = [];
        $fy      = FiscalYear::label(FiscalYear::start_month($this->core->site));
        foreach (Reports::PRESETS as $key => $label) {
            $presets[] = [
                'label'   => in_array($key, ['fy', 'last_fy'], true) ? "{$label} ({$fy})" : $label,
                'href'    => '?' . http_build_query(['preset' => $key, 'person' => $f['person']]),
                'current' => $key === $f['preset'],
            ];
        }

        $rooms_list = $this->rooms_list();

        return Templater::fill_template($this->module_path . '/assets/templates/content-reports.twig', null, [
            'f'            => $f,
            'presets'      => $presets,
            'is_admin'     => $is_admin,
            'staff'        => $is_admin ? $this->report_person_picker($f['person']) : '',
            'who'          => $office ? 'The whole office' : ($f['person'] === $me ? 'Your report' : $this->person_name($f['person'])),
            'through_text' => $report['office_days'] > 0
                ? 'through ' . date('l, F j, Y', strtotime($f['through']))
                : 'No office days in this range yet.',
            'report'       => $report,
            'busiest'      => $office && $report['busiest'] ? date('D M j, Y', strtotime($report['busiest']['date'])) : '',
            'charts'       => $office ? $this->office_charts($report, $rooms['rows'], $f['by']) : $this->person_charts($report, $f['by']),
            'rooms'        => $rooms,
            'rooms_search_box' => $office ? $rooms_list->search_box('', 'Search rooms', $carry) : '',
            'rooms_target'     => $rooms_list->target(),
            'rooms_table_html' => $office ? $this->reports_table('rooms', $get) : '',
            'csv_href'     => ($this->links['reports_csv'] ?? '') . $query,
            'pdf_href'     => ($this->links['reports_pdf'] ?? '') . $query,
            'index_href'   => $this->links['index'] ?? '',
            'list_title'   => $office ? 'People' : 'Day by day',
            'search_box'   => $list->search_box('', $office ? 'Search people' : 'Search days', $carry),
            'list_target'  => $list->target(),
            'list_html'    => $this->reports_table($office ? 'people' : 'days', $get),
            'note'         => $f['note'],
        ]);
    }

    /** The people list's fragment, for its live search, sort and pager. Admins only. */
    public function ajax_reports_people($get = [], $post = []): string
    {
        if (!$this->access()->is_admin()) {
            return $this->access()->signed_in() ? '<p>Reports for the whole office are for Spaces admins.</p>' : $this->login_prompt();
        }

        return $this->reports_table('people', (array) $post);
    }

    /** The day-by-day list's fragment. report_filters() keeps anyone but an admin to their own days. */
    public function ajax_reports_days($get = [], $post = []): string
    {
        if (!$this->access()->signed_in()) {
            return $this->login_prompt();
        }

        return $this->reports_table('days', (array) $post);
    }

    /** The office's Rooms list fragment, for its live search, sort and pager. Admins only. */
    public function ajax_reports_rooms($get = [], $post = []): string
    {
        if (!$this->access()->is_admin()) {
            return $this->access()->signed_in() ? '<p>Reports for the whole office are for Spaces admins.</p>' : $this->login_prompt();
        }

        return $this->reports_table('rooms', (array) $post);
    }

    private function reports(): Reports
    {
        return new Reports($this->db);
    }

    /**
     * Reports' name callback: staff by user id, a guest by external id.
     * person_name()'s own signature (Concerns\Desks) already takes
     * (user_id, users_external_id) in that order, so it is passed straight
     * through rather than wrapped.
     */
    private function report_name(): callable
    {
        return [$this, 'person_name'];
    }

    /** What a request asked for, made safe: a range, and the office or one person. */
    private function report_filters(array $src): array
    {
        return $this->reports()->filters(
            $src,
            new \DateTimeImmutable('today'),
            $this->access()->is_admin(),
            $this->access()->me(),
            FiscalYear::start_month($this->core->site)
        );
    }

    private function people_list(): ListView
    {
        return new ListView(Spaces::class, 'ajax_reports_people', 'es_sp_rep_people',
            ['name' => 'Name', 'days_in' => 'Days in', 'offsite' => 'Off-site', 'guests_booked' => 'Guest bookings'],
            'days_in', 'desc', 25, 'people');
    }

    private function days_list(): ListView
    {
        return new ListView(Spaces::class, 'ajax_reports_days', 'es_sp_rep_days',
            ['date' => 'Date', 'desk' => 'Desk', 'place' => 'Off-site', 'hours' => 'Desk hours'],
            'date', 'desc', 25, 'days');
    }

    private function rooms_list(): ListView
    {
        return new ListView(Spaces::class, 'ajax_reports_rooms', 'es_sp_rep_rooms',
            ['room' => 'Room', 'bookings' => 'Bookings', 'hours' => 'Hours'],
            'hours', 'desc', 25, 'rooms');
    }

    /**
     * The people table (the office), the day-by-day table (a person) or
     * the rooms table (the office), as the ListView fragment every one of
     * them, the page and its handler draw. The filters are worked out
     * again from $src, which carries from, to and person.
     */
    private function reports_table(string $kind, array $src): string
    {
        $f     = $this->report_filters($src);
        $carry = ['from' => $f['from'], 'to' => $f['to'], 'person' => $f['person']];

        if ($kind === 'people') {
            $list  = $this->people_list();
            $o     = $this->reports()->office($f, $this->report_name());
            $staff = $o['people'];
            foreach ($staff as &$r) {
                $r['href'] = $r['user_id'] > 0 ? '?' . http_build_query(['person' => $r['user_id'], 'from' => $f['from'], 'to' => $f['to']]) : '';
            }
            unset($r);
            //The Guests line is windowed, sorted and paged separately from
            //staff, so a search or sort can never move it off the end — it
            //is appended after staff, on the last page only.
            $window = $list->window($staff, $src,
                static fn (array $r): array => [$r['name']],
                [
                    'name'          => static fn (array $r) => (string) $r['name'],
                    'days_in'       => static fn (array $r) => (int) $r['days_in'],
                    'offsite'       => static fn (array $r) => (int) ($r['offsite'] ?? -1),
                    'guests_booked' => static fn (array $r) => (int) ($r['guests_booked'] ?? -1),
                ],
                'user_id');
            $rows = $window['rows'];
            //Only when there is nothing being searched for, or the search
            //term would itself match the word "Guests" — otherwise a search
            //matching no staff still showed a Guests row, and the template's
            //own "Nothing matched that…" empty state never got a chance.
            $q = $window['state']['q'];
            if ($o['guests'] > 0 && $window['state']['page'] >= $window['state']['pages']
                && (!Search::has_terms($q) || Search::matches($q, ['Guests']))) {
                $rows[] = ['user_id' => 0, 'name' => 'Guests', 'days_in' => $o['guests'], 'offsite' => null, 'guests_booked' => null, 'href' => ''];
            }
        } elseif ($kind === 'rooms') {
            $list  = $this->rooms_list();
            $rooms = $this->reports()->rooms($f)['rows'];
            $window = $list->window($rooms, $src,
                static fn (array $r): array => [$r['name']],
                [
                    'room'     => static fn (array $r) => (string) $r['name'],
                    'bookings' => static fn (array $r) => (int) $r['bookings'],
                    'hours'    => static fn (array $r) => (float) $r['hours'],
                ],
                'spaces_id');
            $rows = $window['rows'];
        } else {
            $list = $this->days_list();
            $rows = [];
            foreach ($this->reports()->person($f, $f['person'])['days'] as $d) {
                $rows[] = $d + ['id' => (int) str_replace('-', '', $d['date'])];
            }
            $window = $list->window($rows, $src,
                static fn (array $r): array => [$r['label'], $r['desk'], $r['place']],
                [
                    'date'  => static fn (array $r) => $r['date'],
                    'desk'  => static fn (array $r) => (string) ($r['desk'] ?? ''),
                    'place' => static fn (array $r) => (string) ($r['place'] ?? ''),
                    'hours' => static fn (array $r) => (string) ($r['hours'] ?? ''),
                ],
                'id');
            $rows = $window['rows'];
        }

        return Templater::fill_template($this->module_path . '/assets/templates/reports-table.twig', null, [
            'kind'     => $kind,
            'rows'     => $rows,
            'list'     => $list->controls($window['state'], $carry),
            'searched' => Search::has_terms($window['state']['q']),
        ]);
    }

    /**
     * The office report's admin-only "Person" picker: every active, live
     * account, by name, as a type-ahead box. Not estuaries\User::user_drop()
     * — Concerns\OffSiteDays::offsite_person_picker()'s own reasoning holds
     * here too: its default call skips the active/deleted filter entirely,
     * and Spaces already keeps its own plain SQL against `users` for
     * everything else it reads there.
     */
    private function report_person_picker(int $selected): string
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

        return $this->type_ahead_select('Person', 'person', $options, $selected, 'es_sp_rep_person', noselect_label: 'Whole office');
    }

    /** One bar chart's data, as reports.js draws it. */
    private static function chart(array $labels, array $series, bool $horizontal = false, string $suffix = ''): array
    {
        return ['type' => 'bar', 'horizontal' => $horizontal, 'stacked' => count($series) > 1,
                'suffix' => $suffix, 'labels' => array_values($labels), 'series' => $series];
    }

    /** The office's charts, each with the same numbers as a table: desk usage, then rooms. */
    private function office_charts(array $o, array $rooms, string $by): array
    {
        $period = $by === 'week' ? 'week' : 'month';
        $teal   = self::REPORT_COLORS['in'];

        return [
            [
                'title' => "Desks in use, by {$period}",
                'chart' => self::chart(array_column($o['by_period'], 'label'), [['name' => 'Desks in use', 'values' => array_column($o['by_period'], 'avg'), 'color' => $teal]]),
                'head'  => [ucfirst($period), 'Average desks', 'Office days'],
                'rows'  => array_map(static fn ($p) => [$p['label'], $p['avg'], $p['days']], $o['by_period']),
            ],
            [
                'title' => 'Busy weekdays',
                'chart' => self::chart(array_column($o['by_weekday'], 'label'), [['name' => 'Desks in use', 'values' => array_column($o['by_weekday'], 'avg'), 'color' => $teal]]),
                'head'  => ['Day', 'Average desks'],
                'rows'  => array_map(static fn ($w) => [$w['label'], $w['avg']], $o['by_weekday']),
            ],
            [
                'title' => 'Desk use',
                'tall'  => true,
                'chart' => self::chart(array_column($o['by_desk'], 'desk'), [['name' => 'Share of office days', 'values' => array_column($o['by_desk'], 'pct'), 'color' => self::REPORT_COLORS['desk']]], true, '%'),
                'head'  => ['Desk', 'Days booked', 'Share of office days'],
                'rows'  => array_map(static fn ($d) => [$d['desk'], $d['days'], $d['pct'] . '%'], $o['by_desk']),
            ],
            [
                'title' => "Off-site days, by {$period}",
                'chart' => self::chart(array_column($o['offsite_by_period'], 'label'), [['name' => 'Off-site person-days', 'values' => array_column($o['offsite_by_period'], 'count'), 'color' => self::REPORT_COLORS['offsite']]]),
                'head'  => [ucfirst($period), 'Off-site person-days'],
                'rows'  => array_map(static fn ($p) => [$p['label'], $p['count']], $o['offsite_by_period']),
            ],
            [
                'title' => 'Hours by room',
                'tall'  => true,
                'chart' => self::chart(array_column($rooms, 'name'), [['name' => 'Hours booked', 'values' => array_column($rooms, 'hours'), 'color' => self::REPORT_COLORS['room']]], true),
                'head'  => ['Room', 'Bookings', 'Hours'],
                'rows'  => array_map(static fn ($r) => [$r['name'], $r['bookings'], $r['hours']], $rooms),
            ],
        ];
    }

    /** A person's two charts: days in and off-site, stacked, by period and by weekday. */
    private function person_charts(array $p, string $by): array
    {
        $period  = $by === 'week' ? 'week' : 'month';
        $stacked = fn (array $set) => self::chart(array_column($set, 'label'), [
            ['name' => 'In the office', 'values' => array_column($set, 'in'), 'color' => self::REPORT_COLORS['in']],
            ['name' => 'Off-site', 'values' => array_column($set, 'offsite'), 'color' => self::REPORT_COLORS['offsite']],
        ]);
        $rows = static fn (array $set) => array_map(static fn ($r) => [$r['label'], $r['in'], $r['offsite']], $set);

        return [
            ['title' => "Days in and off-site, by {$period}", 'chart' => $stacked($p['by_period']), 'head' => [ucfirst($period), 'In the office', 'Off-site'], 'rows' => $rows($p['by_period'])],
            ['title' => 'Weekday pattern', 'chart' => $stacked($p['by_weekday']), 'head' => ['Day', 'In the office', 'Off-site'], 'rows' => $rows($p['by_weekday'])],
        ];
    }

    /* ---------------------------------------------------------------------
     * The downloads: a CSV of the rows, and a PDF with the charts. Both
     * routes are reached by name (rout_reports_csv / rout_reports_pdf,
     * loader() links them as reports_csv / reports_pdf) and make their own
     * sign-in check, since the module is instantiated straight from the
     * URL. report_filters() keeps anyone but an admin to their own report;
     * the note it would show on the page is not shown here, there being no
     * page to show it on. reports_csv_body() and reports_pdf_html() are the
     * test seams — pure functions of $get back to a filename/body or a
     * title/html/meta — and the two routes do nothing but call them and
     * send the result.
     * -------------------------------------------------------------------- */

    /** A download of the CSV, or the sign-in prompt. */
    public function rout_reports_csv($get = [], $post = []): string
    {
        if (!$this->access()->signed_in()) {
            return $this->login_prompt();
        }

        $csv = $this->reports_csv_body($this->get);

        Export::send($csv['body'], $csv['filename'], 'text/csv; charset=UTF-8');
    }

    /** A download of the PDF, or the sign-in prompt. */
    public function rout_reports_pdf($get = [], $post = []): string
    {
        if (!$this->access()->signed_in()) {
            return $this->login_prompt();
        }

        $pdf   = $this->reports_pdf_html($this->get);
        $bytes = Export::to_pdf($pdf['title'], $pdf['html'], $pdf['meta'], ['css' => self::REPORT_PDF_CSS]);

        Export::send($bytes, Export::filename($pdf['title'], 'pdf'), Export::PDF_MIME);
    }

    /**
     * The CSV's bytes (BOM, header, one row per booking or off-site entry)
     * and its filename: spaces-{office, or the person's name, lower-cased
     * and slugged}-{from}-to-{through}.csv.
     *
     * @return array{filename: string, body: string}
     */
    public function reports_csv_body(array $get): array
    {
        $f    = $this->report_filters($get);
        $body = Reports::csv(Reports::CSV_HEADER, $this->reports()->csv_rows($f, $this->report_name()));
        $who  = $f['person'] === 0 ? 'office' : self::slug($this->person_name($f['person']), $f['person']);

        return ['filename' => "spaces-{$who}-{$f['from']}-to-{$f['through']}.csv", 'body' => $body];
    }

    /**
     * The PDF's title, body HTML (reports-pdf.twig: the headline numbers,
     * each chart as a PNG with its table, the people or day-by-day table,
     * then the rooms table) and the meta lines Export prints under the
     * title.
     *
     * @return array{title: string, html: string, meta: array<string,string>}
     */
    public function reports_pdf_html(array $get): array
    {
        $f      = $this->report_filters($get);
        $office = $f['person'] === 0;
        $report = $office ? $this->reports()->office($f, $this->report_name()) : $this->reports()->person($f, $f['person']);
        $rooms  = $office ? $this->reports()->rooms($f) : ['rows' => [], 'total_hours' => 0.0];
        $charts = $office ? $this->office_charts($report, $rooms['rows'], $f['by']) : $this->person_charts($report, $f['by']);

        $pdf_charts = array_map(fn (array $c): array => $c + ['png' => base64_encode($this->chart_png($c['chart']))], $charts);

        $html = Templater::fill_template($this->module_path . '/assets/templates/reports-pdf.twig', null, [
            'headline'    => $office ? self::office_headline($report) : self::person_headline($report),
            'charts'      => $pdf_charts,
            'table'       => $office ? $this->pdf_people_table($report) : self::pdf_days_table($report),
            'rooms_table' => $office ? self::pdf_rooms_table($rooms['rows']) : self::pdf_person_rooms_table($report['rooms']),
        ]);

        return [
            'title' => 'Spaces report: ' . ($office ? 'The whole office' : $this->person_name($f['person'])),
            'html'  => $html,
            'meta'  => [
                'Range'     => date('M j, Y', strtotime($f['from'])) . ' – ' . date('M j, Y', strtotime($f['to'])),
                'Through'   => date('M j, Y', strtotime($f['through'])),
                'Generated' => date('M j, Y g:i A'),
            ],
        ];
    }

    /** One chart's PNG, from the same data the page's table shows — the hex colors turned into [r,g,b]. */
    private function chart_png(array $chart): string
    {
        $series = array_map(static fn (array $s): array => [
            'name' => $s['name'], 'values' => $s['values'], 'color' => self::hex_rgb((string) $s['color']),
        ], $chart['series']);

        return (new ReportChart())->bars($chart['labels'], $series, 640, 240, (bool) ($chart['horizontal'] ?? false));
    }

    /** '#RRGGBB' as [r, g, b]. */
    private static function hex_rgb(string $hex): array
    {
        sscanf($hex, '#%02x%02x%02x', $r, $g, $b);

        return [$r, $g, $b];
    }

    /** The office tiles, as label/value pairs, in the page's own words. */
    private static function office_headline(array $o): array
    {
        return [
            ['label' => 'Office days', 'value' => (string) $o['office_days']],
            ['label' => 'Desks in use', 'value' => "{$o['avg']} of {$o['desks']} ({$o['pct']}% on an average day)"],
            ['label' => 'Busiest day', 'value' => $o['busiest']
                ? $o['busiest']['count'] . ' desks on ' . date('D M j, Y', strtotime($o['busiest']['date']))
                : 'No desks booked'],
            ['label' => 'People in', 'value' => (string) $o['people_in']],
            ['label' => 'Off-site', 'value' => "{$o['offsite_days']} person-days"],
        ];
    }

    /** A person's tiles, as label/value pairs, in the page's own words. */
    private static function person_headline(array $p): array
    {
        return [
            ['label' => 'Days in', 'value' => "{$p['days_in']} ({$p['pct']}% of {$p['office_days']} office days)"],
            ['label' => 'Off-site', 'value' => "{$p['offsite_days']} days"],
            ['label' => 'Usual days', 'value' => $p['usual'] ? implode(', ', $p['usual']) : 'No regular days'],
            ['label' => 'Most-used desk', 'value' => $p['desk']
                ? "{$p['desk']['desk']} ({$p['desk']['days']} of {$p['days_in']} days)"
                : 'No desk booked'],
        ];
    }

    /** The whole people table, no pager — the Guests line only when there are any. */
    private function pdf_people_table(array $o): array
    {
        $rows = $o['people'];
        if ($o['guests'] > 0) {
            $rows[] = ['name' => 'Guests', 'days_in' => $o['guests'], 'offsite' => null, 'guests_booked' => null];
        }

        return [
            'title' => 'People',
            'head'  => ['Name', 'Days in', 'Off-site', 'Guest bookings'],
            'rows'  => array_map(static fn (array $r): array => [
                $r['name'], (string) $r['days_in'],
                $r['offsite'] === null ? '—' : (string) $r['offsite'],
                $r['guests_booked'] === null ? '—' : (string) $r['guests_booked'],
            ], $rows),
        ];
    }

    /** The whole day-by-day table, no pager. */
    private static function pdf_days_table(array $p): array
    {
        return [
            'title' => 'Day by day',
            'head'  => ['Date', 'Desk', 'Off-site', 'Desk hours'],
            'rows'  => array_map(static fn (array $d): array => [$d['label'], $d['desk'] ?: '—', $d['place'] ?: '—', $d['hours'] ?: '—'], $p['days']),
        ];
    }

    /** The whole rooms table (the office), no pager. */
    private static function pdf_rooms_table(array $rows): array
    {
        return [
            'title' => 'Rooms',
            'head'  => ['Room', 'Bookings', 'Hours', 'Busiest day'],
            'rows'  => array_map(static fn (array $r): array => [$r['name'], (string) $r['bookings'], (string) $r['hours'], $r['busiest'] ?: '—'], $rows),
        ];
    }

    /** "Your room bookings", the whole list, no pager. */
    private static function pdf_person_rooms_table(array $rows): array
    {
        return [
            'title' => 'Your room bookings',
            'head'  => ['Date', 'Room', 'From', 'To'],
            'rows'  => array_map(static fn (array $r): array => [date('D M j, Y', strtotime($r['date'])), $r['room'], $r['from'], $r['to']], $rows),
        ];
    }

    /**
     * Lower-cased and transliterated to ASCII first (the same transliteration
     * Export::filename() uses: "José" keeps its letters as "jose" rather than
     * losing them), then every run of characters that is still not a-z0-9
     * becomes one dash, with no leading or trailing one. A name that leaves
     * nothing behind (entirely non-Latin script, or empty) falls back to
     * person-{id} rather than a bare, double-dashed "spaces--…".
     */
    private static function slug(string $s, int $id = 0): string
    {
        $ascii = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s);
        $slug  = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower((string) ($ascii === false ? $s : $ascii))), '-');

        return $slug !== '' ? $slug : "person-{$id}";
    }
}
