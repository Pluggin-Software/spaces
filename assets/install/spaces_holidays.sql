-- One holiday per date, enforced by the database (Desk Reservations' own
-- 1.8 migration, built in from the start here).
create table spaces_holidays
(
    spaces_holidays_id int auto_increment
        primary key,
    `date`             date          not null,
    deleted            int default 0 not null,
    constraint spaces_holidays_date_uindex
        unique (`date`)
)
    engine = InnoDB
    charset = utf8mb4
    collate = utf8mb4_unicode_ci;
