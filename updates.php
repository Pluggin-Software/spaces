<?php
/**
 * database updates for this version
 *
 * $updates = [
 *     "-- version number (1.2.2) --" => [
 *          "table_name" => "-- SQL Statement --",
 *          "table_name2" => "-- another SQL Statement --"
 *      ],
 * ];
 *
 * __run_update_function__ takes the NAME of a function, not a closure: the
 * runner logs "running update function {$ud_sql}()" before calling it, and
 * calls it as $ud_sql($this) — $this being the module instance.
 *
 * Keys are matched against core_updates by exact string, with no
 * version_compare anywhere, so renaming a key re-runs that migration. Add
 * forward; never renumber one that has shipped. Spaces stays off locally
 * until the Task 13 checkpoint, so this file may still change freely until
 * then; after that, every change is a new key.
 */

if (!function_exists('spaces_1_0_0_1_create_page')) {
    /**
     * Spaces' own page, once (core 2.101.0's Modules::ensure_page()):
     * /apps/spaces, under /apps, full page.
     *
     * Roles: a site that already runs Desk Reservations or Checkout's
     * rooms (Importer::sources_present(), stubbed until Task 14) opens the
     * new page to its own admins only — the side-by-side check before
     * Switchover (Task 15) gives the page the OLD page's roles. A fresh
     * site has nothing to move, so it opens to every signed-in person.
     *
     * DEVIATION FROM THE BRIEF'S LITERAL CODE: the brief's draft read
     * $module->module_config['roles']['[Spaces] Admin'] directly. Inside
     * Modules::set_module_config(), install_tables() and run_updates() both
     * run BEFORE resolve_module_roles() turns module_config['roles'] from a
     * plain name list into name => id — so at the point this function runs,
     * that key is still config.php's ['[Spaces] Admin', '[Spaces] Approver',
     * '[Spaces] User'] and ['[Spaces] Admin'] is not a valid offset into it.
     * The brief itself flagged this ("check the order... look the Admin
     * role up by role_name... instead of module_config"), so the role is
     * looked up directly here instead.
     *
     * On a brand-new install the role row may not exist yet either (roles
     * are created in the very next step of the same build, right after this
     * migration runs) — the lookup then comes back empty and the page opens
     * to [1, 2] only rather than [1, 2, Admin]. That is narrower than
     * intended, never wider, and self-corrects the moment the module is
     * built again (Modules Admin re-reading config, or the next deploy),
     * once the role exists to be found.
     *
     * When it cannot make the page — a core older than 2.101.0, or no site
     * loaded (a CLI run without --host) — it THROWS rather than returning a
     * log line: run_updates() records a version whose function returned,
     * whatever the line said, and a recorded 1.0.0.1 never runs again, so
     * the site would be left with no Spaces page for good. A throw is shown
     * in red and leaves the version unrecorded; it runs again on the next
     * pass (Run Updates, or `bin/estuaries migrate --host=H`) once the cause
     * is fixed.
     */
    function spaces_1_0_0_1_create_page(\estuaries\Modules $module): string
    {
        if (!method_exists($module, 'ensure_page')) {
            throw new \RuntimeException(
                'Spaces needs core 2.101.0 or later to create its page (Modules::ensure_page() is missing). '
                . 'Update core, then run updates again.'
            );
        }

        if ((int) ($module->core->site['core_sites_id'] ?? 0) < 1) {
            throw new \RuntimeException(
                'Spaces could not create its page: no site is loaded. '
                . 'Run updates again from the site itself (Run Updates, or bin/estuaries migrate --host=H).'
            );
        }

        $roles = '3';

        if (\estuaries_modules\Spaces\Importer::sources_present($module->core)) {
            $admin_role = (int) ($module->db->select(
                "SELECT user_roles_id FROM user_roles WHERE role_name = :name AND app_owner = :owner AND deleted < 1",
                ['name' => \estuaries_modules\Spaces\Spaces::ROLE_ADMIN, 'owner' => 'Spaces'],
                1
            )['user_roles_id'] ?? 0);

            $roles = '1,2' . ($admin_role > 0 ? ',' . $admin_role : '');
        }

        return $module->ensure_page([
            'title'      => 'Spaces',
            'url'        => '/apps/spaces',
            'parent_url' => '/apps',
            'full_page'  => true,
            'roles'      => $roles,
        ]);
    }
}

$updates = [
    '1.0.0.1' => [
        '__run_update_function__' => 'spaces_1_0_0_1_create_page',
    ],
];
