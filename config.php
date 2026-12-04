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
    'js'                  => ['javascript.js', 'plan-editor.js', 'rooms.js'],  // reports.js (Task 12)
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
        'index' => ['label' => 'Reserve a desk', 'icon' => 'fa-chair', 'group' => 'reserve', 'order' => 30],
        'rooms' => ['label' => 'Book a room', 'icon' => 'fa-door-open', 'group' => 'reserve', 'order' => 20],
    ],
    // 'nav_links', 'welcome', 'facts', 'badges' (Task 13)
];
