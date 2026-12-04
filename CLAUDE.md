# Spaces module

Notes for working on `web/modules-added/Spaces`, its own git repository
(main branch; `Pluggin-Software/spaces` once Kevin creates and pushes it),
built up task by task and staying switched **off** on every developer
machine until its own checkpoint says otherwise — see
`global-constraints.md` in `.superpowers/sdd/2026-12-03-spaces/`.

## What Spaces is

Desks and rooms in one module, on one floor plan: booking a desk for the
day, booking a conference room for a window of time, off-site days,
holidays, approvals and reports, with guests bookable the same way as
staff. It replaces **Desk Reservations** (desks, off-site, holidays, the
floor plan, reports) and **Checkout's rooms** (room booking, overnight
approval; Checkout keeps vehicles). Both stay installed and working while
Spaces is built; nothing moves until Switchover.

## The tables, and `slot_key`

Five tables (`config.php`'s `db_tables`, each with its own
`assets/install/{table}.sql`): **`spaces`** (every desk and room, one row
each, `kind` telling them apart — `VARCHAR`, not an `ENUM`, so a later kind
needs no `ALTER`); **`spaces_bookings`** (a desk day OR a room window — the
two share one table); **`spaces_offsite`**; **`spaces_holidays`**;
**`spaces_import_map`** (Task 14's importer records every row it touches
here, so Switchover (Task 15) can roll it back exactly).

`spaces_bookings.slot_key` is what makes a desk claim first-come: it is set
to `"{spaces_id}:{Y-m-d}"` ONLY on a live desk booking, never on a room
booking or a canceled one, and its `UNIQUE` index (MySQL and SQLite both
allow many `NULL`s under one) is what the claim relies on. "A live desk
booking" is read everywhere as `slot_key IS NOT NULL`; a room window is
read as `slot_key IS NULL`. Both Reports' desk query and `config.php`'s
`desk_lead_days` fact filter on it for this reason.

## Times are site-local

`starts_at`/`ends_at` are site-local `Y-m-d H:i:s`, the same convention
Checkout's `asset_checkout` and Meetings already use — never UTC, never a
timezone offset stored alongside. A desk day is `{date} 00:00:00` to
`{date+1} 00:00:00`.

## The Calendar seam, and why no test reaches Google

`Calendar` (interface) / `GoogleCalendar` (its only real implementation,
wrapping `estuaries\GoogleAPI`) is the seam Desk Reservations never had.
Every method answers rather than throwing, so a caller needs no try/catch
of its own. **Every test uses `Tests\Support\RecordingCalendar` instead** —
`Tests\Support\SpacesHarness::setUpSpaces()` wires it in automatically as
`Spaces::$calendar_override`, and `Tests/NoRealGoogleTest.php` is the
tripwire proving the harness never builds a real `GoogleCalendar`. Local
DDEV holds the real Google token, so nothing here may call it for real —
which is also why Spaces stays off in Modules Admin on every developer
machine: turning it on would run its install pass and let a real page
request build a real `GoogleCalendar`.

## `RoomApi`, and who calls it

`RoomApi` is the PHP API another module calls for rooms —
`free_rooms()`, `room_busy()`, `book_room()`, `move_booking()`,
`release_booking()` — what Meetings used Checkout's own
`free_rooms()`/`room_busy()`/`book_room()`/`move_room_booking()`/
`release_room_booking()` for, and what Meetings 1.5.0 (Task 16) calls
once rooms move here. It trusts its caller completely (the caller has
already decided who is asking) and is **never a request handler**
(`REQUEST_METHODS` is empty). A room whose approval setting would make a
window wait for an approver is never offered or booked through here —
Meetings sends its invite the moment it books, and a pending room is not a
room yet — so an `'always'`-approval room is left out of `free_rooms()`
and `room_busy()` entirely, and an `'overnight'` room is offered for any
same-day window. Never call a `RoomApi` method inside a transaction of
your own: booking and moving a room each take the room's own short lock in
a transaction `DB` cannot nest, and called inside one, `book_room()`
answers `null` and `move_booking()` `false`, having changed nothing.

## The importer, the map, and Switch with rollback

`Importer::sources_present(Core $core): bool` decides which page roles a
fresh site gets — a site with nothing to migrate opens Spaces' page to
everyone signed in; a site with a Desk Reservations install or Checkout
rooms opens it to that site's own admins only, until Switchover moves
everyone over.

