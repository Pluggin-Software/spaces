<?php
declare(strict_types=0);

namespace estuaries_modules\Spaces;

use estuaries\Authentication;
use estuaries\Core;
use estuaries\Forms;
use estuaries\Modules;
use estuaries\ModulesInterface;
use estuaries\Settings;
use estuaries\Templater;

/**
 * Spaces: desks and rooms in one module, on a floor plan, with off-site
 * days, holidays, approvals and reports — replacing Desk Reservations and
 * Checkout's rooms. See docs/superpowers/specs/2026-12-03-spaces-design.md
 * for the whole design.
 *
 * Built up task by task (Task 1: the constructor, every ModulesInterface
 * stub, and an empty request surface; Task 2: Access, Inventory and the
 * Manage screen; Task 3: holidays and the standard holiday generator;
 * Task 4: the calendar seam and the Settings screen).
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
     * form (Concerns\HolidayScreens); save_settings is the Settings
     * screen's save, below. Both make their own admin check. Every later
     * task that adds a handler extends this list and gives it its own
     * sign-in/role check (root CLAUDE.md, "POST handling";
     * global-constraints.md, "The request surface").
     */
    public const REQUEST_METHODS = [
        'generate_standard_holidays',
        'save_settings',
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

    /** core_settings' key for the Settings screen's calendar, moved from Desk Reservations' desk_reservations_calendar_id. */
    public const DESK_CALENDAR = 'spaces_desk_calendar';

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

    /**
     * A test's Calendar (always Tests\Support\RecordingCalendar — see
     * calendar() below), set directly rather than built. Never set on a
     * real page request: Spaces stays off locally, and nothing else
     * constructs one (global-constraints.md, "Local DDEV holds the real
     * Google token").
     */
    public ?Calendar $calendar_override = null;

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

    /**
     * Where desk bookings reach Google (Task 5's DeskBookings) and where
     * the Settings screen checks an id before saving it, below. Not
     * cached, unlike access()/inventory() — GoogleCalendar's own
     * construction does nothing until a method on it is actually called
     * (its GoogleAPI is built lazily), so there is nothing to gain by
     * holding one across calls, and a test replaces this entirely by
     * setting $calendar_override rather than relying on a cache being
     * empty yet.
     */
    protected function calendar(): Calendar
    {
        return $this->calendar_override ?? new GoogleCalendar($this->core);
    }

    /**
     * The Google calendar desk bookings are copied to: the Settings
     * screen's value, else config['api']['reservations_calendar_id'] in
     * /config/config.php, else '' (no calendar: bookings are saved with
     * no event). Carried over from Desk Reservations' calendar_id(), same
     * config key — nothing in /config/config.php needs to change for a
     * site already naming one there.
     */
    public function desk_calendar_id(): string
    {
        $set = trim((string) Settings::get($this->core, self::DESK_CALENDAR));
        if ($set !== '') {
            return $set;
        }

        return $this->config_calendar_id();
    }

    /** The /config/config.php fallback calendar, or ''. */
    private function config_calendar_id(): string
    {
        return trim((string) ($this->core->config['api']['reservations_calendar_id'] ?? ''));
    }

    /**
     * The Settings screen, moved from Desk Reservations' rout_settings()
     * (1.16.0): admins only. Not signed in gets the login form, returning
     * here afterwards; signed in with no admin role gets a plain line, not
     * a redirect that leaves them wondering where the page went.
     */
    public function rout_settings($get = [], $post = []): string
    {
        $this->set_area_flag('settings');

        if (!$this->is_admin) {
            if (!$this->access()->signed_in()) {
                return $this->login_prompt();
            }

            return '<div class="es_sp_page"><p>Settings are for Spaces admins.</p></div>';
        }

        return Templater::fill_template($this->module_path . '/assets/templates/content-settings.twig', null, [
            'index_href'    => $this->links['index'] ?? '',
            'action'        => $this->links['settings'] ?? '',
            'calendar_id'   => trim((string) Settings::get($this->core, self::DESK_CALENDAR)),
            'calendar_hint' => $this->config_calendar_id(),
        ]);
    }

    /**
     * The Settings form's save, moved from Desk Reservations'
     * save_settings() (1.16.1), through the calendar seam rather than
     * calling GoogleAPI directly. Admins only; a blank calendar clears the
     * setting (null), which hands back to the config fallback, or to no
     * calendar at all.
     *
     * A non-blank id is checked first: calendar()->check() answers
     * 'missing' (Google can't find it, or this site's account can't see
     * it — the id is wrong or not shared) and the save is refused outright,
     * since every booking would otherwise fail silently from then on;
     * 'unreachable' (a network blip, a quota — not the id's fault) still
     * saves, with a warning it could not be checked just now; 'ok' (a real
     * calendar Google confirms, or a debug site skipping the check
     * entirely — GoogleCalendar's own concern, not this method's) saves
     * plainly.
     */
    public function save_settings($get = [], $post = []): bool
    {
        if (!$this->is_admin) {
            $this->core->post_save_action(null, 'Settings are for Spaces admins.', $this->links['index'] ?? '/');

            return false;
        }

        $calendar = mb_substr(trim((string) ($post['calendar_id'] ?? '')), 0, 255);
        $user_id  = isset($this->session['user']['user_id']) ? (int) $this->session['user']['user_id'] : null;

        $message = 'Settings saved.';

        if ($calendar !== '') {
            $check = $this->calendar()->check($calendar);

            if ($check === 'missing') {
                $this->core->post_save_action(
                    null,
                    "Google can't find that calendar, or this site's Google account can't see it. Check the calendar id and its sharing.",
                    $this->links['settings'] ?? '/'
                );

                return false;
            }

            if ($check === 'unreachable') {
                $message = "Saved, but Google couldn't be reached to check the calendar. Bookings will show an error if the id is wrong.";
            }
        }

        if (!Settings::set($this->core, self::DESK_CALENDAR, $calendar === '' ? null : $calendar, $user_id)) {
            $this->core->post_save_action(null, 'The settings could not be saved. Try again in a minute.', $this->links['settings'] ?? '/');

            return false;
        }

        $this->core->post_save_action($message, null, $this->links['settings'] ?? '/');

        return true;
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
