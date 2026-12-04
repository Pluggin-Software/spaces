<?php
declare(strict_types=1);

namespace estuaries_modules\Spaces\Tests\Support;

use estuaries\Core;
use estuaries\Settings;
use estuaries_modules\Spaces\Access;
use estuaries_modules\Spaces\DeskBookings;
use estuaries_modules\Spaces\Holidays;
use estuaries_modules\Spaces\Inventory;
use estuaries_modules\Spaces\RoomBookings;
use estuaries_modules\Spaces\Spaces;
use estuaries_modules\Spaces\Switchover;
use ReflectionClass;
use ReflectionProperty;
use Tests\Support\Paths;
use Tests\Support\SqliteDB;
use Tests\Support\SwitchesModules;

/**
 * A constructorless Spaces over a real in-memory SQLite database
 * (Tests\Support\SqliteDB — a test here has to see a UNIQUE key and a real
 * join, not just a recorded statement), modeled on Chat's own
 * Tests/Support/ChatHarness.php.
 *
 * Every later task's test calls setUpSpaces(), reads $this->db / $this->core
 * / $this->spaces / $this->scratch, and calls tearDownSpaces() — never
 * builds a real estuaries\Core (root CLAUDE.md, NoRealCoreInTestsTest).
 */
trait SpacesHarness
{
    use SwitchesModules;

    protected SqliteDB $db;
    protected Core $core;
    protected Spaces $spaces;

    /** The scratch app_root, removed in tearDownSpaces(). */
    protected string $scratch;

    /**
     * Opt-in: set true, before tearDownSpaces() runs, by a test that
     * deliberately provokes a genuine DB failure (a SQLite trigger, a
     * UNIQUE collision it expects) — tearDownSpaces() then skips its own
     * assertion that $this->db->error_array is empty (Fix round 2, finding
     * N5). Left false, an unexpected SQL error anywhere in a test now fails
     * the test itself, rather than being silently discarded.
     */
    protected bool $expects_db_errors = false;

    private ?array $saved_session = null;

    /** Every route Spaces mounts under /apps/spaces/m~/…, index excepted. */
    private const ROUTES = ['manage', 'holidays', 'settings', 'reports', 'rooms', 'mine', 'approvals', 'import'];

