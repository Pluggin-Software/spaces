<?php
declare(strict_types=0);

namespace estuaries_modules\Spaces\Concerns;

use estuaries\Templater;
use estuaries_modules\Spaces\Importer;

/**
 * The "Bring in desks and rooms" screen: a form naming which asset type
 * holds the conference rooms (or none) and the calendar those rooms share,
 * and its submit (Importer::run()). rout_import()/submit_import() check
 * only Importer::sources_present() for now — NEITHER checks spaces_live()
 * yet (Fix round 2, finding N6: an earlier draft of this comment said they
 * did). It is the admin-bar link (Concerns\Desks's tools_html()) that is
 * gated on !spaces_live() today. Task 15 must add spaces_live() refusals
 * here too, once Switchover exists to give way to its own rollback panel.
 *
 * The result of a run — summary(), any problems, and the note to check
 * things side by side — comes back as the page's own success message
 * (Core::post_save_action(), the same way the Holidays screen's standard-
 * holiday generator reports back), never rendered inside content-import
 * .twig itself. A Switch button belongs there too, once Switchover (Task
 * 15) exists to answer it; SafeHtml::message()'s allowlist drops a
 * <button>/<form> anyway, so it could not go in the message itself — Task
 * 15 adds it to this screen's own form.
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
     * where the page went.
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

        if (!Importer::sources_present($this->core)) {
            return '<div class="es_sp_page es_sp_admin_page"><p>There is nothing on this site for Spaces to bring in.</p></div>';
        }

        $importer = new Importer($this->core);

        return Templater::fill_template($this->module_path . '/assets/templates/content-import.twig', null, [
            'index_href'       => $this->links['index'] ?? '',
            'action'           => $this->links['import'] ?? '',
            'room_types'       => $importer->room_types(),
            'default_type'     => $importer->default_room_type(),
            'default_calendar' => $importer->default_room_calendar(),
        ]);
    }

    /**
     * The form's submit: admin only (checked here too — PostRouter reaches
     * this straight from the request, never through rout_import()'s own
     * gate). A blank room_type_id means "this site books no rooms here"
     * (Importer::run()'s own null, which skips rooms and room bookings
     * entirely); a non-blank one is cast to int.
     */
    public function submit_import($get = [], $post = []): bool
    {
        if (!$this->is_admin) {
            $this->core->post_save_action(null, 'Bringing in desks and rooms is for Spaces admins.', $this->links['index'] ?? '/');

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
}
