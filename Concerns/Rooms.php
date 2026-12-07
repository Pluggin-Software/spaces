<?php
declare(strict_types=0);

namespace estuaries_modules\Spaces\Concerns;

use estuaries\CoreTasks;
use estuaries\ListView;
use estuaries\Mailer;
use estuaries\Search;
use estuaries\Templater;
use estuaries\User;
use estuaries_modules\Spaces\RoomBookings;
use estuaries_modules\Spaces\Spaces;

/**
 * The Rooms screen, guests and approvals, following Checkout's own approval
 * flow (notify the approvers, a programmatic task each, the receipt/decision
 * email to the person) for tokens and wording, "vehicle or room" narrowed to
 * "room" since Spaces only has rooms.
 *
 * Part of the Spaces class, split out by topic; runs as Spaces, with all of
 * its properties and methods — db, core, session, get, post, links,
 * module_path, module_config, base_url, is_admin, access(), inventory(),
 * room_bookings(), users_external(), default_to_me(), json(), tabs_nav(),
 * booking_for_vars(), person_name(), get_admin_wrapper() — belonging to the
 * host class or a sibling trait.
 */
trait Rooms
{
    /** Sort key the approvals table may be asked for => the column it orders by. The request names a key, never a column. */
    private const APPROVAL_SORTS = ['when' => 'b.starts_at', 'room' => 's.name'];

    private const APPROVALS_TARGET = 'es_sp_approvals_table';

    /** CoreTasks is not cheap to build (CoreTasks -> CoreNotifications -> User); built once per request. */
    private ?CoreTasks $tasks_cached = null;

    /*
     * ------------------------------------------------------------- the page
     */

    /**
     * The Rooms screen: a window (date, from, to, "Ends on another day" for
     * a second date), the "Booking for" picker (shared with the desk page),
     * and the rooms for that window below it. `?space={id}` preselects a
     * room named on the floor plan — cast to int, and ignored when it is
     * not a live room.
     */
    public function rout_rooms($get = [], $post = []): string
    {
        $this->set_area_flag('rooms');

        if (!$this->access()->signed_in()) {
            return $this->login_prompt();
        }
        if (!$this->access()->may_use()) {
            return '<div class="es_sp_page"><p>Rooms are for Spaces users.</p></div>';
        }

        $today = date('Y-m-d');
        $time_from = self::next_quarter_hour();
        $time_to   = self::an_hour_after($time_from);

        $preselect = 0;
        $space = (int) ($get['space'] ?? 0);
        if ($space > 0) {
            $room = $this->inventory()->live($space);
            if ($room !== null && ($room['kind'] ?? '') === 'room') {
                $preselect = $space;
            }
        }

        $temp = [
            'links'        => $this->links,
            'is_admin'     => $this->is_admin,
            'is_approver'  => $this->access()->is_approver(),
            'date'         => $today,
            //Forms::select_drop(), as the brief asks, rather than a
            //hand-written <select> — every public Forms method is already
            //reachable, and this is the one other Spaces screens already
            //use for a dropdown (root CLAUDE.md, "Form elements are
            //extendable on purpose").
            'time_from_select' => $this->select_drop('From', 'time_from', self::time_options(), $time_from, select_id: 'es_sp_room_from'),
            'time_to_select'   => $this->select_drop('To', 'time_to', self::time_options(), $time_to, select_id: 'es_sp_room_to'),
            'preselect'    => $preselect,
        ] + $this->booking_for_vars();

        $temp['picks_html'] = $this->room_picks_html($today, $time_from, $today, $time_to);

        return $this->get_admin_wrapper([
            'tabs'    => $this->tabs_nav('rooms'),
            'content' => Templater::fill_template($this->module_path . '/assets/templates/content-rooms.twig', null, $temp),
        ]);
    }

    /**
     * The rooms for the posted window, as JSON {html}: free and bookable
     * ones with a Book button ("Needs approval" alongside when the room's
     * setting asks for it), booked ones greyed with when they free up. Any
     * signed-in person without a Spaces role gets the plain refusal; a
     * signed-out one gets the sign-in prompt — both inside {html}, since
     * this always replaces the picks panel.
     */
    public function ajax_room_picks($get = [], $post = []): string
    {
        if (!$this->access()->signed_in()) {
            return $this->json(['html' => $this->login_prompt()]);
        }
        if (!$this->access()->may_use()) {
            return $this->json(['html' => '<p class="es_sp_empty">Rooms are for Spaces users.</p>']);
        }

        return $this->json(['html' => $this->room_picks_html(
            (string) ($post['date_from'] ?? ''),
            (string) ($post['time_from'] ?? ''),
            (string) ($post['date_to'] ?? ($post['date_from'] ?? '')),
            (string) ($post['time_to'] ?? '')
        )]);
    }

