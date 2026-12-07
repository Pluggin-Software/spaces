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
use estuaries\UsersExternal;

/**
 * Spaces: desks and rooms in one module, on a floor plan, with off-site
 * days, holidays, approvals and reports — replacing Desk Reservations and
 * Checkout's rooms. See docs/superpowers/specs/2026-12-03-spaces-design.md
 * for the whole design.
 *
 * Built up task by task (Task 1: the constructor, every ModulesInterface
 * stub, and an empty request surface; Task 2: Access, Inventory and the
 * Manage screen; Task 3: holidays and the standard holiday generator;
 * Task 4: the calendar seam and the Settings screen; Task 5: desk
 * bookings — the rules, the first-come claim, cancel and the holiday wipe;
 * Task 8: the floor plan, desks and rooms on one plan; Task 11: My
 * bookings, the dashboard widget and quick links).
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
    use Concerns\Desks;
    use Concerns\OffSiteDays;
    use Concerns\Plan;
    use Concerns\Rooms;
    use Concerns\Mine;
    use Concerns\ReportScreens;
    use Concerns\Guide;
    use Concerns\Import;

    /*
     * generate_standard_holidays is the Holidays admin screen's generator
     * form (Concerns\HolidayScreens); save_settings is the Settings
     * screen's save, below. Both make their own admin check.
     * add_desk_booking is a click on a desk (book it, or give it up); it
     * checks may_use() and, to book, may_book() for itself. week_navigator
     * (the week bar's Previous/Next/Show) and get_week_ajax (the 30-second
     * poll) are Concerns\Desks; both check signed_in() — any authenticated
     * person may look at the grid, same as Desk Reservations.
     * offsite_panel, save_offsite and remove_offsite (Concerns\OffSiteDays)
     * all check may_use() — seeing or setting an off-site day needs a
     * Spaces role, same as booking a desk; "for someone else" on top of
     * that is admin-only (access()->is_admin()).
     * ajax_plan_upload, ajax_plan_save and ajax_plan_discard
     * (Concerns\Plan) are the floor plan editor's writes; all three are
     * admin-only (access()->is_admin()).
     * ajax_room_picks and submit_room_booking (Concerns\Rooms) check
     * access()->may_use() (signed in AND holding a Spaces role, same as
     * booking a desk); cancel_booking (Concerns\Rooms, shared by desk and
     * room bookings) checks signed_in() and then that the caller is the
     * person it is for, its submitter, or an admin. ajax_approvals_table,
     * approval_approve and approval_deny (Concerns\Rooms) check
     * access()->is_approver() ([Spaces] Approver, by name, or an admin).
     * ajax_mine_table (Concerns\Mine, My bookings' own list) checks
     * access()->may_use(), same as the page. widget (Concerns\Mine) is
     * the dashboard tile: Dashboard fetches it the same way any
     * useclass/usemethod ajax caller does (html_element_post, core
     * Dashboard.php), so it has to be on this list too even though it is
     * not a rout_ page; it answers '' for anyone without a Spaces role.
     * ajax_reports_people and ajax_reports_rooms (Concerns\ReportScreens)
     * check access()->is_admin() (the office's own People/Rooms lists);
     * ajax_reports_days checks access()->signed_in() — report_filters()
     * keeps anyone but an admin to their own days. rout_reports,
     * rout_reports_csv and rout_reports_pdf are reached by name, through
     * the module handoff, never through PostRouter, so they stay off this
     * list (as every other rout_ method does). submit_import
     * (Concerns\Import, Task 14) checks access()->is_admin() — the
     * importer never runs for anyone else; rout_import is reached by name
     * like every other rout_ method, so it stays off this list too, and
     * makes its own admin check besides. submit_switch and submit_rollback
     * (Concerns\Import, Task 15) check Authentication::is_allowed()
     * against [1, 2] directly — Super Users and Admins only, never
     * [Spaces] Admin, since the Switch changes pages, redirects and
     * another module's switch, as Modules Admin does; rout_import stays
     * off this list too and shows the rollback panel itself once live.
     * Every later task that adds a handler extends this list and gives it
     * its own sign-in/role check (root CLAUDE.md, "POST handling";
     * global-constraints.md, "The request surface").
     */
    public const REQUEST_METHODS = [
        'generate_standard_holidays',
        'save_settings',
        'add_desk_booking',
        'week_navigator',
        'get_week_ajax',
        'offsite_panel',
        'save_offsite',
        'remove_offsite',
        'ajax_plan_upload',
        'ajax_plan_save',
        'ajax_plan_discard',
        'ajax_room_picks',
        'submit_room_booking',
        'cancel_booking',
        'ajax_approvals_table',
        'approval_approve',
        'approval_deny',
        'ajax_mine_table',
        'widget',
        'ajax_reports_people',
        'ajax_reports_days',
        'ajax_reports_rooms',
        'submit_import',
        'submit_switch',
        'submit_rollback',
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

    /*
     * The floor plan (Concerns\Plan), in core_settings: its picture, the
     * picture's height over its width, its alt text, its caption and its
     * text version. Desk Reservations' desk_plan_* keys, renamed.
     */
    public const PLAN_IMAGE = 'spaces_plan_image';
    public const PLAN_RATIO = 'spaces_plan_ratio';
    public const PLAN_ALT = 'spaces_plan_alt';
    public const PLAN_CAPTION = 'spaces_plan_caption';
    public const PLAN_TEXT = 'spaces_plan_text';

    /** The upload folder the plan editor stores pictures in, and the only one ajax_plan_save() takes one from. */
    public const PLAN_FOLDER = 'spaces-plan';

    /**
     * Desk Reservations' own plan folder. The importer re-records its
     * picture as Spaces' plan; ajax_plan_save() never deletes a picture
     * here, since Desk Reservations still points at it until cleanup.
     */
    public const OLD_PLAN_FOLDER = 'desk-plan';

    /** The largest floor plan picture ajax_plan_upload() takes: 5 MB. */
    public const PLAN_MAX_BYTES = 5242880;

    /** What a floor plan picture may be, by extension and by what its bytes say it is. */
    public const PLAN_EXTENSIONS = ['png', 'jpg', 'jpeg'];
    public const PLAN_MIME_TYPES = ['image/png', 'image/jpeg'];
    /** The stored name's extension, from the picture's bytes, never its name. */
    public const PLAN_MIME_EXTENSIONS = ['image/png' => 'png', 'image/jpeg' => 'jpg'];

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

    /** A test's CoreUploads (a fake), set directly; never set on a real request (Concerns\Plan::uploads()). */
    public ?\estuaries\CoreUploads $uploads_override = null;

    /** A test's uploaded picture, as $_FILES would hold it; never set on a real request (Concerns\Plan::uploaded_file()). */
    public ?array $uploaded_file_override = null;

    /** A test's guest lookup (a stub), set directly; never set on a real request. */
    public ?UsersExternal $users_external_override = null;

    /**
     * A test's mailer (Concerns\Rooms): fn (string $kind, array $to, string
     * $subject, string $html): bool, called in place of
     * Mailer::sendmailtoroles()/sendamail2() when set. $kind is 'roles' for
     * an approver notice, 'direct' for a person's own receipt or decision.
     * Never set on a real page request.
     */
    public ?\Closure $mailer_override = null;

    /** A test's CoreTasks (Concerns\Rooms), set directly; never set on a real request. */
    public ?\estuaries\CoreTasks $tasks_override = null;

    /**
     * A test's answer for spaces_live(), ahead of Switchover::live($this
     * ->core)'s own answer — a test sets this directly to force either
     * branch without having to make Switchover::live() itself true or
     * false through the database. Never set on a real page request.
     */
    public ?bool $spaces_live_override = null;

    /** The week the page is showing, as posted with a click; 0 when it said nothing. */
    private int $answer_week = 0;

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
                //radio buttons, not a select_drop: its opening blank saved
                //approval '' (checkpoint B); nothing picked posts nothing,
                //and the column's default, 'never', applies
                'approval' => [
                    'input_prefs' => [
                        'type'   => 'radiobuttons',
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
                'can_reserve_whole_office' => [
                    'input_prefs' => [
                        'label' => 'Can reserve whole room (one person may book every desk in this room)',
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
     * Desk days: the rules, the claim, cancel (DeskBookings), over this
     * request's calendar and the desk calendar. Not cached, like
     * calendar(): a test that changes the calendar setting mid-test gets
     * it on the next call.
     */
    protected function desk_bookings(): DeskBookings
    {
        return new DeskBookings($this->core, $this->calendar(), $this->inventory(), new Holidays($this->db), $this->desk_calendar_id());
    }

    /**
     * Room windows: the rules, the claim, approval, cancel (RoomBookings).
     * Each room carries its own calendar (spaces.google_calendar_id), so
     * this needs no calendar id of its own. Not cached, like
     * desk_bookings(): a test that changes a room's approval setting
     * mid-test gets it on the next call.
     */
    protected function room_bookings(): RoomBookings
    {
        return new RoomBookings($this->core, $this->calendar(), $this->inventory());
    }

    /** Guests (users_external rows): found or made by name and email. */
    protected function users_external(): UsersExternal
    {
        return $this->users_external_override ?? new UsersExternal($this->core, [], [], []);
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

    /**
     * A click on a desk: book it for the day, or (add_reservation empty)
     * give up the booking held on it. Moved line for line from Desk
     * Reservations' add_room_reservation(); the posted desk is spaces_id.
     *
     * Anyone who may use Spaces may book FOR a colleague -- that is what
     * the "Who is this reservation for?" picker is for -- so the gate for
     * booking is may_use(), then may_book() for the desk itself.
     * Cancelling is narrower (Minor 5, final review, Kevin 2026-12-07,
     * "Own bookings only" -- this replaces Desk Reservations' 2026-10-16
     * "anyone signed in may book or cancel for a colleague" decision):
     * the SIGNED-IN caller must be the booking's own person, its
     * submitter, or an admin (Access::may_cancel()), checked below for
     * every row before anything is written. The constructor's
     * authenticator_roles_redirect() is not a gate on its own: on an ajax
     * post it sets a 401 header and returns. Every answer is JSON, which
     * is what the page reads: booking_answer(), need_hours (off-site that
     * day: when will they be at the desk?) or signed_out.
     */
    public function add_desk_booking($get = [], $post = []): string
    {
        if (!$this->access()->may_use()) {
            return $this->json(['signed_out' => $this->login_prompt()]);
        }

        $post = $this->default_to_me($post);
        $this->answer_week = max(0, (int) ($post['week_start'] ?? 0));

        $me = $this->access()->me();
        $post['submitter_user_id'] = $me;
        $post['users_external_id'] = null;
        $posted['type'] = null;
        $posted['id'] = null;
        $posted['spaces_id'] = $post['spaces_id'] ?? null;
        $posted['user_id'] = $post['user_id'] ?? null;

        if (isset($post['user_other_email']) && trim((string) $post['user_other_email']) !== '') {
            $extuser = $this->users_external()->process($post['user_other_name'] ?? '', trim((string) $post['user_other_email']));
            $post['users_external_id'] = (int) ($extuser['users_external_id'] ?? 0) ?: null;
            $post['user_id'] = null;
            $posted['user_other_email'] = $post['user_other_email'];
            $posted['users_external_id'] = $post['users_external_id'];
        } else {
            $posted['user_id'] = $post['user_id'];
        }

        $who = [
            'user_id'           => $post['user_id'] !== null ? (int) $post['user_id'] : null,
            'users_external_id' => $post['users_external_id'],
        ];

        //Any row by id, removed or not, so a booking on a desk an admin has
        //since removed can still be given up (the strip's Cancel); booking
        //one is refused below ("That desk is no longer in use.").
        $this_desk = $this->inventory()->get((int) ($post['spaces_id'] ?? 0));
        if ($this_desk === null || ($this_desk['kind'] ?? '') !== 'desk') {
            //A stale tab: the page re-polls and holds desk ids from whenever
            //it was last rendered.
            return $this->booking_answer(
                ['text' => 'That desk could not be found. Reload the page and try again.', 'type' => 'error'], $posted, null);
        }

        $date = (string) ($post['date'] ?? '');
        $parsed = \DateTime::createFromFormat('!Y-m-d', $date);

        //The page greys out past days; nothing stopped a request from
        //booking or canceling one anyway. History stays as it happened.
        if (!$parsed || $parsed->format('Y-m-d') !== $date || $date < date('Y-m-d')) {
            return $this->booking_answer(
                ['text' => 'That day has passed, so its bookings can no longer be changed.', 'type' => 'error'], $posted, $parsed ? $date : null);
        }

        $want_add = isset($post['add_reservation']) && $post['add_reservation'] <> '';
        $clicked  = (int) $this_desk['spaces_id'];
        $bookings = $this->desk_bookings();

        //this person's bookings for the day, before anything changes
        $mine = $bookings->for_person_on($date, $who);
        $holding_this = array_values(array_filter($mine, fn ($r) => (int) $r['spaces_id'] === $clicked));

        if (!$want_add) {
            //A click on a desk you hold gives it up. Minor 5 (final
            //review, Kevin 2026-12-07, "Own bookings only"): the SIGNED-IN
            //caller, not $who (who may be a colleague selected in the
            //picker), must own the booking, have submitted it, or be an
            //admin -- the same rule cancel_booking() already applies to
            //the generic cancel path (Access::may_cancel()). Checked for
            //every row before anything is written, so a refusal changes
            //nothing at all.
            foreach ($holding_this as $rs) {
                if (!$this->access()->may_cancel((int) ($rs['user_id'] ?? 0), (int) ($rs['submitter_user_id'] ?? 0))) {
                    return $this->booking_answer(['text' => 'You may not cancel that booking.', 'type' => 'error'], $posted, $date);
                }
            }

            $removal_failed = false;
            foreach ($holding_this as $rs) {
                if (!$bookings->cancel((int) $rs['spaces_bookings_id'])) {
                    $removal_failed = true;
                }
            }

            if ($removal_failed) {
                $message = ['text' => 'Reservation Not Removed: the desk calendar did not respond. Try again in a minute.', 'type' => 'error'];
            } elseif ($holding_this) {
                $message = ['text' => 'Reservation Removed', 'type' => 'success'];
                //no desk left that day: an off-site entry keeps its place, loses its hours
                if (!$post['users_external_id'] && count($mine) === count($holding_this)) {
                    (new OffSite($this->db))->set_desk_hours((int) $post['user_id'], $date, null, null);
                }
            } else {
                $message = ['text' => 'That booking had already been removed.', 'type' => 'info'];
            }

            return $this->booking_answer($message, $posted, $date);
        }

        //A stale screen can offer a desk they already hold. Nothing to do.
        if ($holding_this) {
            return $this->booking_answer(
                ['text' => 'That desk is already booked for them.', 'type' => 'info'], $this->posted_for($post, $posted), $date);
        }

        //A desk limited to roles the booker does not hold.
        if (!$this->access()->may_book($this_desk)) {
            return $this->booking_answer(['text' => "That desk isn't one you can book.", 'type' => 'error'], $posted, $date);
        }

        //Every rule the page applies by greying a desk out, applied here,
        //before anything is touched — so a refusal changes nothing.
        if ($refusal = $bookings->refusal($this_desk, $who, $date)) {
            return $this->booking_answer(['text' => $refusal, 'type' => 'error'], $posted, $date);
        }

        //Off-site that day too (Desk Reservations 1.14.0): they say when
        //they will be at the desk before anything is claimed. Staff only; a
        //guest is never off-site.
        $hours = null;
        if (!$post['users_external_id'] && (int) $post['user_id'] > 0
            && ($away = (new OffSite($this->db))->entry((int) $post['user_id'], $date))) {
            $sent = isset($post['desk_from']) || isset($post['desk_to']);

            //Moving desks, or taking the second desk of a whole office, on a
            //day they are already off-site: hours are saved only while a desk
            //is held that day, so a saved pair means they already answered
            //this. Keep them rather than re-asking (Kevin, 2026-11-20).
            //Posted hours still win over saved ones.
            if (!$sent && $away['desk_from'] && $away['desk_to']) {
                $hours = [$away['desk_from'], $away['desk_to']];
            } else {
                $problem = OffSite::hours_problem($post['desk_from'] ?? null, $post['desk_to'] ?? null);
                if ($problem !== null) {
                    return $this->json(['need_hours' => Templater::fill_template($this->module_path . '/assets/templates/offsite-hours.twig', null, [
                        'spaces_id' => $clicked,
                        'desk'      => Inventory::label($this_desk),
                        'date'      => $date,
                        'long'      => date('l, F j', strtotime($date)),
                        'where'     => $away['location'],
                        'is_me'     => (int) $post['user_id'] === $me,
                        'name'      => $bookings->person_name((int) $post['user_id']),
                        'desk_from' => OffSite::time_value($post['desk_from'] ?? null) ?? OffSite::DEFAULT_FROM,
                        'desk_to'   => OffSite::time_value($post['desk_to'] ?? null) ?? OffSite::DEFAULT_TO,
                        'error'     => $sent ? $problem : null,
                    ])]);
                }
                $hours = [OffSite::time_value($post['desk_from']), OffSite::time_value($post['desk_to'])];
            }
        }

        //Claim the desk. The UNIQUE slot_key is what makes this first-come:
        //of two simultaneous claims the database keeps one.
        if (!$claim_id = $bookings->claim($this_desk, $who, $me, $date)) {
            return $this->booking_answer(
                ['text' => 'Someone else booked that desk a moment ago. Pick another one.', 'type' => 'error'], $posted, $date);
        }

        //Only the winner gets a calendar event. === false: with no calendar
        //set the answer is '', and the booking is saved with no event.
        $event_id = $this->calendar()->create($this->desk_calendar_id(), $bookings->title($this_desk, $who), $date, $date, '', true);
        if ($event_id === false) {
            $bookings->release_claim($claim_id, null);

            return $this->booking_answer(
                ['text' => 'Reservation Failed: the desk calendar did not respond, so nothing was booked. Try again in a minute.', 'type' => 'error'], $posted, $date);
        }

        $bookings->attach_event($claim_id, $event_id);

        //A new desk replaces the day's other bookings, except the other desk
        //of an office that can be booked whole — holding both is the point.
        $removal_failed = false;
        foreach ($mine as $res) {
            $whole_office = (int) $res['can_reserve_whole_office'] > 0 && (string) $res['room_number'] === (string) $this_desk['room_number'];

            if (!$whole_office && !$bookings->cancel((int) $res['spaces_bookings_id'])) {
                $removal_failed = true;
            }
        }

        //The old booking still stands, so undo the new one rather than leave
        //this person holding two desks.
        if ($removal_failed) {
            $bookings->release_claim($claim_id, $event_id === '' ? null : $event_id);

            return $this->booking_answer(
                ['text' => 'Nothing Changed: the desk calendar did not respond, so your earlier booking could not be moved. Try again in a minute.', 'type' => 'error'], $posted, $date);
        }

        if ($hours) {
            (new OffSite($this->db))->set_desk_hours((int) $post['user_id'], $date, $hours[0], $hours[1]);
        }

        return $this->booking_answer(['text' => 'Reservation Saved', 'type' => 'success'], $this->posted_for($post, $posted), $date);
    }

    /** The day panel's idea of whom it is drawn for, after a booking. */
    private function posted_for(array $post, array $posted): array
    {
        if ($post['users_external_id']) {
            $posted['type'] = 'external';
            $posted['id'] = $post['users_external_id'];
            $posted['user_id'] = null;
        } else {
            $posted['type'] = 'internal';
            $posted['id'] = $post['user_id'];
            $posted['user_id'] = $post['user_id'];
        }

        return $posted;
    }

    /**
     * Nobody picked in "Who is this reservation for?" means the booking is
     * for the person signed in. The dropdown starts on the signed-in user,
     * but it can be cleared, and then it posts ''. Desk Reservations saved
     * that as user_id 0: a desk held on the calendar by nobody. A guest
     * email wins over this — it is a booking for someone else — so the
     * default applies only when there is none.
     */
    private function default_to_me(array $post): array
    {
        if (empty($post['user_id']) && trim((string) ($post['user_other_email'] ?? '')) === '') {
            $post['user_id'] = $this->access()->me();
        }

        return $post;
    }

    /**
     * How a page runs the module (Core::run_module_class_process): the URL
     * after m~ picks the rout_ method. No usemethod branch, ever — see
     * RequestSurfaceTest::testTheDangerousMethodsAreNotReachable.
     */
    public function process($get = [], $post = [])
    {
        return parent::view($get['id'] ?? null, $get, $post);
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

    /**
     * The Spaces page: the desk week (Concerns\Desks), with a tab bar
     * across the top to Rooms (a later task) and My bookings (a later
     * task). The tab the page lands on is Desks when the site has any
     * live desk, else Rooms — least friction: a site with only rooms
     * never lands on an empty grid. Before the Switch
     * (!spaces_live(), below), a non-admin sees only the note, and
     * nothing else — not even the tab bar.
     */
    public function rout_index($get = [], $post = []): string
    {
        $this->set_area_flag('dashboard');

        if (!$this->spaces_live() && !$this->is_admin) {
            return '<div class="es_sp_page"><p class="es_sp_switch_note">Spaces opens here soon. Until then, keep booking where you do today.</p></div>';
        }

        $has_desks = (bool) $this->inventory()->all('desk');

        //no desks: the page opens on the Rooms screen, not a lit Rooms tab
        //over an empty Desks one
        if (!$has_desks) {
            return $this->rout_rooms($get, $post);
        }

        $current = 'desks';

        $temp = [
            'is_admin'  => $this->is_admin,
            'links'     => $this->links,
            'has_desks' => $has_desks,
        ];

        if ($has_desks) {
            $temp['desk_form'] = $this->initial_week();
            $temp += $this->booking_for_vars();
            $temp['upcoming'] = $this->upcoming_strip($this->default_to_me([]));
            //The key's "Floor plan is under the table" link, only when there
            //is one: with no picture the table draws no plan for #map to reach.
            $temp['has_plan'] = trim((string) (Settings::get($this->core, self::PLAN_IMAGE) ?? '')) !== '';
        }

        $wrap_temp = [
            'tabs'    => $this->tabs_nav($current),
            'content' => Templater::fill_template($this->module_path . '/assets/templates/content-dashboard.twig', null, $temp),
        ];

        return $this->get_admin_wrapper($wrap_temp);
    }

    /**
     * Whether Spaces is live for this site yet (the Switch):
     * Switchover::live($this->core) — switched, or nothing on this
     * database to move. $spaces_live_override is a test's seam, ahead of
     * Switchover::live()'s own database-backed answer.
     */
    public function spaces_live(): bool
    {
        return $this->spaces_live_override ?? Switchover::live($this->core);
    }

    /** JSON as an AJAX handler answers it. Copied from Desk Reservations. */
    private function json(array $data): string
    {
        return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
