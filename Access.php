<?php
declare(strict_types=0);

namespace estuaries_modules\Spaces;

use estuaries\Authentication;

/**
 * Who is signed in, who is an admin, approver or user, and whether that
 * person may book a given space. Built once per request from the session
 * and the module's resolved role ids (Spaces::access()), never built with a
 * fresh session read of its own (root CLAUDE.md, "Roles and identity": a
 * module role is looked up by name — the name is already resolved to an id
 * by the time this is constructed, so here it is just an array lookup).
 */
final class Access
{
    private array $session;

    /** @var array<string,int> '[Spaces] Admin' => id, … */
    private array $role_ids;

    /** @param array<string,int> $role_ids '[Spaces] Admin' => id, … */
    public function __construct(array $session, array $role_ids)
    {
        $this->session  = $session;
        $this->role_ids = $role_ids;
    }

    /** The session's user_id, or 0 when nobody is signed in. */
    public function me(): int
    {
        return (int) ($this->session['user']['user_id'] ?? 0);
    }

    /** @return list<int> the session's user_roles, as ints */
    public function roles(): array
    {
        return array_map('intval', (array) ($this->session['user_roles'] ?? []));
    }

    /** A real account (me() > 0) holding at least the Authenticated User role. */
    public function signed_in(): bool
    {
        return $this->me() > 0 && Authentication::is_allowed($this->roles(), [3]);
    }

    public function is_admin(): bool
    {
        return Authentication::is_allowed($this->roles(), [1, 2, $this->role_id(Spaces::ROLE_ADMIN)]);
    }

    public function is_approver(): bool
    {
        return Authentication::is_allowed($this->roles(), [
            1, 2, $this->role_id(Spaces::ROLE_ADMIN), $this->role_id(Spaces::ROLE_APPROVER),
        ]);
    }

    /** Signed in AND holding at least one of Spaces' own roles (or Admin/Super User). */
    public function may_use(): bool
    {
        return $this->signed_in() && Authentication::is_allowed($this->roles(), [
            1, 2, $this->role_id(Spaces::ROLE_ADMIN), $this->role_id(Spaces::ROLE_APPROVER), $this->role_id(Spaces::ROLE_USER),
        ]);
    }

    /**
     * May this person book $space? Usable (may_use()) and, if the space is
     * limited to a role (space.roles, a comma list), holding one of them —
     * or an admin regardless, since an admin can manage every space.
     */
    public function may_book(array $space): bool
    {
        if (!$this->may_use()) {
            return false;
        }

        $roles = trim((string) ($space['roles'] ?? ''));
        if ($roles === '') {
            return true;
        }

        return Authentication::visible_to($this->roles(), explode(',', $roles)) || $this->is_admin();
    }

    /**
     * May this person cancel a booking that belongs to $user_id (its own
     * person) or was submitted by $submitter_user_id (how a guest's
     * booking is owned -- a guest has no account to sign in and cancel
     * their own with)? An admin may cancel anyone's. Minor 5, final
     * review (Kevin, 2026-12-07, "Own bookings only" -- the rule
     * cancel_booking() already followed for the generic cancel path, and
     * add_desk_booking()'s give-up click now follows too, replacing Desk
     * Reservations' 2026-10-16 "anyone signed in may cancel for a
     * colleague" decision).
     */
    public function may_cancel(?int $user_id, ?int $submitter_user_id = null): bool
    {
        if ($this->is_admin()) {
            return true;
        }

        $me = $this->me();

        return ($user_id !== null && $user_id > 0 && $user_id === $me)
            || ($submitter_user_id !== null && $submitter_user_id > 0 && $submitter_user_id === $me);
    }

    /** The resolved id for a role name, or 0 when it is not in $role_ids (is_allowed() then simply ignores it). */
    private function role_id(string $role_name): int
    {
        return (int) ($this->role_ids[$role_name] ?? 0);
    }
}