    /**
     * Book a room: the window, the room, may_book(), a guest resolved
     * through UsersExternal::process() when an email is posted (as Desk
     * Reservations does), then RoomBookings::book(). Pending asks the
     * approvers; booked sends the receipt. JSON {ok, message, html}: html
     * carries the same message visibly (a status line above the picks),
     * so a screen reader hears it through the live region and a sighted
     * person sees it rather than only the picks list changing.
     */
    public function submit_room_booking($get = [], $post = []): string
    {
        if (!$this->access()->signed_in()) {
            return $this->json(['ok' => false, 'signed_out' => $this->login_prompt()]);
        }
        if (!$this->access()->may_use()) {
            return $this->json(['ok' => false, 'message' => 'Rooms are for Spaces users.']);
        }

        $window = RoomBookings::window(
            (string) ($post['date_from'] ?? ''),
            (string) ($post['time_from'] ?? ''),
            (string) ($post['date_to'] ?? ($post['date_from'] ?? '')),
            (string) ($post['time_to'] ?? '')
        );

        $picks = fn (?array $message = null) => $this->room_picks_html(
            (string) ($post['date_from'] ?? ''),
            (string) ($post['time_from'] ?? ''),
            (string) ($post['date_to'] ?? ($post['date_from'] ?? '')),
            (string) ($post['time_to'] ?? ''),
            $message
        );

        if (!$window['ok']) {
            $message = ['text' => $window['message'], 'type' => 'error'];

            return $this->json(['ok' => false, 'message' => $window['message'], 'html' => $picks($message)]);
        }

        $space_id = (int) ($post['spaces_id'] ?? 0);
        $room     = $this->inventory()->live($space_id);

        if ($room === null || ($room['kind'] ?? '') !== 'room') {
            $message = ['text' => RoomBookings::MSG_NO_ROOM, 'type' => 'error'];

            return $this->json(['ok' => false, 'message' => RoomBookings::MSG_NO_ROOM, 'html' => $picks($message)]);
        }

        if (!$this->access()->may_book($room)) {
            $text = "That room isn't one you can book.";

            return $this->json(['ok' => false, 'message' => $text, 'html' => $picks(['text' => $text, 'type' => 'error'])]);
        }

        $post = $this->default_to_me($post);

        $me = $this->access()->me();
        $who = ['user_id' => null, 'users_external_id' => null];
        $for_name = '';
        $is_guest = false;
        $guest_email = trim((string) ($post['user_other_email'] ?? ''));
        if ($guest_email !== '') {
            $ext = $this->users_external()->process((string) ($post['user_other_name'] ?? ''), $guest_email);
            $who['users_external_id'] = (int) ($ext['users_external_id'] ?? 0) ?: null;
            $for_name = (string) ($ext['username'] ?? '');
            $is_guest = true;
        } else {
            $who['user_id'] = (int) ($post['user_id'] ?? 0) ?: null;
            if ($who['user_id'] !== null && $who['user_id'] !== $me) {
                $for_name = $this->person_name($who['user_id']);
            }
        }
        //Booking for themselves: no guest, and either nobody picked (user_id
        //null, default_to_me() already made that $me) or they picked themselves.
        $is_self = !$is_guest && ($who['user_id'] === null || $who['user_id'] === $me);

        $reason = trim((string) ($post['reason'] ?? ''));
        $result = $this->room_bookings()->book($room, $who, $me, $window['from'], $window['to'], $reason);

        if (!$result['ok']) {
            return $this->json(['ok' => false, 'message' => $result['message'], 'html' => $picks(['text' => $result['message'], 'type' => 'error'])]);
        }

        //Who actually gets the email, named plainly when it is not the
        //person booking (the mail goes to the booking's own person, never
        //to the submitter): the name in the first sentence, "they"/"them"
        //after — so a missing name (an odd guest row with no username)
        //never opens a sentence with a lowercase pronoun.
        $for_phrase = $for_name !== '' ? $for_name : ($is_guest ? 'the guest' : 'the person you picked');

        if (($result['status'] ?? '') === 'pending') {
            $this->request_approval((int) $result['id']);
            $why = (string) ($room['approval'] ?? 'never') === 'always' ? 'this room needs approval' : 'it runs overnight';
            $message = $is_self
                ? "Booked, and waiting for approval: {$why}. You will get an email when an approver has looked at it."
                : "Booked for {$for_phrase}, and waiting for approval: {$why}. They will get an email when an approver has looked at it — not you.";
        } else {
            $this->send_notice((int) $result['id'], null);
            $message = $is_self
                ? "Booked. It is in the room's calendar, and a confirmation is on its way to you."
                : "Booked for {$for_phrase}. It is in the room's calendar, and the confirmation is on its way to them — not you.";
        }

        return $this->json(['ok' => true, 'message' => $message, 'html' => $picks(['text' => $message, 'type' => ($result['status'] ?? '') === 'pending' ? 'info' : 'success'])]);
    }

