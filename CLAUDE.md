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

**Task 14 built the real import** (`Concerns\Import`'s `rout_import()` /
`submit_import()`, admin-only, checking only `sources_present()` until Task
15 — neither checks `spaces_live()` yet; it is the admin-bar link in
`Concerns\Desks`'s `tools_html()` that is gated on `!spaces_live()`): a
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

**`Spaces::$spaces_live_override`** is the seam Task 14 left for this:
`spaces_live()`'s real body is `$this->spaces_live_override ?? true`, so a
test can force the "before the Switch" branch without `Switchover` existing
yet; it changes nothing about the real (always-true-until-Task-15) answer.

**Task 15 must build `Switchover`** (`live()`, `switch()`, `rollback()`) and
wire it to everything Task 14 left waiting:
- `spaces_live()`'s body becomes `Switchover::live($this->core)` (dropping
  the `?? true`, or keeping the override for tests — Task 15's call).
- `rout_import()` and `submit_import()` must refuse once live — today
  neither checks `spaces_live()` at all, since the importer has no business
  running again after the Switch.
- The Switch button belongs on `rout_import()`'s own screen (a second form,
  since `SafeHtml::message()`'s allowlist drops a `<button>`/`<form>`, so it
  can never go in `submit_import()`'s own success-message report).
- `[Spaces] User` grants happen **at Switch**, from `Importer::
  user_grantees()` — Switch grants and records each one itself (same shape
  as `Importer::grantOne()`: `source 'role_grant'`, `adopted 0`), never
  built into the importer's own `run()`.
- Rollback deletes every `spaces_import_map` row's `new_id` where
  `adopted = 0`, and every `role_grant` row's `user_roles_lu` grant — an
  `adopted = 1` row (something that already existed) is never touched.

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
