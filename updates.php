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

if (!function_exists('spaces_1_0_0_2_add_import_map_adopted_column')) {
    /**
     * Fix round 1 (Task 14), finding I3: gives spaces_import_map its
     * `adopted` column — 1 when the importer mapped a holiday or off-site
     * row onto one that already existed in Spaces, 0 when the importer
     * created the row itself. Switchover's rollback (Task 15) needs this
     * to know which new_ids are safe to delete and which were never the
     * importer's to remove.
     *
     * column_exists() asked first, so this is safe to run twice: a fresh
     * install already has the column from assets/install/
     * spaces_import_map.sql (install_tables() skips a table that already
     * exists, so an UPGRADED database — one that ran 1.0.0.1 before this
     * key existed — is exactly the case this migration is for), and the
     * ALTER itself runs through install_script() on the module's own
     * trusted connection, never the private DB::query().
     *
     * $module is untyped (unlike spaces_1_0_0_1_create_page()'s own
     * \estuaries\Modules hint) on purpose, matching Gather's and Meetings'
     * own migration functions: this one only ever touches $module->db, so
     * a test can hand it a plain object carrying a FakeDB rather than a
     * real Modules instance (root CLAUDE.md, NoRealCoreInTestsTest).
     *
     * Fix round 2 (Task 14), finding N2: install_script()'s own result was
     * unchecked — a failed ALTER (a locked table, a disconnect mid-run)
     * returned the same "added" string as success, and the next run's
     * column_exists() check would have found the column still missing with
     * no sign anything had gone wrong. A failure now throws, which
     * Modules::run_updates() catches (its __run_update_function__ branch
     * wraps the call in try/catch(\Throwable)): the error is logged, the
     * version is NOT recorded in core_updates, and the migration is
     * attempted again on the next pass. Nothing about the success path
     * changes — same key, same ALTER.
     */
    function spaces_1_0_0_2_add_import_map_adopted_column($module): string
    {
        if ($module->db->column_exists('spaces_import_map', 'adopted')) {
            return 'spaces_import_map.adopted already exists';
        }

        if (!$module->db->install_script(
            'ALTER TABLE spaces_import_map ADD COLUMN adopted tinyint(1) NOT NULL DEFAULT 0 AFTER imported_at'
        )) {
            throw new \RuntimeException('could not add spaces_import_map.adopted');
        }

        return 'spaces_import_map.adopted added';
    }
}

$updates = [
    '1.0.0.1' => [
        '__run_update_function__' => 'spaces_1_0_0_1_create_page',
    ],
    '1.0.0.2' => [
        '__run_update_function__' => 'spaces_1_0_0_2_add_import_map_adopted_column',
    ],
];
