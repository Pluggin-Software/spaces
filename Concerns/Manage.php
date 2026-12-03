<?php
declare(strict_types=0);

namespace estuaries_modules\Spaces\Concerns;

use estuaries\SimpleCRUD;
use estuaries\Templater;

/**
 * The Manage screen: every desk and room, as a SimpleCRUD list on the
 * `spaces` table. Moved from Desk Reservations' Rooms admin screen
 * (rout_rooms(), admin_screen(), get_admin_wrapper(), module_simplecrud()),
 * with its `es_dr_` CSS prefix renamed to `es_sp_` and its copy updated from
 * "Desk Reservations" to "Spaces".
 *
 * Part of the Spaces class, split out by topic; runs as Spaces, with all of
 * its properties, constants and methods — simplecrud_arr['spaces'], links,
 * is_admin and module_path all belong to the host class.
 */
trait Manage
{
    /**
     * Every desk and room people can book. Admin only — Desk Reservations'
     * rout_rooms() gate, carried over unchanged: a non-admin is redirected
     * to the booking page and the method exits rather than building a page
     * body nobody will see.
     */
    public function rout_manage($get = [], $post = []): string
    {
        if (!$this->is_admin) {
            header('Location: ' . $this->links['index']);
            exit;
        }

        return $this->admin_screen(
            $this->module_simplecrud('spaces', $get, $post),
            'Every desk and room people can book. A desk assigned to someone shows on the grid as theirs; a room\'s approval and calendar are set here.'
        );
    }

    /**
     * Dispatches a simplecrud_arr definition by key to the right SimpleCRUD
     * view (list, view, add or edit form), moved from Desk Reservations'
     * module_simplecrud() unchanged.
     */
    public function module_simplecrud(string $key, $get, $post): string
    {
        $sc = new SimpleCRUD($this->core, $this->post);

        if (!isset($get['id'])) {
            $view = 'viewlist';
        } else {
            if (isset($this->url_array[2])) {
                if ($this->url_array[2] == $this->core->reserved_url_words['editform_marker']) {
                    $view = $this->core->reserved_url_words['editform_marker'];
                } elseif ($this->url_array[2] == $this->core->reserved_url_words['deleteform_marker']) {
                    $view = $this->core->reserved_url_words['deleteform_marker'];
                }
            } elseif ($this->url_array[1] == $this->core->reserved_url_words['addform_marker']) {
                $view = $this->core->reserved_url_words['addform_marker'];
                $get['id'] = null;
            } else {
                $view = 'view';
            }
        }

        $get['id'] = $get['id'] ?? null;

        return $sc->simplecrud($this->simplecrud_arr[$key], $view, $get['id'], $this->post);
    }

    /**
     * The frame for an admin screen: a link back to the booking page, then
     * SimpleCRUD's own heading as the page title, then a line saying what
     * the list is for, and (on the list only) an extra block right after
     * that. Moved from Desk Reservations' admin_screen() (1.13.5), renamed
     * es_dr_ to es_sp_ throughout.
     *
     * SimpleCRUD's <h1> stays the page's one heading, so the intro and
     * $extra go in right after it, and only on the list: an add, edit or
     * delete screen has its own heading and gets the back link alone.
     */
    private function admin_screen(string $crud, string $intro, string $extra = ''): string
    {
        $back = '<a class="es_sp_backlink" href="' . htmlspecialchars((string) ($this->links['index'] ?? ''), ENT_QUOTES) . '">'
              . '<i class="fa-solid fa-arrow-left" aria-hidden="true"></i> Spaces</a>';

        $end = str_contains($crud, 'sc-list') ? strpos($crud, '</h1>') : false;
        if ($end !== false) {
            $after = '<p class="es_sp_intro">' . htmlspecialchars($intro, ENT_QUOTES) . '</p>' . $extra;
            $crud  = substr_replace($crud, $after, $end + strlen('</h1>'), 0);
        }

        return '<div class="es_sp_page es_sp_admin_page">' . $back . $crud . '</div>';
    }

    /**
     * The shared page wrapper (an admin button plus the content), moved
     * from Desk Reservations' get_admin_wrapper() unchanged. Nothing calls
     * this yet — rout_manage() prints admin_screen()'s own frame instead —
     * but rout_index() and the Reports screen (later tasks) both wrap
     * through here, as Desk Reservations' equivalents did.
     */
    public function get_admin_wrapper(array $wrap_temp): string
    {
        return Templater::fill_template($this->module_path . '/assets/templates/page_dashboard.twig', null, $wrap_temp);
    }
}