    protected function setUpSpaces(int $me = 28, array $roles = [3, 901]): void
    {
        $this->saved_session ??= $_SESSION ?? [];
        $_SESSION = ['user_roles' => $roles, 'user' => ['user_id' => $me]];

        // Called a second time in one test (a fresh start mid-test): the
        // first call's scratch folder goes now, since tearDownSpaces() only
        // knows the latest one.
        if (isset($this->scratch) && is_dir($this->scratch)) {
            self::removeScratch($this->scratch);
        }
        Settings::forget();
        // Switchover::live()'s own per-request cache (held in a static,
        // since a real request has no other place to hold it) would
        // otherwise leak its FIRST answer across every later test in this
        // same PHPUnit process — there is no request boundary between
        // tests to clear it on its own.
        Switchover::forget();
        Switchover::$live_override = null;

        $this->db = new SqliteDB();
        SpacesSchema::create($this->db);

        // DB::insert(..., true) asks MySQL's LAST_INSERT_ID(); SQLite calls
        // the same thing last_insert_rowid(), so production code that needs
        // a new id runs unchanged here (as ChatHarness does).
        $pdo = $this->db->pdo;
        $pdo->createFunction('LAST_INSERT_ID', static fn(): int => (int) $pdo->lastInsertId(), 0);

        $this->scratch = sys_get_temp_dir() . '/spaces_test_' . bin2hex(random_bytes(6));
        mkdir($this->scratch, 0700, true);

        $this->core = (new ReflectionClass(Core::class))->newInstanceWithoutConstructor();
        $this->core->db       = $this->db;
        $this->core->site     = ['core_sites_id' => 1, 'site_name' => 'Test Site'];
        $this->core->config   = [
            'timezone'              => 'America/New_York',
            'site_upload_directory' => '/assets/uploads',
            'url'                   => 'https://example.test',
            'website_protocol'      => 'https://',
        ];
        $this->core->app_root = $this->scratch;
        $this->core->debug    = true;
        $this->core->session  = &$_SESSION;
        // Typed, no default; CoreTasks' link and Concerns\Rooms' email links
        // (Task 10) build off it, as Checkout's own request_authorization()
        // does off the real one.
        $this->core->full_base_web_url = 'https://example.test';
        // Typed, no default; estuaries\User's own parent (UserRegistry)
        // reads it in its constructor, so booking_for_vars() (Concerns\Desks,
        // shared by the desk and the Rooms page) needs it even though no
        // existing test had built a User at runtime before Task 10 (every
        // prior rout_index() call had no desks, which skips it).
        $this->core->domain = 'example.test';

        // 900/901/902: the three roles Spaces declares (config.php's
        // 'roles'), app_owner 'Spaces' — a migration or the importer finds
        // a role by role_name + app_owner, never by id (root CLAUDE.md,
        // "Roles and identity").
        $this->db->insert(
            "INSERT INTO user_roles (user_roles_id, role_name, app_owner, deleted) VALUES (900, :admin, 'Spaces', 0)",
            ['admin' => Spaces::ROLE_ADMIN]
        );
        $this->db->insert(
            "INSERT INTO user_roles (user_roles_id, role_name, app_owner, deleted) VALUES (901, :user, 'Spaces', 0)",
            ['user' => Spaces::ROLE_USER]
        );
        $this->db->insert(
            "INSERT INTO user_roles (user_roles_id, role_name, app_owner, deleted) VALUES (902, :approver, 'Spaces', 0)",
            ['approver' => Spaces::ROLE_APPROVER]
        );

        $this->spaces = (new ReflectionClass(Spaces::class))->newInstanceWithoutConstructor();
        $this->spaces->core   = $this->core;
        $this->spaces->db     = $this->db;
        $this->spaces->session = $_SESSION;
        $this->spaces->module_path = Paths::module('Spaces');
        $this->spaces->module_name = 'Spaces';
        $this->spaces->module_config = [
            'roles'               => [
                Spaces::ROLE_ADMIN    => 900,
                Spaces::ROLE_USER     => 901,
                Spaces::ROLE_APPROVER => 902,
            ],
            'module_machine_name' => 'es_spaces',
        ];
        $this->spaces->get  = [];
        $this->spaces->post = [];

        // modules_folder is protected on Modules — Spaces runs from
        // web/modules-added, never web/modules (root CLAUDE.md, "No
        // literal /modules/…/ or /modules-added/…/ paths").
        (new ReflectionProperty(\estuaries\Modules::class, 'modules_folder'))->setValue($this->spaces, '/modules-added');

        $links = ['index' => '/apps/spaces'];
        foreach (self::ROUTES as $route) {
            $links[$route] = '/apps/spaces/m~/' . $route;
        }
        // loader()'s own rule for a multi-word rout_ method (Modules::loader():
        // str_replace('_', '/', $method)) — reports_csv/reports_pdf are reached
        // as /reports/csv and /reports/pdf, not /reports_csv (Task 12).
        $links['reports_csv'] = '/apps/spaces/m~/reports/csv';
        $links['reports_pdf'] = '/apps/spaces/m~/reports/pdf';
        $this->spaces->links = $links;
        $this->spaces->internal_links = $links;
        // A dynamic property (Modules never declares it): the constructor's
        // $this->base_url = $this->url_up_to_module, never run here.
        // Concerns\Rooms::approvals_table() reads it for the Deny form's
        // action (Task 10).
        $this->spaces->base_url = $links['index'];

        // RecordingCalendar does not exist until Task 4; set the override
        // only once the property does, so this harness does not fail every
        // test between now and then.
        if (property_exists($this->spaces, 'calendar_override') && class_exists(RecordingCalendar::class)) {
            $this->spaces->calendar_override = new RecordingCalendar();
        }

        // Neither property exists until Task 10; guarded the same way, so
        // this harness does not fail every test written before it. A real
        // Mailer::sendamail2()/sendmailtoroles() needs FROM_EMAIL, which
        // nothing here may define (global-constraints.md), and the real
        // CoreTasks needs core_tasks, a table the harness does not carry —
        // the same reason RecordingCalendar stands in for GoogleCalendar. A
        // test that cares what was sent, or that a task was really closed,
        // replaces either with its own.
        if (property_exists($this->spaces, 'mailer_override')) {
            $this->spaces->mailer_override = static fn (string $kind, array $to, string $subject, string $html): bool => true;
        }
        if (property_exists($this->spaces, 'tasks_override') && class_exists(NoOpTasks::class)) {
            $this->spaces->tasks_override = new NoOpTasks();
        }
    }

