<?php
declare(strict_types=1);

namespace estuaries_modules\Spaces\Tests\Support;

use Tests\Support\SqliteDB;

/**
 * Spaces' five tables as SQLite DDL, mirroring assets/install/spaces*.sql
 * column for column (Tests\PackageTest::testTheSqliteSchemaHasTheInstall
 * ScriptsColumns pins the two never drifting apart), plus the core tables
 * Spaces reads (create()) and the source tables Task 14's importer reads
 * from (sources()).
 */
final class SpacesSchema
{
    public static function create(SqliteDB $db): void
    {
        foreach (self::spacesTables() as $sql) {
            $db->exec($sql);
        }

        foreach (self::coreTables() as $sql) {
            $db->exec($sql);
        }
    }

    /**
     * The importer's source tables as they really are: Desk Reservations'
     * own three (plus the holidays table's lowercase "r" — see
     * DeskReservations/assets/install/Deskreservations_holidays.sql for why
     * that is not a typo), AssetManager's asset_types/assets/asset_checkout,
     * and the slice of Meetings' meetings/meeting_occurrences the importer
     * and Switchover (Tasks 14-17) read and write.
     *
     * room_spaces_id and spaces_booking_id are real columns on Meetings as
     * of Meetings 1.5.0 (Task 16/17, master HEAD) — this mirror is no
     * longer ahead of the real schema for those two. Only the columns the
     * importer/Switchover actually read or write are mirrored (not every
     * column web/modules/Meetings/assets/install/*.sql declares), each one
     * checked against that real install SQL by
     * Tests\PackageTest::testBorrowedTablesMayNotInventAColumn.
     */
    public static function sources(SqliteDB $db): void
    {
        foreach (self::sourceTables() as $sql) {
            $db->exec($sql);
        }
    }

    /** @return list<string> */
    private static function spacesTables(): array
    {
        return [
            'CREATE TABLE spaces (
                spaces_id INTEGER PRIMARY KEY AUTOINCREMENT,
                kind TEXT NOT NULL,
                name TEXT NOT NULL DEFAULT \'\',
                room_number TEXT NULL,
                desk_number TEXT NULL,
                capacity INTEGER NULL,
                standing_desk INTEGER NOT NULL DEFAULT 0,
                number_of_monitors INTEGER NOT NULL DEFAULT 0,
                has_desktop_computer INTEGER NOT NULL DEFAULT 0,
                can_reserve_whole_office INTEGER NOT NULL DEFAULT 0,
                comments TEXT NULL,
                roles TEXT NOT NULL DEFAULT \'\',
                approval TEXT NOT NULL DEFAULT \'never\',
                google_calendar_id TEXT NULL,
                plan_id INTEGER NOT NULL DEFAULT 1,
                plan_x NUMERIC NULL,
                plan_y NUMERIC NULL,
                plan_w NUMERIC NULL,
                plan_h NUMERIC NULL,
                user_id INTEGER NOT NULL DEFAULT 0,
                deleted INTEGER NOT NULL DEFAULT 0,
                date_added TEXT NULL,
                date_updated TEXT NULL
            )',
            'CREATE INDEX spaces_kind_deleted ON spaces (kind, deleted)',

            'CREATE TABLE spaces_bookings (
                spaces_bookings_id INTEGER PRIMARY KEY AUTOINCREMENT,
                spaces_id INTEGER NOT NULL,
                user_id INTEGER NULL,
                submitter_user_id INTEGER NOT NULL,
                users_external_id INTEGER NULL,
                starts_at TEXT NOT NULL,
                ends_at TEXT NOT NULL,
                reason TEXT NULL,
                status TEXT NOT NULL DEFAULT \'booked\',
                approved_by INTEGER NULL,
                deny_reason TEXT NULL,
                google_event_id TEXT NULL,
                slot_key TEXT NULL,
                deleted INTEGER NOT NULL DEFAULT 0,
                date_added TEXT NULL,
                date_updated TEXT NULL,
                UNIQUE (slot_key)
            )',
            'CREATE INDEX spaces_bookings_spaces_id_starts_at ON spaces_bookings (spaces_id, starts_at)',
            'CREATE INDEX spaces_bookings_user_id_starts_at ON spaces_bookings (user_id, starts_at)',
            'CREATE INDEX spaces_bookings_status ON spaces_bookings (status)',