    /**
     * Cancel a booking of either kind by spaces_bookings_id: the person it
     * is for, its submitter, or an admin. A desk goes through
     * DeskBookings::cancel(), a room through RoomBookings::cancel() — the
     * strict, person-facing one.
     */
    public function cancel_booking($get = [], $post = []): string
    {
        if (!$this->access()->signed_in()) {
            return $this->json(['ok' => false, 'signed_out' => $this->login_prompt()]);
        }

        $id = (int) ($post['spaces_bookings_id'] ?? 0);

        $row = $this->db->select(
            'SELECT b.spaces_bookings_id, b.user_id, b.submitter_user_id, b.status, s.kind
               FROM spaces_bookings b
               JOIN spaces s ON s.spaces_id = b.spaces_id
              WHERE b.spaces_bookings_id = :id',
            ['id' => $id],
            true
        );

        if (empty($row['spaces_bookings_id'])) {
            return $this->json(['ok' => false, 'message' => 'That booking could not be found.']);
        }

        //Access::may_cancel() (Minor 5, final review): the booking's own
        //person, its submitter, or an admin -- access()->is_admin(), not
        //the constructor's cached $this->is_admin (Concerns\Plan's own
        //rule), since a handler cannot depend on who the session said the
        //constructor was.
        if (!$this->access()->may_cancel((int) ($row['user_id'] ?? 0), (int) ($row['submitter_user_id'] ?? 0))) {
            return $this->json(['ok' => false, 'message' => 'You may not cancel that booking.']);
        }

        $is_room    = ($row['kind'] ?? '') === 'room';
        $was_pending = $is_room && ($row['status'] ?? '') === 'pending';

        $ok = $is_room
            ? $this->room_bookings()->cancel($id)
            : $this->desk_bookings()->cancel($id);

        //The booking it would have approved is gone, so withdraw every
        //approver's copy — including the one who would still be deciding
        //it (no "except" user), unlike close_approval_task()'s own, which
        //leaves the deciding approver's own task to be marked done.
        if ($ok && $was_pending) {
            $this->tasks()->delete_programmatic_tasks_by_token($this->tasks()->create_task_token('approve', $id, 'approver'));
        }

        return $this->json([
            'ok'      => $ok,
            'message' => $ok ? 'Booking canceled.' : 'The calendar did not respond, so nothing was changed. Try again in a minute.',
        ]);
    }

    /*
     * -------------------------------------------------------------- approvals
     */

    /**
     * The Approvals screen: who is pending, and the Approve/Deny controls.
     * Approvers (named role, or an admin) only.
     */
    public function rout_approvals($get = [], $post = []): string
    {
        $this->set_area_flag('approvals');

        if (!$this->access()->signed_in()) {
            return $this->login_prompt();
        }
        if (!$this->access()->is_approver()) {
            return '<div class="es_sp_page"><p>Approving room bookings is for Spaces approvers.</p></div>';
        }

        $list = $this->approvals_list();

        return $this->get_admin_wrapper([
            'content' => Templater::fill_template($this->module_path . '/assets/templates/content-approvals.twig', null, [
                'links'      => $this->links,
                'search_box' => $list->search_box(ListView::query($get), 'Search pending bookings…', [], 'Search pending bookings'),
                'target_id'  => $list->target(),
                'table_html' => $this->approvals_table($get),
            ]),
        ]);
    }

    /** The approvals table alone, for the live search/sort/pager (ListView). Its own role check: PostRouter skips rout_approvals(). */
    public function ajax_approvals_table($get = [], $post = []): string
    {
        if (!$this->access()->is_approver()) {
            return $this->access()->signed_in() ? '<p>Approving room bookings is for Spaces approvers.</p>' : $this->login_prompt();
        }

        return $this->approvals_table($post);
    }

