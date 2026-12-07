<?php
declare(strict_types=0);

$config = [
    'module_machine_name' => 'es_spaces',
    'version_number'      => '1.0.0',
    'autoescape'          => true,
    'module_name'         => 'Spaces',
    'author'              => 'Kevin Bruce',
    // install_tables() iterates THIS list; keep it in step with assets/install/
    'db_tables'           => ['spaces', 'spaces_bookings', 'spaces_offsite', 'spaces_holidays', 'spaces_import_map'],
    'roles'               => ['[Spaces] Admin', '[Spaces] Approver', '[Spaces] User'],
    'requires'            => [],
    // bare names: Core::version_asset() appends ?v={mtime}
    'css'                 => ['styles.css'],
    // plan-editor.js after javascript.js: it drives DeskWeek, which javascript.js defines;
    // rooms.js after both: it reuses javascript.js's BookingFor picker
    'js'                  => ['javascript.js', 'plan-editor.js', 'rooms.js', 'reports.js'],
    // Declares this module's dashboard widget. use_class and the page it
    // belongs to are resolved at scan time rather than written here, because
    // both differ between environments (docs/architecture/dashboard-widgets.md).
    // widget.css is NOT in the 'css' list above: it loads from widget.twig's
    // own <link>, since the widget arrives over AJAX after the dashboard
    // page has already registered the 'css' list's assets.
    'widget'              => ['title' => 'Spaces', 'method' => 'widget'],
    // The quick links pane's entries for this module (core 2.65.0,
    // CoreQuicklinks), keyed by route. 'index' deliberately keeps Desk
    // Reservations' own key, so Switch can carry a person's hidden quick
    // link across (action:DeskReservations:index -> action:Spaces:index).
    'quick_actions'       => [
        'index' => ['label' => 'Reserve a desk', 'icon' => 'fa-chair-office', 'group' => 'reserve', 'order' => 30],
        'rooms' => ['label' => 'Book a room', 'icon' => 'fa-door-open', 'group' => 'reserve', 'order' => 20],
    ],
    /*
     * Facts — numbers about a person that are not counts of points.
     *
     * Achievements reads these as $s['facts'][key] in a badge test. Moved
     * from Desk Reservations (1.16.1) onto spaces_bookings, with the key
     * kept EXACTLY as it was: an award already earned there points at this
     * declaration once Desk Reservations' own copy is gone (Task 19), and a
     * renamed key would start the fact over for everyone.
     *
     * No 'date' key, so this is LIFETIME rather than windowed by the points
     * start date. "The furthest ahead you have ever booked" is a thing you
     * did, not a thing you did this season, and it should not evaporate when
     * a new season starts.
     *
     * While Desk Reservations still declares desk_lead_days/camper too,
     * Achievements reads module configs alphabetically and keeps the FIRST
     * declaration it finds, so Desk Reservations' copy wins until Task 19
     * removes it — this entry is already correct and waiting.
     */
    'facts' => [
        'desk_lead_days' => [
            'label' => 'Furthest a desk is booked ahead',
            'table' => 'spaces_bookings',
            'user'  => 'user_id',
            'agg'   => 'MAX',
            // Worked out rather than stored: starts_at is the day being
            // booked and date_added is when it was booked, and the gap
            // between them is the whole question. DATEDIFF is MySQL only
            // (Achievements runs this on the real database, never on
            // Spaces' own SQLite test harness), which is why Spaces' own
            // SQL rule against DATEDIFF does not apply here.
            'value' => 'DATEDIFF(`starts_at`, `date_added`)',
            // Room bookings share this table; a live desk day is the only
            // row this fact is about.
            'where' => 'slot_key IS NOT NULL',
        ],
    ],

    /*
     * The badge that fact exists for, moved from Desk Reservations (1.16.1)
     * word for word, key included, for the same reason: an award already on
     * somebody's wall must keep pointing at a live definition.
     *
     * Declared here rather than in Achievements' badges.php because it is
     * about this module — the same split KnowledgeRepo uses. badges.php
     * keeps the cross-cutting ladder; a module keeps what is its own.
     *
     * A NOTE ON THE NAME. The ladder in badges.php is named from the
     * organization's own topics A-Z list — species, craft, habitat,
     * vocation — and "Camper" is not on it. That is Kevin's call and a
     * deliberate widening rather than a slip, so it should not be
     * "corrected" back to a fish. The hard rule badges.php sets out is
     * untouched: never a real honour, award or credential, and never one of
     * the hazard topics.
     *
     * THE THRESHOLD IS CALIBRATED, not invented, which is the rule
     * badges.php states and the reason its eleventh badge was cut for being
     * unearnable. Measured over the 5,324 reservations on this site,
     * 2026-08-31: the furthest anyone has ever booked is 281 days, five
     * people are past 150, and the median booker is nowhere near. 180 is a
     * real target three people already hold and the rest can reach by
     * deciding to; a year would be a badge nobody ever earns.
     */
    'badges' => [

        'camper' => [
            'title'     => 'Camper',
            'blurb'     => 'Pitched six months out. The desk was always going to be yours.',
            'first'     => "You have booked a desk half a year ahead. Nobody is taking that one.",
            'icon'      => 'fa-solid fa-tent',
            'type'      => 'behaviour',
            'threshold' => 180,
            // Reads the fact declared above. Lifetime, so this is not lost
            // when a new season starts — you did book that far ahead, once.
            'test'      => static fn(array $s): bool => ($s['facts']['desk_lead_days'] ?? 0) >= 180,
            // Drives the progress bar on the locked tile. Capped by the
            // wall, so a booking 281 days out does not overflow the bar.
            'progress'  => static fn(array $s): int => $s['facts']['desk_lead_days'] ?? 0,
            'goal_text' => 'Book a desk six months ahead',
        ],
    ],

    // Which of this module's rout_ routes belong in the main menu, and what
    // to call them there. Written into core_nav_items as children of
    // whichever page opts in via nav_links in its module_vars — see
    // Modules::sync_nav_links(). Array order is the order they are first
    // added in; after that the menu is Navigation admin's to arrange.
    //
    // 'index', 'mine' and 'rooms' are deliberately absent: the page's own
    // menu item already links to 'index' (the Desks tab), and 'rooms' and
    // 'mine' are reached from its own tab bar, so a menu entry pointing at
    // either would be the same door offered twice. [core] Super User and
    // Admin are merged in by sync_nav_links() (the same floor SimpleCRUD's
    // admin_roles starts from), so only this module's own roles are named
    // here.
    'nav_links' => [
        'manage'    => ['label' => 'Desks and rooms', 'roles' => ['[Spaces] Admin']],
        'holidays'  => ['label' => 'Holidays',        'roles' => ['[Spaces] Admin']],
        'approvals' => ['label' => 'Approvals',       'roles' => ['[Spaces] Approver', '[Spaces] Admin']],
    ],

    // Shown in the welcome email sent to a new user account holding one of
    // this module's roles. guide_method names a method on this module's
    // class that returns the user guide as HTML; guide_takes_roles hands
    // that method the recipient's roles, so an approver or an admin is sent
    // the sections that go with their own role as well. There is no
    // guide_roles here on purpose — every role gets a guide, just not the
    // same one (Concerns\Guide).
    'welcome' => [
        'title' => 'Spaces',
        'blurb' => 'Book a desk for the day or a room for a meeting, and see who else will be in.',
        // Deliberately empty: welcome-email.twig prints this straight into
        // an href, and a site-relative path in an email resolves against
        // the mail client's own document, not the site. The guide opens
        // with the absolute address, built at send time from the page it
        // is mounted on.
        'url'   => '',
        'guide_method' => 'guide_html',
        'guide_takes_roles' => true,
    ],
];