**The importer** (`Concerns\Import`'s `rout_import()` / `submit_import()`,
admin-only — both refuse once `spaces_live()` answers true, below): a
screen picking which asset type holds the conference rooms (or **None**,
remembered as such rather than re-guessed
every time — the picker's "Google Calendar for these rooms" field works the
same way, a saved blank staying blank) and the shared calendar, then
**Bring them in** (`Importer::run()`), copying Desk Reservations' desks,
holidays, off-site days and bookings, and Checkout's rooms and their
bookings, into Spaces' own tables. Every row it touches is recorded in
`spaces_import_map` (`UNIQUE (source, old_id)`), claimed and written **in
one transaction** (`Importer::claimedInsert()`) so a crash or a genuine
insert failure between the two can never leave an orphan map row pointing
at a dangling `new_id` — a failed row is reported and left for the next run
to retry, never silently mapped to nothing. `adopted` (the map's own
column, since Fix round 1) is `1` when a holiday or off-site row landed on
one that already existed in Spaces rather than being created, `0` for
everything the importer actually creates — what Switchover's rollback must
leave alone versus delete. The importer grants **only** `[Spaces] Admin`
(to `[Desk Reservations] Admin` holders) and `[Spaces] Approver` (to
`[Car & Room] Checkout Approver` holders), each grant recorded in the same
map (`source 'role_grant'`, `old_id` the new `user_roles_lu` row's own id,
`new_id` the role id). `Importer::user_grantees(): list<int>` computes —
without granting anything — everyone who would get `[Spaces] User`: holders
of `[Desk Reservations] User`/`Admin`, `[Car and Room] User`/`Checkout
Approver`, and everyone who could open **any** live Desk Reservations page
(`core_pages.module_id = 'DeskReservations' AND deleted = 0`, unioned across
every such page — a page with blank roles, or roles holding `3`, means
every active account).

**`Spaces::$spaces_live_override`** is a test's seam ahead of
`spaces_live()`'s real body, `Switchover::live($this->core)`.

**`Switchover`** (`live()`, `blockers()`, `switch()`, `rollback()`) is the
Switch itself. `live(Core): bool` answers `Settings::get($core,
Switchover::SWITCHED_AT) !== null` (this site has switched) `||
!Importer::sources_present($core)` (nothing on this database to move, so a
fresh site is live without ever switching) — held in a static per request
(`forget()` clears it; the test harness's `setUpSpaces()`/`tearDownSpaces()`
both call it, since a long-running PHPUnit process has no request boundary
of its own to clear it on). `blockers(): list<string>` is each reason
Switch cannot run yet (Meetings on without its `spaces_booking_id` column,
Desk Reservations still declaring `desk_lead_days`, no Spaces page, or
already switched) — empty means it can.

`switch(int $actor)` and `rollback(int $actor)` both check `$actor`'s roles
straight from `user_roles_lu` for `[1, 2]` (`Authentication::is_allowed()`)
— never a session, since `Switchover` is handed only a `Core` and an
`Importer`. The handlers (`Concerns\Import`'s `submit_switch()` /
`submit_rollback()`) make the same check again against the session before
ever calling either, as every PostRouter handler must.