    /**
     * Every pending room booking, searched, sorted and paged in SQL
     * (ListView; root CLAUDE.md, "Any list of rows gets live search,
     * sortable headers and a pager"). Built once, used by the page, the
     * ajax refresh, and Approve/Deny's own answer.
     */
    public function approvals_table(array $src, ?array $message = null): string
    {
        $list = $this->approvals_list();
        [$where, $bind] = $this->approvals_where($src);

        $from = 'spaces_bookings b
                   JOIN spaces s ON s.spaces_id = b.spaces_id
                   LEFT JOIN users u ON u.user_id = b.user_id
                   LEFT JOIN users_external ue ON ue.users_external_id = b.users_external_id';

        $count = $this->db->select("SELECT COUNT(*) AS n FROM {$from} {$where}", $bind, true);
        $state = $list->state($src, (int) ($count['n'] ?? 0));

        $column    = self::APPROVAL_SORTS[$state['sort']] ?? self::APPROVAL_SORTS['when'];
        $direction = $state['dir'] === 'asc' ? 'ASC' : 'DESC';

        $rows = $this->db->select(
            "SELECT b.spaces_bookings_id, b.spaces_id, b.user_id, b.users_external_id, b.submitter_user_id,
                    b.starts_at, b.ends_at, b.reason, s.name AS room_name,
                    u.user_first, u.user_last, ue.username
               FROM {$from} {$where}
           ORDER BY {$column} {$direction}, b.spaces_bookings_id {$direction}
              LIMIT " . (int) $state['limit'] . ' OFFSET ' . (int) $state['offset'],
            $bind
        ) ?: [];

        $rows = array_map(fn (array $r): array => $this->decorate_pending_row($r), $rows);

        return Templater::fill_template($this->module_path . '/assets/templates/approvals-table.twig', null, [
            'rows'         => $rows,
            'list'         => $list->controls($state),
            'target'       => $list->target(),
            'targetdiv'    => $list->targetdiv(),
            'useclass'     => Spaces::class,
            'url'          => $this->base_url,
            'message'      => $message['text'] ?? null,
            'message_type' => $message['type'] ?? null,
        ]);
    }

    private function approvals_list(): ListView
    {
        return new ListView(
            Spaces::class,
            'ajax_approvals_table',
            self::APPROVALS_TARGET,
            ['when' => 'When', 'room' => 'Room'],
            'when',
            'asc',
            50,
            'bookings waiting for approval'
        );
    }

    /** @return array{0:string,1:array} */
    private function approvals_where(array $src): array
    {
        $where = ["b.status = 'pending'", 'b.deleted = 0', "s.kind = 'room'"];
        $bind  = [];

        [$clause, $clause_bind] = Search::where(ListView::query($src), ['s.name', 'u.user_first', 'u.user_last', 'ue.username']);
        if ($clause !== '') {
            $where[] = $clause;
            $bind   += $clause_bind;
        }

        return ['WHERE ' . implode(' AND ', $where), $bind];
    }

    /** One pending row, decorated for the template: for_label, when, clashes, booked_by. */
    private function decorate_pending_row(array $row): array
    {
        $row['room']      = (string) ($row['room_name'] ?? '');
        $row['when']      = $this->when_text((string) $row['starts_at'], (string) $row['ends_at']);
        //" (guest)" after a guest's name, as the desk grid marks one (week_table()).
        $row['for_label'] = !empty($row['users_external_id'])
            ? (trim((string) ($row['username'] ?? '')) ?: 'Someone') . ' (guest)'
            : (trim(($row['user_first'] ?? '') . ' ' . ($row['user_last'] ?? '')) ?: 'Someone');

        $submitter = (int) ($row['submitter_user_id'] ?? 0);
        $for_user  = (int) ($row['user_id'] ?? 0);
        $row['booked_by'] = ($submitter > 0 && $submitter !== $for_user)
            ? $this->person_name($submitter)
            : '';

        $row['clashes'] = count($this->room_bookings()->busy(
            [(int) $row['spaces_id']],
            (string) $row['starts_at'],
            (string) $row['ends_at'],
            (int) $row['spaces_bookings_id']
        ));

        return $row;
    }