    protected function tearDownSpaces(): void
    {
        // Fix round 2, finding N5: a test that did NOT set
        // expects_db_errors = true must leave no genuine DB error behind —
        // this used to be unset() unconditionally, which hid a real SQL
        // failure in any test that was not specifically about provoking
        // one. A test that deliberately provokes a genuine DB failure (Fix
        // round 1's C1 tests, and others since) sets the flag itself,
        // before this runs.
        if (!$this->expects_db_errors) {
            $errors = $this->db->error_array ?? null;
            self::assertEmpty($errors, 'unexpected DB error(s) this test never set expects_db_errors for: ' . json_encode($errors));
        }

        // Core's real __destruct() logs a populated error_array (a
        // core_logger write this harness's database has no business
        // receiving) and unsets it the same way — left set, the
        // constructorless $this->core's own __destruct() does this anyway,
        // but after $_SESSION has already been restored below on a LATER
        // test, which is where "Undefined array key db_hits" (DB::query()
        // incrementing a key tearDownSpaces() just cleared) was coming from.
        unset($this->db->error_array);

        $_SESSION = $this->saved_session ?? [];
        $this->saved_session = null;

        Settings::forget();
        Switchover::forget();
        Switchover::$live_override = null;
        $this->forgetModuleSwitches();

        if (isset($this->scratch) && is_dir($this->scratch)) {
            self::removeScratch($this->scratch);
        }
    }

    /** Switches who is acting, mid-test, without rebuilding everything. */
    protected function actAs(int $user_id, array $roles): void
    {
        $_SESSION['user_roles'] = $roles;
        $_SESSION['user']       = ['user_id' => $user_id];
        $this->core->session    = &$_SESSION;
        $this->spaces->session  = $_SESSION;

        // Spaces::access() caches its Access per instance (built once from
        // the session it saw first); a mid-test role switch must be seen by
        // every access()-gated handler on $this->spaces, not only
        // spaces_access()'s own fresh one.
        if (property_exists($this->spaces, 'access_cached')) {
            $prop = new ReflectionProperty(\estuaries_modules\Spaces\Spaces::class, 'access_cached');
            $prop->setAccessible(true);
            $prop->setValue($this->spaces, null);
        }
    }

    /** Grants a role: a `user_roles_lu` row (unique on user_id + user_roles_id, as core 2.70.2 made it). */
    protected function grant(int $user_id, int $role_id): void
    {
        $this->db->insert(
            'INSERT INTO user_roles_lu (user_id, user_roles_id) VALUES (:user, :role)',
            ['user' => $user_id, 'role' => $role_id]
        );
    }

    /**
     * A pending room booking, for the approvals tests: a room (made unless
     * one is handed in) and a live 'pending' row on it, overnight by
     * default. Returns the new spaces_bookings_id.
     */
    protected function pendingBooking(?array $room = null, array $extra = []): int
    {
        $room = $room ?? $this->room('Board Room', ['approval' => 'overnight']);
        $day  = $this->workday(7);
        $next = date('Y-m-d', strtotime("$day +1 day"));

        $row = array_merge([
            'spaces_id'         => (int) $room['spaces_id'],
            'submitter_user_id' => 28,
            'user_id'           => 28,
            'users_external_id' => null,
            'starts_at'         => "$day 17:00:00",
            'ends_at'           => "$next 09:00:00",
            'reason'            => '',
            'status'            => 'pending',
            'slot_key'          => null,
            'google_event_id'   => null,
        ], $extra);

        $columns = array_keys($row);

        return (int) $this->db->insert(
            'INSERT INTO spaces_bookings (' . implode(', ', $columns) . ') VALUES ('
                . implode(', ', array_map(static fn(string $c): string => ':' . $c, $columns)) . ')',
            $row,
            true
        );
    }

    /**
     * A room booking with its own date/time and status — pendingBooking()'s
     * fixed overnight/pending shape is not enough for a test that needs a
     * booked, denied or canceled one, or one on an ordinary day. Returns the
     * new spaces_bookings_id.
     */
    protected function roomBooking(array $room, string $starts_at, string $ends_at, array $extra = []): int
    {
        $row = array_merge([
            'spaces_id'         => (int) $room['spaces_id'],
            'submitter_user_id' => 28,
            'user_id'           => 28,
            'users_external_id' => null,
            'starts_at'         => $starts_at,
            'ends_at'           => $ends_at,
            'reason'            => '',
            'status'            => 'booked',
            'deny_reason'       => null,
            'slot_key'          => null,
            'google_event_id'   => null,
        ], $extra);

        $columns = array_keys($row);

        return (int) $this->db->insert(
            'INSERT INTO spaces_bookings (' . implode(', ', $columns) . ') VALUES ('
                . implode(', ', array_map(static fn(string $c): string => ':' . $c, $columns)) . ')',
            $row,
            true
        );
    }