            'CREATE TABLE spaces_offsite (
                spaces_offsite_id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL,
                submitter_user_id INTEGER NOT NULL,
                date TEXT NOT NULL,
                location TEXT NOT NULL,
                desk_from TEXT NULL,
                desk_to TEXT NULL,
                deleted INTEGER NOT NULL DEFAULT 0,
                date_added TEXT NULL,
                date_updated TEXT NULL,
                UNIQUE (user_id, date)
            )',

            'CREATE TABLE spaces_holidays (
                spaces_holidays_id INTEGER PRIMARY KEY AUTOINCREMENT,
                date TEXT NOT NULL,
                deleted INTEGER NOT NULL DEFAULT 0,
                UNIQUE (date)
            )',

            'CREATE TABLE spaces_import_map (
                spaces_import_map_id INTEGER PRIMARY KEY AUTOINCREMENT,
                source TEXT NOT NULL,
                old_id INTEGER NOT NULL,
                new_id INTEGER NOT NULL,
                imported_at TEXT NOT NULL,
                adopted INTEGER NOT NULL DEFAULT 0,
                UNIQUE (source, old_id)
            )',
        ];
    }

    /**
     * What Spaces reads, beyond its own tables. Columns are the ones
     * Spaces' code actually needs (confirmed against the real install SQL
     * where one exists), not a full mirror.
     *
     * @return list<string>
     */
    private static function coreTables(): array
    {
        return [
            // Mirrors web/core/assets/install/core_settings.sql.
            'CREATE TABLE core_settings (
                core_settings_id INTEGER PRIMARY KEY AUTOINCREMENT,
                setting_key TEXT NOT NULL,
                setting_value TEXT NULL,
                updated_by INTEGER NULL,
                date_updated TEXT NOT NULL DEFAULT \'\'
            )',
            'CREATE UNIQUE INDEX core_settings_key_uindex ON core_settings (setting_key)',

            // The display-name columns Spaces reads. Names live on `users`
            // (user_first, user_last), never on user_registry (root
            // CLAUDE.md, "user_registry has no names"). `users` has NO
            // user_email column on the real install (web/core/assets/
            // install/users.sql) — a reversed mistake Fix round 1 caught:
            // email lives on user_registry only, and it was being read from
            // the wrong table, silently losing every staff receipt/decision
            // email in production (DB.php never throws; $to_email ended up
            // '').
            'CREATE TABLE users (
                user_id INTEGER PRIMARY KEY,
                user_first TEXT NOT NULL DEFAULT \'\',
                user_last TEXT NOT NULL DEFAULT \'\'
            )',

            // Mirrors web/core/assets/install/user_registry.sql: the
            // account-state columns Spaces reads directly, plus username
            // and user_email — estuaries\User::get_users()/
            // get_users_by_roles() (built on UserRegistry's own queries)
            // read both unconditionally, reached through
            // Concerns\Rooms::request_approval() and
            // Concerns\Desks::booking_for_vars()'s user_drop() (Task 10);
            // Concerns\Rooms::send_notice() reads user_email directly, the
            // one real column for a staff person's address.
            'CREATE TABLE user_registry (
                user_id INTEGER PRIMARY KEY,
                username TEXT NOT NULL DEFAULT \'\',
                user_email TEXT NOT NULL DEFAULT \'\',
                active INTEGER NOT NULL DEFAULT 1,
                deleted INTEGER NOT NULL DEFAULT 0
            )',

            // Mirrors web/core/assets/install/core_logger.sql:
            // Core::logger() writes here (an orphaned calendar event, a
            // refused Google call), so a test can read what was logged.
            'CREATE TABLE core_logger (
                core_logger_id INTEGER PRIMARY KEY AUTOINCREMENT,
                ip_address TEXT NULL,
                browser TEXT NULL,
                core_sites_id INTEGER NULL,
                url TEXT NOT NULL,
                clicked_from TEXT NULL,
                get_serialized TEXT NOT NULL,
                post_serialized TEXT NOT NULL,
                user_id INTEGER NULL,
                message TEXT NULL,
                date_time TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )',

            // Mirrors web/core/assets/install/users_external.sql.
            'CREATE TABLE users_external (
                users_external_id INTEGER PRIMARY KEY AUTOINCREMENT,
                username TEXT NULL,
                user_email TEXT NULL,
                deleted INTEGER NOT NULL DEFAULT 0
            )',
            'CREATE UNIQUE INDEX users_external_pk ON users_external (user_email)',

            // Mirrors web/core/assets/install/user_roles.sql.
            'CREATE TABLE user_roles (
                user_roles_id INTEGER PRIMARY KEY AUTOINCREMENT,
                role_name TEXT NOT NULL DEFAULT \'\',
                app_owner TEXT NULL,
                deleted INTEGER NOT NULL DEFAULT 0
            )',

            // Mirrors web/core/assets/install/user_roles_lu.sql: unique on
            // (user_id, user_roles_id) since core 2.70.2 — a duplicate
            // grant now errors rather than inserting a second row.
            'CREATE TABLE user_roles_lu (
                urlu_id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL,
                user_roles_id INTEGER NOT NULL
            )',
            'CREATE UNIQUE INDEX user_roles_lu_user_role ON user_roles_lu (user_id, user_roles_id)',

            // Mirrors web/core/assets/install/core_pages.sql: the columns
            // module_links(), ensure_page() and Router::view() read.
            'CREATE TABLE core_pages (
                core_pages_id INTEGER PRIMARY KEY AUTOINCREMENT,
                core_sites_id INTEGER NOT NULL,
                user_id INTEGER NOT NULL DEFAULT 0,
                page_title TEXT NOT NULL DEFAULT \'\',
                content TEXT NOT NULL DEFAULT \'\',
                roles TEXT NULL,
                page_url TEXT NOT NULL DEFAULT \'\',
                page_redirect_to TEXT NULL,
                parent_id INTEGER NOT NULL DEFAULT 0,
                page_order INTEGER NULL DEFAULT 0,
                date_created TEXT NOT NULL DEFAULT \'\',
                date_modified TEXT NOT NULL DEFAULT \'\',
                is_published INTEGER NULL,
                module_id TEXT NULL,
                full_page_module INTEGER NULL DEFAULT 0,
                module_vars TEXT NULL,
                deleted INTEGER NOT NULL DEFAULT 0
            )',

            // Mirrors web/core/assets/install/core_redirects.sql.
            'CREATE TABLE core_redirects (
                core_redirects_id INTEGER PRIMARY KEY AUTOINCREMENT,
                core_sites_id INTEGER NOT NULL,
                url_from TEXT NOT NULL,
                url_to TEXT NOT NULL,
                match_type TEXT NOT NULL DEFAULT \'prefix\',
                status_code INTEGER NOT NULL DEFAULT 301,
                core_pages_id INTEGER NULL,
                note TEXT NULL,
                hits INTEGER NOT NULL DEFAULT 0,
                date_last_used TEXT NULL,
                date_created TEXT NOT NULL DEFAULT \'\',
                deleted INTEGER NOT NULL DEFAULT 0
            )',

            // Mirrors web/core/assets/install/core_nav_items.sql.
            'CREATE TABLE core_nav_items (
                core_nav_items_id INTEGER PRIMARY KEY AUTOINCREMENT,
                core_sites_id INTEGER NOT NULL,
                menu TEXT NOT NULL DEFAULT \'main\',
                parent_id INTEGER NOT NULL DEFAULT 0,
                sort_order INTEGER NOT NULL DEFAULT 0,
                label TEXT NOT NULL,
                core_pages_id INTEGER NULL,
                external_url TEXT NULL,
                link_target TEXT NULL,
                roles TEXT NULL,
                module_link_key TEXT NULL,
                module_link_page_id INTEGER NULL,
                is_active INTEGER NOT NULL DEFAULT 1,
                date_created TEXT NULL,
                date_modified TEXT NULL,
                deleted INTEGER NOT NULL DEFAULT 0
            )',

            // Mirrors web/core/assets/install/core_modules.sql.
            'CREATE TABLE core_modules (
                core_modules_id INTEGER PRIMARY KEY AUTOINCREMENT,
                module_name TEXT NOT NULL,
                is_enabled INTEGER NOT NULL DEFAULT 0,
                user_id INTEGER NOT NULL DEFAULT 0,
                date_created TEXT NULL,
                date_modified TEXT NULL
            )',
            'CREATE UNIQUE INDEX core_modules_module_name_uindex ON core_modules (module_name)',

            // Mirrors web/core/modules/Dashboard/assets/install/Dashboard.sql.
            'CREATE TABLE Dashboard (
                Dashboard_id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NULL,
                widget_id INTEGER NULL,
                section TEXT NULL,
                sort_order INTEGER NULL,
                `default` INTEGER NOT NULL DEFAULT 0
            )',

            // Mirrors web/core/modules/Dashboard/assets/install/Dashboard_widgets.sql.
            'CREATE TABLE Dashboard_widgets (
                widget_id INTEGER PRIMARY KEY AUTOINCREMENT,
                widget_name TEXT NULL,
                core_pages_id INTEGER NULL,
                use_class TEXT NULL,
                use_method TEXT NULL,
                user_id INTEGER NULL,
                content TEXT NULL,
                added_css_classes TEXT NULL,
                deleted INTEGER NOT NULL DEFAULT 0
            )',

            // Mirrors web/core/assets/install/core_quicklinks.sql.
            'CREATE TABLE core_quicklinks (
                core_quicklinks_id INTEGER PRIMARY KEY AUTOINCREMENT,
                link_text TEXT NULL,
                url_link TEXT NULL,
                open_in_new_window INTEGER NOT NULL DEFAULT 0,
                other_classes TEXT NULL,
                other_attributes TEXT NULL,
                user_id INTEGER NULL,
                role_id INTEGER NULL,
                date_created TEXT NULL,
                deleted INTEGER NOT NULL DEFAULT 0,
                sort_order INTEGER NOT NULL DEFAULT 0,
                group_key TEXT NULL,
                icon TEXT NULL,
                description TEXT NULL,
                role_ids TEXT NULL,
                module_name TEXT NULL,
                locked INTEGER NOT NULL DEFAULT 0
            )',

            // Mirrors web/core/assets/install/core_quicklinks_hidden.sql.
            'CREATE TABLE core_quicklinks_hidden (
                core_quicklinks_hidden_id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL,
                link_key TEXT NOT NULL,
                date_hidden TEXT NULL
            )',
            'CREATE UNIQUE INDEX core_quicklinks_hidden_user_key ON core_quicklinks_hidden (user_id, link_key)',

            // Mirrors web/core/assets/install/core_quicklinks_mine.sql.
            'CREATE TABLE core_quicklinks_mine (
                core_quicklinks_mine_id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL,
                link_text TEXT NOT NULL,
                url_link TEXT NOT NULL,
                icon TEXT NULL,
                sort_order INTEGER NOT NULL DEFAULT 0,
                date_created TEXT NULL,
                deleted INTEGER NOT NULL DEFAULT 0
            )',

            // Mirrors web/core/assets/install/core_files.sql. The NOT NULL
            // columns default to '' and 0 here, as live's non-strict MySQL
            // fills them, so a fixture can name just the file_path it is
            // about (the floor plan tests).
            'CREATE TABLE core_files (
                core_files_id INTEGER PRIMARY KEY AUTOINCREMENT,
                file_name TEXT NOT NULL DEFAULT \'\',
                real_file_name TEXT NULL,
                file_path TEXT NOT NULL,
                file_size NUMERIC NOT NULL DEFAULT 0,
                file_type TEXT NOT NULL DEFAULT \'\',
                deleted INTEGER NOT NULL DEFAULT 0
            )',
            'CREATE UNIQUE INDEX core_files_real_file_name_uindex ON core_files (real_file_name)',
        ];
    }

    /** @return list<string> */
    private static function sourceTables(): array
    {
        return [
            // Mirrors web/modules-added/DeskReservations/assets/install/DeskReservations.sql.
            'CREATE TABLE DeskReservations (
                DeskReservations_id INTEGER PRIMARY KEY AUTOINCREMENT,
                submitter_user_id INTEGER NOT NULL,
                user_id INTEGER NULL,
                users_external_id INTEGER NULL,
                DeskReservations_desks_id INTEGER NULL,
                google_calendar_id TEXT NULL,
                date TEXT NULL,
                date_added TEXT NULL,
                UNIQUE (date, DeskReservations_desks_id)
            )',

            // Mirrors .../DeskReservations/assets/install/DeskReservations_desks.sql.
            'CREATE TABLE DeskReservations_desks (
                DeskReservations_desks_id INTEGER PRIMARY KEY AUTOINCREMENT,
                room_number TEXT NULL,
                desk_number TEXT NULL,
                standing_desk INTEGER NOT NULL DEFAULT 0,
                number_of_monitors INTEGER NOT NULL DEFAULT 1,
                has_desktop_computer INTEGER NOT NULL DEFAULT 0,
                can_reserve_whole_office INTEGER NOT NULL DEFAULT 0,
                comments TEXT NULL,
                user_id INTEGER NULL DEFAULT 0,
                deleted INTEGER NULL DEFAULT 0,
                plan_x NUMERIC NULL,
                plan_y NUMERIC NULL,
                plan_w NUMERIC NULL,
                plan_h NUMERIC NULL
            )',

            // Mirrors .../DeskReservations/assets/install/DeskReservations_offsite.sql.
            'CREATE TABLE DeskReservations_offsite (
                DeskReservations_offsite_id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL,
                submitter_user_id INTEGER NOT NULL,
                date TEXT NOT NULL,
                location TEXT NOT NULL,
                desk_from TEXT NULL,
                desk_to TEXT NULL,
                deleted INTEGER NOT NULL DEFAULT 0,
                date_added TEXT NULL,
                date_updated TEXT NULL,
                UNIQUE (user_id, date)
            )',

            // Mirrors .../DeskReservations/assets/install/Deskreservations_holidays.sql.
            // The lowercase "r" is not a typo — see that file's own note.
            'CREATE TABLE Deskreservations_holidays (
                Deskreservations_holidays_id INTEGER PRIMARY KEY AUTOINCREMENT,
                date TEXT NULL,
                deleted INTEGER NULL DEFAULT 0,
                UNIQUE (date)
            )',

            // Mirrors web/modules-added/AssetManager/assets/install/asset_types.sql.
            'CREATE TABLE asset_types (
                asset_types_id INTEGER PRIMARY KEY AUTOINCREMENT,
                title TEXT NULL,
                description TEXT NULL,
                fa_icon TEXT NULL,
                user_id INTEGER NULL,
                restricted_to_roles TEXT NULL,
                can_checkout INTEGER NULL,
                alt_checkout_form TEXT NULL,
                asset_locations TEXT NULL,
                locker_integration INTEGER NOT NULL DEFAULT 0,
                checkout_roles TEXT NULL,
                date_added TEXT NULL,
                date_updated TEXT NULL,
                deleted INTEGER NULL
            )',

            // Mirrors .../AssetManager/assets/install/assets.sql.
            'CREATE TABLE assets (
                assets_id INTEGER PRIMARY KEY AUTOINCREMENT,
                asset_types_id INTEGER NOT NULL,
                Bluesheets_id INTEGER NULL,
                user_id INTEGER NOT NULL,
                title TEXT NULL,
                image TEXT NULL,
                description TEXT NULL,
                can_checkout INTEGER NOT NULL DEFAULT 0,
                asset_location TEXT NULL,
                requires_auth INTEGER NOT NULL DEFAULT 0,
                mdsg_accounts_id INTEGER NOT NULL,
                date_ordered TEXT NOT NULL,
                is_active INTEGER NOT NULL DEFAULT 1,
                date_added TEXT NOT NULL,
                date_updated TEXT NOT NULL,
                deleted INTEGER NOT NULL DEFAULT 0,
                search_text TEXT NULL
            )',

            // Mirrors .../AssetManager/assets/install/asset_checkout.sql.
            'CREATE TABLE asset_checkout (
                asset_checkout_id INTEGER PRIMARY KEY AUTOINCREMENT,
                assets_id INTEGER NOT NULL,
                submitter_user_id INTEGER NULL,
                user_id INTEGER NULL DEFAULT 0,
                users_external_id INTEGER NOT NULL DEFAULT 0,
                from_date TEXT NOT NULL,
                to_date TEXT NULL,
                indefinite_lease INTEGER NOT NULL DEFAULT 0,
                checkout_reason TEXT NULL,
                requires_auth INTEGER NOT NULL DEFAULT 0,
                authorized_user_id INTEGER NOT NULL DEFAULT 0,
                deny_reason TEXT NULL,
                mdsg_accounts_id INTEGER NULL,
                google_calendar_id TEXT NULL,
                date_added TEXT NOT NULL,
                date_updated TEXT NOT NULL,
                deleted INTEGER NULL DEFAULT 0
            )',

            // Mirrors web/modules/Meetings/assets/install/meetings.sql,
            // limited to the columns the importer/Switchover read: the room
            // pair, plus organizer_user_id/title/starts_at/ends_at/status/
            // deleted, which Switchover's madeSince() reads to report a
            // moved booking or an orphaned Checkout hold. See this class's
            // own doc comment.
            'CREATE TABLE meetings (
                meetings_id INTEGER PRIMARY KEY AUTOINCREMENT,
                organizer_user_id INTEGER NULL,
                title TEXT NULL,
                room_assets_id INTEGER NULL,
                asset_checkout_id INTEGER NULL,
                room_spaces_id INTEGER NULL,
                spaces_booking_id INTEGER NULL,
                starts_at TEXT NULL,
                ends_at TEXT NULL,
                status TEXT NULL,
                deleted INTEGER NULL DEFAULT 0
            )',

            // Mirrors web/modules/Meetings/assets/install/meeting_occurrences.sql,
            // limited the same way (state/deleted stand in for meetings'
            // own status/deleted — an occurrence has no organizer/title of
            // its own, read from its parent meetings row instead).
            'CREATE TABLE meeting_occurrences (
                meeting_occurrences_id INTEGER PRIMARY KEY AUTOINCREMENT,
                meetings_id INTEGER NOT NULL,
                room_assets_id INTEGER NULL,
                asset_checkout_id INTEGER NULL,
                room_spaces_id INTEGER NULL,
                spaces_booking_id INTEGER NULL,
                starts_at TEXT NULL,
                ends_at TEXT NULL,
                state TEXT NULL,
                deleted INTEGER NULL DEFAULT 0
            )',
        ];
    }
}