    /**
     * Approve a pending booking: the approver's own role, then
     * RoomBookings::approve(), the receipt to the person, and the
     * approver's own task closed. Answers the refreshed table either way
     * (a lost race — another live booking landed over it — leaves the row
     * pending and the table unchanged).
     */
    public function approval_approve($get = [], $post = []): string
    {
        if (!$this->access()->is_approver()) {
            return $this->access()->signed_in() ? '<p>Approving room bookings is for Spaces approvers.</p>' : $this->login_prompt();
        }

        $id = (int) ($post['spaces_bookings_id'] ?? 0);
        $message = null;

        if ($this->room_bookings()->approve($id, $this->access()->me())) {
            $this->send_notice($id, true);
            $this->close_approval_task($id, 'Approved');
        } else {
            $message = ['text' => $this->approve_failure_reason($id), 'type' => 'error'];
        }

        return $this->approvals_table($post, $message);
    }

    /**
     * Why RoomBookings::approve() just said no: the row is no longer
     * pending (already decided, or deleted), or — the case worth a clear
     * notice (Fix round 1, finding 8) — another live booking has since
     * taken some of that time, which approving would have double-booked.
     */
    private function approve_failure_reason(int $id): string
    {
        $row = $this->room_bookings()->get($id);

        if ($row === null || ($row['status'] ?? '') !== 'pending' || (int) ($row['deleted'] ?? 0) !== 0) {
            return 'That booking is no longer waiting for approval.';
        }

        $clashes = count($this->room_bookings()->busy(
            [(int) $row['spaces_id']],
            (string) $row['starts_at'],
            (string) $row['ends_at'],
            $id
        ));

        return $clashes > 0
            ? 'Could not approve: another booking has since taken some of that time. Deny this one, or resolve the clash first.'
            : 'Could not approve just now. Try again in a minute.';
    }

    /** Deny a pending booking: the reason is stored, the person is emailed it, and the approver's own task is closed. */
    public function approval_deny($get = [], $post = []): string
    {
        if (!$this->access()->is_approver()) {
            return $this->access()->signed_in() ? '<p>Approving room bookings is for Spaces approvers.</p>' : $this->login_prompt();
        }

        $id     = (int) ($post['spaces_bookings_id'] ?? 0);
        $reason = trim((string) ($post['deny_reason'] ?? ''));

        if ($this->room_bookings()->deny($id, $this->access()->me(), $reason)) {
            $this->send_notice($id, false);
            $this->close_approval_task($id, 'Denied');
        }

        return $this->approvals_table($post);
    }

    /**
     * A pending booking needs an approver: the first non-empty tier of
     * approval_audience() is both emailed (send_to_roles()) and given a
     * programmatic task each — Checkout's create_approval_tasks(),
     * adapted. Nothing is sent when nobody at all holds any of the three
     * roles (approval_audience()'s own last resort).
     */
    protected function request_approval(int $id): void
    {
        $row = $this->room_bookings()->get($id);
        if ($row === null) {
            return;
        }

        $audience = $this->approval_audience();
        if ($audience['role_ids'] === []) {
            return;
        }

        $room = (string) ($row['name'] ?? '');
        $when = $this->when_text((string) $row['starts_at'], (string) $row['ends_at']);
        $for  = $this->person_name(
            !empty($row['users_external_id']) ? null : ((int) ($row['user_id'] ?? 0) ?: null),
            !empty($row['users_external_id']) ? (int) $row['users_external_id'] : null
        );

        $link = $this->core->full_base_web_url . ($this->links['approvals'] ?? '');

        $html = Templater::fill_template($this->module_path . '/assets/templates/email-approver.twig', null, [
            'title'    => $room,
            'when'     => $when,
            'for_name' => $for,
            'reason'   => trim((string) ($row['reason'] ?? '')),
            'link'     => $link,
        ]);

        $this->send_to_roles($audience['role_ids'], "Needs approval: {$room}, {$when}", $html);

        $submitter = (int) ($row['submitter_user_id'] ?? 0);

        foreach ($audience['holders'] as $approver) {
            $approver_id = (int) ($approver['user_id'] ?? 0);
            if ($approver_id <= 0) {
                continue;
            }

            $this->tasks()->add_task_programatical(
                $this->tasks()->create_task_token('approve', $id, 'approver'),
                $submitter,
                $approver_id,
                'Approve a room booking',
                'Approve or deny the room booking request.',
                Spaces::APPLICATION_ID,
                $link
            );
        }
    }