    /** A guest (users_external row), for a booking made on someone's behalf. */
    protected function guest(string $name, string $email): array
    {
        $id = (int) $this->db->insert(
            'INSERT INTO users_external (username, user_email, deleted) VALUES (:name, :email, 0)',
            ['name' => $name, 'email' => $email],
            true
        );

        return ['users_external_id' => $id, 'username' => $name, 'user_email' => $email];
    }

    /**
     * A fresh estuaries_modules\Spaces\Access over the harness's CURRENT
     * session and role ids — not Spaces::access()'s own cache, so a mid-test
     * actAs() is reflected immediately rather than returning what was built
     * before it.
     */
    protected function spaces_access(): Access
    {
        return new Access($this->spaces->session, $this->spaces->module_config['roles'] ?? []);
    }

    /**
     * A person who can be looked up by id: a row in `users` (the name —
     * NOT the email; `users` has no user_email column on the real install,
     * Fix round 1) and `user_registry` (the account, active by default,
     * and the one real place an address lives).
     */
    protected function person(int $id, string $first, string $last): void
    {
        $this->db->insert(
            'INSERT INTO users (user_id, user_first, user_last) VALUES (:id, :first, :last)',
            ['id' => $id, 'first' => $first, 'last' => $last]
        );
        $this->db->insert(
            'INSERT INTO user_registry (user_id, username, user_email, active, deleted) VALUES (:id, :username, :email, 1, 0)',
            [
                'id'       => $id,
                'username' => strtolower($first . '.' . $last),
                'email'    => strtolower($first . '.' . $last) . '@example.com',
            ]
        );
    }

    /** Inserts a desk (spaces.kind = 'desk') and returns the saved row. */
    protected function desk(string $room, string $desk, array $extra = []): array
    {
        return $this->insertSpace(array_merge([
            'kind'        => 'desk',
            'room_number' => $room,
            'desk_number' => $desk,
        ], $extra));
    }

    /** Inserts a room (spaces.kind = 'room') and returns the saved row. */
    protected function room(string $name, array $extra = []): array
    {
        return $this->insertSpace(array_merge([
            'kind' => 'room',
            'name' => $name,
        ], $extra));
    }

    /** @return array<string,mixed> */
    private function insertSpace(array $row): array
    {
        $row += [
            'name'                     => '',
            'room_number'              => null,
            'desk_number'              => null,
            'capacity'                 => null,
            'standing_desk'            => 0,
            'number_of_monitors'       => 0,
            'has_desktop_computer'     => 0,
            'can_reserve_whole_office' => 0,
            'comments'                 => null,
            'roles'                    => '',
            'approval'                 => 'never',
            'google_calendar_id'       => null,
            'plan_id'                  => 1,
            'plan_x'                   => null,
            'plan_y'                   => null,
            'plan_w'                   => null,
            'plan_h'                   => null,
            'user_id'                  => 0,
            'deleted'                  => 0,
        ];

        $columns      = array_keys($row);
        $placeholders = array_map(static fn(string $c): string => ':' . $c, $columns);

        $id = $this->db->insert(
            'INSERT INTO spaces (' . implode(', ', $columns) . ') VALUES (' . implode(', ', $placeholders) . ')',
            $row,
            true
        );

        $row['spaces_id'] = (int) $id;

        return $row;
    }

    /**
     * The $n-th Monday through Friday after today, Y-m-d, computed from
     * 'now' (root CLAUDE.md, "No test names a date") — never '@' . time(),
     * which is always UTC and can already read as tomorrow late in the
     * evening, Eastern (Tests/OffSiteHandlersTest.php's own pastWorkday()).
     */
    protected function workday(int $n): string
    {
        $date  = new \DateTimeImmutable('now');
        $date  = $date->setTime(0, 0);
        $found = 0;

        while (true) {
            $date = $date->modify('+1 day');
            if ((int) $date->format('N') <= 5) {
                $found++;
                if ($found === $n) {
                    return $date->format('Y-m-d');
                }
            }
        }
    }

