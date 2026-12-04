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
    // 'widget', 'quick_actions' (Task 11); 'nav_links', 'welcome', 'facts', 'badges' (Task 13)
];