    /**
     * Who answers a pending booking: [Spaces] Approver holders, or — when
     * nobody holds that — [Spaces] Admin holders, or — when nobody holds
     * either — core role 2 (Admin). The first tier with anybody in it
     * wins, for both the task and the email, so a request always reaches
     * at least one person rather than nobody at all (Fix round 1, finding 3).
     *
     * @return array{role_ids: list<int>, holders: list<array<string,mixed>>}
     */
    private function approval_audience(): array
    {
        $approver_role_id = (int) ($this->module_config['roles'][Spaces::ROLE_APPROVER] ?? 0);
        $admin_role_id    = (int) ($this->module_config['roles'][Spaces::ROLE_ADMIN] ?? 0);

        $usr = new User($this->core, $this->get, $this->post, $this->session);

        foreach ([$approver_role_id, $admin_role_id, 2] as $role_id) {
            if ($role_id <= 0) {
                continue;
            }

            $holders = $usr->get_users_by_roles([$role_id]);
            if ($holders !== []) {
                return ['role_ids' => [$role_id], 'holders' => $holders];
            }
        }

        return ['role_ids' => [], 'holders' => []];
    }

    /**
     * Close the approver's own "Approve a room booking" task after an
     * approve or a deny (Checkout's close_approval_task(), adapted): every
     * other approver's copy is deleted, this one marked done, and the core
     * task 'done' hook fired for the deciding approver only — their own
     * act, never the whole approver group's.
     */
    protected function close_approval_task(int $id, string $verb): void
    {
        $approver = (int) ($this->session['user']['user_id'] ?? 0);
        $token    = $this->tasks()->create_task_token('approve', $id, 'approver');

        if (!$this->tasks()->delete_programmatic_tasks_by_token($token, $approver)) {
            return;
        }

        $task = $this->tasks()->get_programmatic_task($token, $approver);

        if ($this->tasks()->mark_programmatic_task_as_done($token, $approver)
            && is_array($task) && (int) ($task['status'] ?? 0) !== 2) {
            $this->tasks()->fire_task_done_hook((int) $task['core_tasks_id'], $approver, $this->approval_summary($id, $verb));
        }
    }

    /**
     * "Approved Board Room for Jane Doe, Wed Nov 18, 5pm – Thu Nov 19, 9am,
     * 2026": the decision, the room, who it is for and when (Checkout's
     * approval_summary(), adapted). Null when the booking cannot be read.
     */
    protected function approval_summary(int $id, string $verb): ?string
    {
        $row = $this->room_bookings()->get($id);
        if ($row === null) {
            return null;
        }

        $for = $this->person_name(
            !empty($row['users_external_id']) ? null : ((int) ($row['user_id'] ?? 0) ?: null),
            !empty($row['users_external_id']) ? (int) $row['users_external_id'] : null
        );
        $for = $for === 'someone' ? '' : $for;

        $when = $this->when_text((string) $row['starts_at'], (string) $row['ends_at']);

        return $verb . ' ' . (string) ($row['name'] ?? '')
            . ($for !== '' ? " for {$for}" : '')
            . ($when !== '' ? ', ' . $when : '');
    }

    /**
     * The receipt (a fresh booking) or the decision (approved/denied), to
     * the person it is for — a guest's email for a guest booking. Checkout's
     * send_notice(), adapted: $approved is null for a plain booking that
     * never needed approval, true/false for a decision.
     */
    protected function send_notice(int $id, ?bool $approved): bool
    {
        $row = $this->room_bookings()->get($id);
        if ($row === null) {
            return false;
        }

        $is_guest = !empty($row['users_external_id']);
        $to_email = '';
        if ($is_guest) {
            $guest = $this->db->select(
                'SELECT user_email FROM users_external WHERE users_external_id = :id',
                ['id' => (int) $row['users_external_id']],
                true
            );
            $to_email = trim((string) ($guest['user_email'] ?? ''));
        } elseif (!empty($row['user_id'])) {
            //Email lives on user_registry, never on `users` (root CLAUDE.md,
            //"user_registry has no names" — the matching rule the other
            //way: users has no address book columns). estuaries\Checkout's
            //own request_authorization() reads it the same way, through
            //User::get_user_email().
            $user = $this->db->select('SELECT user_email FROM user_registry WHERE user_id = :id', ['id' => (int) $row['user_id']], true);
            $to_email = trim((string) ($user['user_email'] ?? ''));
        }

        if ($to_email === '') {
            return false;
        }

        $template = $approved === null ? 'booked' : ($approved ? 'approved' : 'denied');
        $room     = (string) ($row['name'] ?? '');
        $when     = $this->when_text((string) $row['starts_at'], (string) $row['ends_at']);
        $for      = $this->person_name(
            $is_guest ? null : ((int) ($row['user_id'] ?? 0) ?: null),
            $is_guest ? (int) $row['users_external_id'] : null
        );

        $body = Templater::fill_template($this->module_path . '/assets/templates/email-receipt.twig', null, [
            'template'    => $template,
            'title'       => $room,
            'when'        => $when,
            'for_name'    => $for,
            'is_guest'    => $is_guest,
            'reason'      => trim((string) ($row['reason'] ?? '')),
            'deny_reason' => trim((string) ($row['deny_reason'] ?? '')),
            'home'        => $this->core->full_base_web_url . ($this->links['mine'] ?? $this->links['index'] ?? ''),
            'link'        => $this->core->full_base_web_url . ($this->links['rooms'] ?? ''),
        ]);

        $subject = match ($template) {
            'denied'   => "Not approved: {$room}, {$when}",
            'approved' => "Approved: {$room}, {$when}",
            default    => "Booked: {$room}, {$when}",
        };

        return $this->send_mail($to_email, $subject, $body);
    }

