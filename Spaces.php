<?php
declare(strict_types=0);

namespace estuaries_modules\Spaces;

use estuaries\Authentication;
use estuaries\Core;
use estuaries\Modules;
use estuaries\ModulesInterface;

/**
 * Spaces: desks and rooms in one module, on a floor plan, with off-site
 * days, holidays, approvals and reports — replacing Desk Reservations and
 * Checkout's rooms. See docs/superpowers/specs/2026-12-03-spaces-design.md
 * for the whole design.
 *
 * This is the 1.0.0 scaffold (Task 1 of the build plan): the constructor,
 * every ModulesInterface stub, and an empty request surface. Nothing here
 * is reachable yet — REQUEST_METHODS is deliberately [], and every later
 * task that adds a handler extends it (root CLAUDE.md, "POST handling";
 * global-constraints.md, "The request surface").
 */
class Spaces extends Modules implements ModulesInterface
{
    public const REQUEST_METHODS = [];

    /*
     * Role names, held as constants rather than repeated literals (root
     * CLAUDE.md, "Roles and identity"): a module role is looked up by name,
     * never written as an id, since ids differ between databases.
     */
    public const ROLE_ADMIN = '[Spaces] Admin';
    public const ROLE_APPROVER = '[Spaces] Approver';
    public const ROLE_USER = '[Spaces] User';

    /** core_tasks.application_id, always lower case (root CLAUDE.md, "Conventions"). */
    public const APPLICATION_ID = 'spaces';

    /** spaces.kind. VARCHAR in the database, not an ENUM, so a later kind (a booth) needs no ALTER. */
    public const KINDS = ['desk', 'room'];

    public array $url_array;

    /**
     * Follows Desk Reservations' constructor exactly (parent, module_links,
     * base_url, url_array, then loader() last) minus the Google, User and
     * UsersExternal objects — those become lazy accessors in a later task,
     * once there is code that actually needs them.
     */
    public function __construct(
        Core $core,
        $get = [],
        $post = [],
        &$session = [],
        $module_name = __CLASS__,
        $attachment_id = null,
        $alternate_url_up_to_module = null,
        $module_page_vars = null
    ) {
        $module_name = 'Spaces';
        parent::__construct($core, $get, $post, $session, $module_name, $attachment_id, $alternate_url_up_to_module, $module_page_vars);

        $this->module_links(__CLASS__);

        // Not a gate: on an ajax post this only sets a 401 header and lets
        // the method run (Authentication::authenticator_roles_redirect()).
        // Every handler makes its own sign-in and role check
        // (global-constraints.md, "The request surface").
        Authentication::authenticator_roles_redirect([3]);

        $this->base_url = $this->url_up_to_module;

        $this->url_array = $this->core->module_url_array;

        $this->loader();
    }

    public function process($get = [], $post = [])
    {
        return '';
    }

    public function add($get = [], $post = [])
    {
        return '';
    }

    public function edit($id, $get = [], $post = [])
    {
        return false;
    }

    public function delete($id, $get = [], $post = []): bool
    {
        return false;
    }

    public function form_prep(array $vars_array)
    {
        return '';
    }

    public function rout_index($get = [], $post = []): string
    {
        return '';
    }

    /** JSON as an AJAX handler answers it. Copied from Desk Reservations. */
    private function json(array $data): string
    {
        return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
