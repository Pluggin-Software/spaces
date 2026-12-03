<?php
declare(strict_types=0);

namespace estuaries_modules\Spaces;

use estuaries\Authentication;
use estuaries\Core;
use estuaries\Forms;
use estuaries\Modules;
use estuaries\ModulesInterface;

/**
 * Spaces: desks and rooms in one module, on a floor plan, with off-site
 * days, holidays, approvals and reports — replacing Desk Reservations and
 * Checkout's rooms. See docs/superpowers/specs/2026-12-03-spaces-design.md
 * for the whole design.
 *
 * Built up task by task (Task 1: the constructor, every ModulesInterface
 * stub, and an empty request surface; Task 2: Access, Inventory and the
 * Manage screen; Task 3: holidays and the standard holiday generator).
 * REQUEST_METHODS only ever grows — every later task that adds a handler
 * extends it and gives that handler its own sign-in/role check (root
 * CLAUDE.md, "POST handling"; global-constraints.md, "The request
 * surface").
 */
class Spaces extends Modules implements ModulesInterface
{
    use Forms;
    use Concerns\Manage;
    use Concerns\HolidayScreens;

    /*
     * generate_standard_holidays is the Holidays admin screen's generator
     * form (Concerns\HolidayScreens); it makes its own admin check. Every
     * later task that adds a handler extends this list and gives it its
     * own sign-in/role check (root CLAUDE.md, "POST handling";
     * global-constraints.md, "The request surface").
     */
    public const REQUEST_METHODS = [
        'generate_standard_holidays',
    ];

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

    /** The spaces simplecrud_arr definition, built in the constructor; keyed 'spaces'. */
    public array $simplecrud_arr = [];

    /** Set from access()->is_admin() in the constructor; kept for the templates and for rout_manage()'s gate. */
    public bool $is_admin = false;

    /**
     * Built once from $this->session and $this->module_config['roles'] and
     * cached here (access()). Public so a test can set it directly, ahead
     * of anything that would otherwise build the real thing from the
     * session — never built for a real page request.
     */
    public ?Access $access_override = null;

    private ?Access $access_cached = null;

    private ?Inventory $inventory_cached = null;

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

        // Like Desk Reservations' own `desks` entry: tablename, page_url and
        // admin_roles come from the module itself, not the request.
        // not_in_form keeps the floor plan editor's own columns (Task 8) and
        // the two timestamps out of the form; a definition posting them
        // would save an unplaced row at 0,0 on every edit.
        $this->simplecrud_arr['spaces'] = [
            'page_title'   => 'Spaces',
            'item_name'    => 'space',
            'page_url'     => $this->links['manage'],
            'tablename'    => 'spaces',
            'showinlist'   => ['kind', 'name', 'room_number', 'desk_number', 'user_id', 'approval'],
            'showinsingle' => [
                'kind', 'name', 'room_number', 'desk_number', 'capacity', 'standing_desk',
                'number_of_monitors', 'has_desktop_computer', 'can_reserve_whole_office',
                'comments', 'roles', 'approval', 'google_calendar_id', 'user_id',
            ],
            'not_in_form' => ['plan_id', 'plan_x', 'plan_y', 'plan_w', 'plan_h', 'date_added', 'date_updated'],
            'options'     => [
                'kind' => [
                    'input_prefs' => [
                        'type'   => 'select_drop',
                        'values' => ['desk' => 'Desk', 'room' => 'Room'],
                    ],
                ],
                'approval' => [
                    'input_prefs' => [
                        'type'   => 'select_drop',
                        'values' => ['never' => 'Never', 'overnight' => 'When it runs overnight', 'always' => 'Always'],
                    ],
                ],
                'roles' => [
                    'input_prefs' => [
                        'type'  => 'user_roles_checkboxes',
                        'label' => 'Who may book (none ticked: every Spaces user)',
                    ],
                ],
                'user_id' => [
                    'input_prefs' => [
                        'label' => 'Assigned to (a desk only this person may book)',
                    ],
                ],
                'google_calendar_id' => [
                    'input_prefs' => [
                        'label' => 'Google Calendar for this room (blank: no calendar)',
                    ],
                ],
            ],
            'admin_roles' => [$this->module_config['roles'][self::ROLE_ADMIN]],
            'orderby'     => 'kind,room_number,desk_number,name',
        ];

        // Holidays are the other half of what an admin maintains here. A row
        // in this table takes that date out of the week entirely. Only one
        // field, and it is the whole point: the date. Moved from Desk
        // Reservations' own 'holidays' entry, table renamed.
        $this->simplecrud_arr['holidays'] = [
            'page_title'       => 'Holidays',
            'item_name'        => 'holiday',
            'page_url'         => $this->links['holidays'],
            'tablename'        => 'spaces_holidays',
            'fieldname_labels' => ['date' => 'Holiday'],
            'options'          => [
                'date' => ['label' => 'Date', 'input_prefs' => ['label' => 'Holiday']],
            ],
            'showinlist'   => ['date'],
            'showinsingle' => ['date'],
            // Same gate as the spaces list above: SimpleCRUD starts from
            // [1, 2] and merges this in.
            'admin_roles' => [$this->module_config['roles'][self::ROLE_ADMIN]],
            // Field name, with the direction after a pipe. SimpleCRUD splits
            // on '|' and appends its own direction otherwise, so the more
            // natural-looking 'date DESC' becomes "date DESC ASC" — a syntax
            // error that returns an empty list rather than an error.
            'orderby' => 'date|DESC',
        ];

        $this->is_admin = $this->access()->is_admin();
    }

    /**
     * This person's capabilities, built once from the session and the
     * module's resolved role ids (never a fresh session read of its own),
     * and cached — a test replaces it by setting $this->access_override
     * directly rather than rebuilding the real thing.
     */
    protected function access(): Access
    {
        if ($this->access_override !== null) {
            return $this->access_override;
        }

        return $this->access_cached ??= new Access($this->session, $this->module_config['roles'] ?? []);
    }

    /** Reads of the `spaces` table, cached for the life of the request. */
    protected function inventory(): Inventory
    {
        return $this->inventory_cached ??= new Inventory($this->db);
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
