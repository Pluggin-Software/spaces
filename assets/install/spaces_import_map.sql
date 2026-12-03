-- What the importer (Task 14) and Switchover (Task 15) did, row by row, so
-- a rollback can undo exactly that. `source` is VARCHAR rather than an
-- ENUM: the importer uses 'DeskReservations' and 'asset_checkout' for the
-- rows it copies in, and Switchover records its own steps under the same
-- table ('page', 'redirect', 'placement', 'nav', 'ql_hidden', 'ql_site',
-- 'ql_mine') so one rollback can read both halves of what happened.
create table spaces_import_map
(
    spaces_import_map_id int auto_increment
        primary key,
    source                varchar(20) not null,
    old_id                int         not null,
    new_id                int         not null,
    imported_at           datetime    not null,
    constraint spaces_import_map_source_old_id_uindex
        unique (source, old_id)
)
    engine = InnoDB
    charset = utf8mb4
    collate = utf8mb4_unicode_ci;