    /** send_to_roles()/send_mail() use mailer_override when set, else the real Mailer. */
    protected function send_to_roles(array $role_ids, string $subject, string $html): bool
    {
        if ($this->mailer_override !== null) {
            return ($this->mailer_override)('roles', $role_ids, $subject, $html);
        }

        return Mailer::sendmailtoroles($this->core, $role_ids, $subject, $html);
    }

    protected function send_mail(string $to, string $subject, string $html): bool
    {
        if ($this->mailer_override !== null) {
            return ($this->mailer_override)('direct', [$to], $subject, $html);
        }

        return Mailer::sendamail2($to, $subject, $html);
    }

    /**
     * CoreTasks over this request, token-prefixed 'es_spaces'; tasks_override
     * when set (never a real one in a test). Cached: building one builds a
     * CoreNotifications and a User underneath it, not worth doing twice in
     * one request (close_approval_task() alone calls tasks() four times).
     */
    protected function tasks(): CoreTasks
    {
        if ($this->tasks_override !== null) {
            return $this->tasks_override;
        }

        if ($this->tasks_cached !== null) {
            return $this->tasks_cached;
        }

        $tasks = new CoreTasks($this->core, $this->get, $this->post, $this->session, Spaces::APPLICATION_ID);
        $tasks->set_tokenprefix((string) ($this->module_config['module_machine_name'] ?? 'es_spaces'));

        return $this->tasks_cached = $tasks;
    }

    /*
     * ------------------------------------------------------------- building blocks
     */

    /**
     * Every room this person may book, for the posted window: free and
     * bookable with a Book button ("Needs approval" when the room's
     * setting asks for it), booked and greyed with when it frees up, and
     * that day's bookings as text underneath either way. $message, when
     * given, is shown as a visible status line above the list (Fix round 1,
     * finding 4) — the live region (rooms.js's announce()) still speaks
     * the same text for a screen reader, but a sighted person was
     * otherwise left reading nothing but a list that changed.
     */
    private function room_picks_html(string $date_from, string $time_from, string $date_to, string $time_to, ?array $message = null): string
    {
        $window = RoomBookings::window($date_from, $time_from, $date_to, $time_to);

        if (!$window['ok']) {
            return Templater::fill_template($this->module_path . '/assets/templates/rooms-picks.twig', null, [
                'readable'     => false,
                'rooms'        => [],
                'message'      => $message['text'] ?? null,
                'message_type' => $message['type'] ?? null,
            ]);
        }

        $rooms = array_values(array_filter($this->inventory()->all('room'), fn (array $r): bool => $this->access()->may_book($r)));
        $ids   = array_map(static fn (array $r): int => (int) $r['spaces_id'], $rooms);

        $bookings = $this->room_bookings();
        $busy_map = [];
        foreach (($ids ? $bookings->busy($ids, $window['from'], $window['to']) : []) as $b) {
            $busy_map[(int) $b['spaces_id']][] = $b;
        }
        $day_map = $ids ? $bookings->day($ids, $date_from) : [];

        $out = [];
        foreach ($rooms as $room) {
            $id   = (int) $room['spaces_id'];
            $busy = $busy_map[$id] ?? [];
            $free = $busy === [];

            $until = null;
            foreach ($busy as $b) {
                $end = \DateTime::createFromFormat('Y-m-d H:i:s', (string) ($b['ends_at'] ?? ''));
                if ($end !== false && ($until === null || $end > $until)) {
                    $until = $end;
                }
            }

            $out[] = [
                'spaces_id'      => $id,
                'name'           => (string) ($room['name'] ?? ''),
                'free'           => $free,
                'needs_approval' => RoomBookings::needs_approval((string) ($room['approval'] ?? 'never'), $window['from'], $window['to']),
                'busy_until'     => $until !== null ? ('Booked until ' . $until->format('D M j') . ', ' . self::short_time($until)) : '',
                'day_lines'      => array_map(fn (array $b): string => $this->room_day_line($b), $day_map[$id] ?? []),
            ];
        }

        return Templater::fill_template($this->module_path . '/assets/templates/rooms-picks.twig', null, [
            'readable'     => true,
            'rooms'        => $out,
            'message'      => $message['text'] ?? null,
            'message_type' => $message['type'] ?? null,
        ]);
    }