`switch()` runs seven steps, each its own transaction where the database
allows one (`Importer::run()`'s own per-row transactions are never wrapped
in one of `Switchover`'s own — `DB` cannot nest them): re-run the importer;
grant `[Spaces] User` to everyone `Importer::user_grantees()` names, via
`Importer::grantOne()` itself with `$source = 'role_grant_switch'` (reused,
never duplicated — distinct from the importer's own `'role_grant'` so
rollback can tell its own grants from the importer's Admin/Approver ones);
rewrite `meetings`/`meeting_occurrences`' `asset_checkout_id` →
`spaces_booking_id` and `room_assets_id` → `room_spaces_id` through
`Importer::mapped()` (old columns never cleared, each rewritten
independently of the other); move the Spaces page into Desk Reservations'
place (`PAGE_BEFORE` saves `$P_s`'s own `parent_id`/`page_order`/`roles`
first) and repoint or retire its menu items; add two 302 redirects (a
rollback must never be stuck behind a browser's cache of a 301; the cleanup
release turns them to 301); move the Desk Reservations Dashboard
placement and the `DeskReservations`/`Checkout` quick-link keys and stored
URLs to Spaces' own; `Modules::set_enabled($core, 'DeskReservations',
false)`. Every write that has anything to undo is recorded in
`spaces_import_map` under its own `source` (`'page'`, `'redirect'`,
`'placement'`, `'nav'`, `'nav_off'`, `'ql_hidden'`, `'ql_site'`,
`'ql_mine'`, `'module'`, `'role_grant_switch'` — never the importer's own
`SOURCES` or `'role_grant'`) **before that step is called done**, so a step
that fails stops the whole Switch there (rolling back only its own
transaction) while everything an earlier step already committed — and
recorded — stays exactly as `rollback()` needs it: reading the map alone
undoes a Switch that stopped partway exactly as well as a complete one.

**Rollback undoes the Switch only** (steps 6 down to 1, in reverse), never
the importer's own rows (desks, rooms, bookings, holidays, off-site days)
or its own `'role_grant'` rows (the Admin/Approver grants) — those stay, so
a later Switch only brings in what is new rather than starting over, and
nobody who was already a Desk Reservations admin loses their Spaces role
by rolling back someone else's premature Switch. It restores Desk
Reservations' `core_modules` row exactly (deleting it outright if there
was none before Switch turned it off — not merely setting it back to `1`),
puts the page and its menu items back from `PAGE_BEFORE` and the `'nav'`/
`'nav_off'` map rows, sets every `'redirect'` row's `core_redirects.deleted
= 1` (never removes the row), moves the Dashboard placement and quick
links back (the `'ql_hidden'`/`'ql_site'`/`'ql_mine'` rows record only
which row changed; the reverse of the same fixed rewrite dictionary
supplies the value, since the map's `old_id`/`new_id` are both plain
ints), and revokes the `'role_grant_switch'` grants. It also reports
`made_since`: desk and room bookings since `SWITCHED_AT` with no
`desk_booking`/`room_booking` map row, and meetings whose new
`spaces_booking_id` has no `asset_checkout_id` — bookings made in Spaces
itself, after the switch, that are not in Desk Reservations or Checkout
and so are not undone by rolling back; the screen lists them so they can
be made again there.

**Switch must refuse to run until Desk Reservations' own `facts`/`badges`
declarations are gone** (`DeskReservations/config.php`, removed in Task 19,
module version 1.16.2). Until then, Achievements still reads **Desk
Reservations' copies** of `desk_lead_days`/`camper`, not Spaces' own
(`PointsSources::declared_facts()`/`declared_badges()` scan module configs
alphabetically and keep the FIRST declaration found, and `DeskReservations`
sorts before `Spaces` in `modules-added`) — Spaces' own declarations
(`config.php`, this task) are already correct and simply wait their turn.
Switching desks over while two modules both claim the same fact/badge keys
would leave Achievements reading whichever module happens to still be
installed, which is exactly the orphaned-award case the shared keys exist
to prevent.

## The SQLite rule for SQL

Spaces' SQL must run on MySQL 8 AND on SQLite (`Tests\Support\SqliteDB`,
the harness's database): no `CONCAT`, `DATEDIFF`, `DATE_ADD`, `INTERVAL`,
`FOR UPDATE`, `ON DUPLICATE KEY`, or `||`. Compute dates and strings in
PHP; `DATE()`, `COALESCE`, `TRIM`, `COUNT`, `MIN`, `MAX` and sub-selects are
fine. **The one exception is `config.php`'s `facts` entry** (`'value' =>
'DATEDIFF(…)'`): Achievements runs that SQL directly against the real
database, on MySQL only, never through Spaces' own test suite or
`SpacesSchema`.

## The harness

`Tests/Support/SpacesHarness` (a constructorless `Spaces` over a real
in-memory `SqliteDB` — a test here needs to see a real `UNIQUE` key and a
real join, not a recorded statement — never a real `estuaries\Core`, root
`CLAUDE.md`'s `NoRealCoreInTestsTest`); `Tests/Support/SpacesSchema`
(Spaces' own five tables as SQLite DDL, column for column with
`assets/install/*.sql` — `PackageTest` pins the two never drifting apart —
plus the core tables Spaces reads and, since Task 14, the importer's
source tables); `Tests/Support/RecordingCalendar` (the only `Calendar` a
test ever builds). Every test calls `setUpSpaces()`/`tearDownSpaces()` and
reads `$this->db`/`$this->core`/`$this->spaces`/`$this->scratch`.

## The user guide and Achievements (1.0.0, this task)

`Concerns/Guide::guide_html(array $role_names = [])` assembles the welcome
email's guide from `assets/templates/guide-*.twig` partials — `paths`,
`user` (the Desks tab), `rooms` (the Rooms and My bookings tabs — nobody's
admin-only privilege, so it carries no role gate, same as `paths` and
`user`), `approver` (the `[Spaces] Approver` role AND an admin — an admin
approves too), `admin` (`[Spaces] Admin`) — the same `{% include %}`-free
assembly Desk Reservations and Checkout used, since this framework's
single-template `ArrayLoader` cannot resolve one. `config.php`'s `facts`
and `badges` (`desk_lead_days`, the `camper` badge) are Desk Reservations'
own, moved over with their keys unchanged so an award already earned keeps
pointing at a live definition; see "Switch with rollback" above for when
Achievements actually starts reading these instead of Desk Reservations'.
`nav_links` names `manage`/`holidays`/`approvals` only — `index`, `rooms`
and `mine` are reached from the page's own tab bar, not a second menu
entry to the same door.

## Core floor

`module.json`'s `"core": "2.101.0"` is the floor this module needs; the
store and `doctor` refuse to install it under an older one.
