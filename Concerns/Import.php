<?php
declare(strict_types=0);

namespace estuaries_modules\Spaces\Concerns;

use estuaries\Authentication;
use estuaries\Settings;
use estuaries\Templater;
use estuaries_modules\Spaces\Importer;
use estuaries_modules\Spaces\Switchover;

/**
 * The "Bring in desks and rooms" screen (rout_import()/submit_import(),
 * Importer::run()), and, once Spaces is live (Switchover::live()), the same
 * screen showing the Switch's own rollback panel instead (submit_switch(),
 * submit_rollback()).
 *
 * Before the Switch, rout_import() also hands the template the Switch
 * button's own blockers (Switchover::blockers()) — SafeHtml::message()'s
 * allowlist drops a <button>/<form>, so neither it nor the rollback panel
 * can go through submit_import()'s own success-message report, and both
 * live in content-import.twig itself. The result of a Switch or a rollback
 * is handed back the same way: stashed in the session as a one-time flash
 * (takeSwitchFlash()), since it too is a steps list (and, for a rollback,
 * the made_since table) that a stripped message banner cannot carry, and
 * read back on the redirect this method's own post_save_action() sends to.
 *
 * Part of the Spaces class, split out by topic; runs as Spaces, with all of
 * its properties and methods — core, db, session, links, is_admin,
 * module_path, access() — belonging to the host class.
 */
trait Import
{
    /**
     * Admin only, same shape as rout_settings(): not signed in gets the
     * login form, returning here afterwards; signed in with no admin role
     * gets a plain line rather than a redirect that leaves them wondering
     * where the page went. Once Spaces is live, this shows the rollback
     * panel instead of the import form — the importer has no business
     * running again after the Switch.
     */
    public function rout_import($get = [], $post = []): string
    {
        $this->set_area_flag('import');

        if (!$this->is_admin) {
            if (!$this->access()->signed_in()) {
                return $this->login_prompt();
            }

            return '<div class="es_sp_page"><p>Bringing in desks and rooms is for Spaces admins.</p></div>';
        }

        $flash = $this->takeSwitchFlash();
        $importer = new Importer($this->core);
        $switchover = new Switchover($this->core, $importer);
        $partial = $switchover->partial();
        //Super Users and Admins only ([1, 2]) may switch or roll back
        //(submit_switch()/submit_rollback()'s own gate) — a Spaces admin
        //who is not one of those still sees the import form (or the
        //rollback screen's own informational text), just not the button
        //(Fix round 1, M3).
        $can_switch = Authentication::is_allowed($this->session['user_roles'] ?? [], [1, 2]);

        if ($this->spaces_live() || $partial) {
            $switched_at = Settings::get($this->core, Switchover::SWITCHED_AT);

            if ($switched_at === null && !$partial) {
                //live with nothing ever switched: a fresh site with nothing
                //on it for Spaces to have moved from.
                return '<div class="es_sp_page es_sp_admin_page"><p>There is nothing on this site for Spaces to bring in.</p></div>';
            }

            return Templater::fill_template($this->module_path . '/assets/templates/content-import.twig', null, [
                'index_href'  => $this->links['index'] ?? '',
                'mode'        => 'rollback',
                'action'      => $this->links['import'] ?? '',
                'switched_at' => $switched_at,
                'partial'     => $partial,
                'can_switch'  => $can_switch,
                'flash'       => $flash,
            ]);
        }

        if (!Importer::sources_present($this->core)) {
            return '<div class="es_sp_page es_sp_admin_page"><p>There is nothing on this site for Spaces to bring in.</p></div>';
        }

        return Templater::fill_template($this->module_path . '/assets/templates/content-import.twig', null, [
            'index_href'       => $this->links['index'] ?? '',
            'mode'             => 'import',
            'action'           => $this->links['import'] ?? '',
            'room_types'       => $importer->room_types(),
            'default_type'     => $importer->default_room_type(),
            'default_calendar' => $importer->default_room_calendar(),
            'blockers'         => $switchover->blockers(),
            'can_switch'       => $can_switch,
            'flash'            => $flash,
        ]);
    }

