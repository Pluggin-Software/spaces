-- What the importer (Task 14) and Switchover (Task 15) did, row by row, so
-- a rollback can undo exactly that. `source` is VARCHAR rather than an
-- ENUM: the importer uses 'desk', 'desk_booking', 'room', 'room_booking',
-- 'offsite', 'holiday' (Importer::SOURCES) for the rows it copies in, plus
-- 'role_grant' for each Admin/Approver role it grants, and Switchover
-- records its own steps under the same table ('page', 'redirect',
-- 'placement', 'nav', 'nav_off', 'ql_hidden', 'ql_site', 'ql_mine',
-- 'module', 'role_grant_switch' for the [Spaces] User grants made at
-- Switch) so one rollback can read both halves of what happened.
create table spaces_import_map
(
    spaces_import_map_id int auto_increment
        primary key,
    source                varchar(20) not null,
    old_id                int         not null,
    new_id                int         not null,
    imported_at           datetime    not null,
    -- 1 when the importer (or Switchover) mapped this row onto one that
    -- already existed in Spaces (a holiday or off-site day typed in
    -- directly, before the importer ran — a desk or room is always
    -- created fresh, never adopted); 0 when the importer created the row
    -- itself. Switchover's rollback (Task 15) deletes only the new_ids
    -- with adopted = 0 — an adopted row was never the importer's to
    -- remove.
    adopted               tinyint(1)  not null default 0,
    constraint spaces_import_map_source_old_id_uindex
        unique (source, old_id)
)
    engine = InnoDB
    charset = utf8mb4
    collate = utf8mb4_unicode_ci;