    /** "9:00am–10:30am Jane Doe (pending approval)": one of a room's bookings that day, as plain text. */
    private function room_day_line(array $b): string
    {
        $from = \DateTime::createFromFormat('Y-m-d H:i:s', (string) ($b['starts_at'] ?? ''));
        $to   = \DateTime::createFromFormat('Y-m-d H:i:s', (string) ($b['ends_at'] ?? ''));
        $time = ($from !== false ? self::short_time($from) : '') . '–' . ($to !== false ? self::short_time($to) : '');

        $is_guest = !empty($b['users_external_id']);
        $who = $this->person_name(
            $is_guest ? null : ((int) ($b['user_id'] ?? 0) ?: null),
            $is_guest ? (int) $b['users_external_id'] : null
        );
        //" (guest)" after the name, as the desk grid marks one (week_table()).
        if ($is_guest) {
            $who .= ' (guest)';
        }

        $pending = (($b['status'] ?? '') === 'pending') ? ' (pending approval)' : '';

        return trim($time . ' ' . $who) . $pending;
    }

    /** The next quarter hour from now, clamped to the 07:00–20:00 range the select_drop offers. */
    private static function next_quarter_hour(): string
    {
        $now     = new \DateTime('now');
        $minute  = (int) $now->format('i');
        $forward = (RoomBookings::STEP_MINUTES - ($minute % RoomBookings::STEP_MINUTES)) % RoomBookings::STEP_MINUTES;
        if ($forward > 0) {
            $now->modify("+{$forward} minutes");
        }
        $now->setTime((int) $now->format('H'), (int) $now->format('i'), 0);

        $t = $now->format('H:i');

        return max('07:00', min('19:00', $t));
    }

    /** An hour after $time, clamped so it never leaves the select_drop's own range. */
    private static function an_hour_after(string $time): string
    {
        $after = (\DateTime::createFromFormat('H:i', $time))->modify('+1 hour')->format('H:i');

        return min('20:00', $after);
    }

    /** @return array<string,string> "07:00" => "7:00 AM", … every quarter hour from 07:00 to 20:00. */
    private static function time_options(): array
    {
        $options = [];
        $t = \DateTime::createFromFormat('H:i', '07:00');
        $end = \DateTime::createFromFormat('H:i', '20:00');

        while ($t <= $end) {
            $options[$t->format('H:i')] = $t->format('g:i A');
            $t->modify('+' . RoomBookings::STEP_MINUTES . ' minutes');
        }

        return $options;
    }

    /** "Thu Nov 20, 2026 · 5pm–9am" for a window across days, "… 5pm – … 9am, 2026" (Checkout's when_text(), adapted). */
    private function when_text(string $from, string $to): string
    {
        $f = \DateTime::createFromFormat('Y-m-d H:i:s', $from);
        $t = \DateTime::createFromFormat('Y-m-d H:i:s', $to);

        if ($f === false || $t === false) {
            return '';
        }

        if ($f->format('Y-m-d') === $t->format('Y-m-d')) {
            return $f->format('D M j, Y') . ' · ' . self::short_time($f) . '–' . self::short_time($t);
        }

        $same_year = $f->format('Y') === $t->format('Y');

        return $f->format($same_year ? 'D M j' : 'D M j, Y') . ', ' . self::short_time($f)
            . ' – ' . $t->format('D M j') . ', ' . self::short_time($t) . ', ' . $t->format('Y');
    }

    /** "9am", "12:30pm". */
    private static function short_time(\DateTime $t): string
    {
        return $t->format((int) $t->format('i') === 0 ? 'ga' : 'g:ia');
    }
}