    /**
     * The form's submit: admin only (checked here too — PostRouter reaches
     * this straight from the request, never through rout_import()'s own
     * gate). A blank room_type_id means "this site books no rooms here"
     * (Importer::run()'s own null, which skips rooms and room bookings
     * entirely); a non-blank one is cast to int. Refuses once Spaces is
     * live — the importer has no business running again after the Switch.
     */
    public function submit_import($get = [], $post = []): bool
    {
        if (!$this->is_admin) {
            $this->core->post_save_action(null, 'Bringing in desks and rooms is for Spaces admins.', $this->links['index'] ?? '/');

            return false;
        }

        if ($this->spaces_live()) {
            $this->core->post_save_action(null, 'Spaces already has its own bookings here; there is nothing left to bring in.', $this->links['import'] ?? '/');

            return false;
        }

        if (!Importer::sources_present($this->core)) {
            $this->core->post_save_action(null, 'There is nothing on this site for Spaces to bring in.', $this->links['import'] ?? '/');

            return false;
        }

        $importer = new Importer($this->core);

        //a posted id that no longer names a live room type (stale page, a
        //tampered request) is treated as None rather than handed to run()
        //unchecked (Fix round 1 minor).
        $posted_type  = trim((string) ($post['room_type_id'] ?? ''));
        $room_type_id = null;
        if ($posted_type !== '' && ctype_digit($posted_type)) {
            $candidate = (int) $posted_type;
            if (in_array($candidate, array_column($importer->room_types(), 'asset_types_id'), true)) {
                $room_type_id = $candidate;
            }
        }

        $room_calendar = mb_substr(trim((string) ($post['room_calendar'] ?? '')), 0, 255);

        $result = $importer->run($room_type_id, $room_calendar);

        $report = '<p>' . htmlspecialchars(Importer::summary($result), ENT_QUOTES) . '</p>';

        if ($result['problems']) {
            $report .= '<ul>';
            foreach ($result['problems'] as $problem) {
                $report .= '<li>' . htmlspecialchars($problem, ENT_QUOTES) . '</li>';
            }
            $report .= '</ul>';
        }

        $report .= '<p>Check them side by side, then switch when you&rsquo;re ready.</p>';

        $this->core->post_save_action($report, null, $this->links['import'] ?? '/');

        return true;
    }

    /**
     * The Switch itself. Super Users and Admins only ([1, 2] — never
     * [Spaces] Admin: this changes pages, redirects and another module's
     * switch, the same gate Modules Admin uses). The steps list (and any
     * failure message) is handed back as a one-time session flash,
     * read by rout_import() on the redirect this sends to — a stripped
     * SafeHtml::message() banner cannot carry a steps list.
     */
    public function submit_switch($get = [], $post = []): bool
    {
        if (!Authentication::is_allowed($this->session['user_roles'] ?? [], [1, 2])) {
            $this->core->post_save_action(null, 'Switching Spaces live is for Super Users and Admins.', $this->links['import'] ?? '/');

            return false;
        }

        $importer   = new Importer($this->core);
        $switchover = new Switchover($this->core, $importer);
        $actor      = (int) ($this->session['user']['user_id'] ?? 0);

        $result = $switchover->switch($actor);

        $this->core->session['spaces_switch_flash'] = ['kind' => 'switch', 'result' => $result];
        $this->core->post_save_action(null, null, $this->links['import'] ?? '/');

        return (bool) ($result['ok'] ?? false);
    }

    /**
     * Rolling the Switch back. Super Users and Admins only, same gate as
     * submit_switch().
     */
    public function submit_rollback($get = [], $post = []): bool
    {
        if (!Authentication::is_allowed($this->session['user_roles'] ?? [], [1, 2])) {
            $this->core->post_save_action(null, 'Rolling Spaces back is for Super Users and Admins.', $this->links['import'] ?? '/');

            return false;
        }

        $importer   = new Importer($this->core);
        $switchover = new Switchover($this->core, $importer);
        $actor      = (int) ($this->session['user']['user_id'] ?? 0);

        $result = $switchover->rollback($actor);

        $this->core->session['spaces_switch_flash'] = ['kind' => 'rollback', 'result' => $result];
        $this->core->post_save_action(null, null, $this->links['import'] ?? '/');

        return (bool) ($result['ok'] ?? false);
    }

    /**
     * The one-time flash submit_switch()/submit_rollback() leave in the
     * session for the redirect they send to — $this->session is a
     * snapshot taken when this request's Spaces object was built (root
     * CLAUDE.md, "A module's session is core's session"), so both the
     * write and this read go through $this->core->session, which IS the
     * live $_SESSION (Core::$session is bound to it by reference).
     *
     * @return ?array{kind: 'switch'|'rollback', result: array}
     */
    private function takeSwitchFlash(): ?array
    {
        $flash = $this->core->session['spaces_switch_flash'] ?? null;
        unset($this->core->session['spaces_switch_flash']);

        return $flash;
    }
}