    /**
     * The $n-th Monday through Friday BEFORE today, Y-m-d, computed from
     * 'now' (root CLAUDE.md, "No test names a date") — workday()'s mirror
     * image, for a report range: Reports::filters() clamps `through` to
     * today, so a range built from workday()'s future dates reads through
     * the whole thing as empty (Task 12). Never '@' . time(), which is
     * always UTC and can already read as tomorrow late in the evening,
     * Eastern.
     */
    protected function pastWorkday(int $n): string
    {
        $date  = new \DateTimeImmutable('now');
        $date  = $date->setTime(0, 0);
        $found = 0;

        while (true) {
            $date = $date->modify('-1 day');
            if ((int) $date->format('N') <= 5) {
                $found++;
                if ($found === $n) {
                    return $date->format('Y-m-d');
                }
            }
        }
    }

    /**
     * A DeskBookings over the harness's database and its RecordingCalendar,
     * with the desk calendar Spaces itself would use (desk_calendar_id():
     * the setting, else config, else '' — no calendar).
     */
    protected function deskBookings(): DeskBookings
    {
        return new DeskBookings(
            $this->core,
            $this->spaces->calendar_override,
            new Inventory($this->db),
            new Holidays($this->db),
            $this->spaces->desk_calendar_id()
        );
    }

    /**
     * A RoomBookings over the harness's database and its RecordingCalendar.
     * Each room carries its own calendar (spaces.google_calendar_id); the
     * harness's rooms have none unless a test gives one.
     */
    protected function roomBookings(): RoomBookings
    {
        return new RoomBookings($this->core, $this->spaces->calendar_override, new Inventory($this->db));
    }

    /**
     * A live desk booking for $user_id on $date, as a claim leaves it once
     * its event is attached: status 'booked', slot_key set. $extra overrides
     * any column (google_event_id, users_external_id, submitter_user_id …).
     * Returns the new spaces_bookings_id.
     */
    protected function deskBooking(array $desk, int $user_id, string $date, array $extra = []): int
    {
        [$start, $end] = DeskBookings::day_bounds($date);

        $row = array_merge([
            'spaces_id'         => (int) $desk['spaces_id'],
            'user_id'           => $user_id > 0 ? $user_id : null,
            'submitter_user_id' => $user_id,
            'users_external_id' => null,
            'starts_at'         => $start,
            'ends_at'           => $end,
            'status'            => 'booked',
            'slot_key'          => DeskBookings::slot_key((int) $desk['spaces_id'], $date),
            'google_event_id'   => 'ev-old',
        ], $extra);

        $columns = array_keys($row);

        return (int) $this->db->insert(
            'INSERT INTO spaces_bookings (' . implode(', ', $columns) . ') VALUES ('
                . implode(', ', array_map(static fn(string $c): string => ':' . $c, $columns)) . ')',
            $row,
            true
        );
    }

    /** @return list<array<string,mixed>> */
    protected function rows(string $sql, array $p = []): array
    {
        return $this->db->select($sql, $p) ?: [];
    }

    /**
     * A core_pages row for $module_id (Switchover's tests: the Desk
     * Reservations, Spaces and Checkout pages a Switch moves between).
     * Returns the new core_pages_id.
     */
    protected function page(string $url, string $module_id, string $roles = '', int $parent = 0, int $order = 0, bool $published = true): int
    {
        return (int) $this->db->insert(
            'INSERT INTO core_pages
                (core_sites_id, user_id, page_title, content, roles, page_url, parent_id, page_order, date_created, date_modified, is_published, module_id, deleted)
             VALUES
                (1, 28, :title, :content, :roles, :url, :parent, :order, :now, :now, :published, :module, 0)',
            [
                'title'     => $module_id,
                'content'   => '',
                'roles'     => $roles,
                'url'       => $url,
                'parent'    => $parent,
                'order'     => $order,
                'now'       => date('Y-m-d H:i:s'),
                'published' => $published ? 1 : 0,
                'module'    => $module_id,
            ],
            true
        );
    }

    /**
     * Every row of each table, in primary-key order (every table here
     * declares an INTEGER PRIMARY KEY AUTOINCREMENT, which SQLite's
     * implicit rowid already orders by) — Switchover's rollback tests
     * compare one of these taken before a switch()/rollback() pair against
     * one taken after.
     *
     * @param list<string> $tables
     * @return array<string, list<array<string,mixed>>>
     */
    protected function snapshot(array $tables): array
    {
        $out = [];
        foreach ($tables as $table) {
            if (!\estuaries\DB::is_identifier($table)) {
                continue;
            }
            $out[$table] = $this->db->select("SELECT * FROM {$table} ORDER BY rowid") ?: [];
        }

        return $out;
    }

    private static function removeScratch(string $dir): void
    {
        $items = scandir($dir);
        foreach (($items === false ? [] : $items) as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            if (is_dir($path)) {
                self::removeScratch($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}
