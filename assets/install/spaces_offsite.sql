-- Desk Reservations' DeskReservations_offsite, carried over with its id
-- column renamed to spaces_offsite_id. Same columns, same one-entry-per-
-- person-per-day rule.
create table spaces_offsite
(
    spaces_offsite_id int auto_increment
        primary key,
    user_id           int                                  not null comment 'who is off-site; staff only',
    submitter_user_id int                                  not null comment 'who saved it: an admin for someone else is traceable',
    `date`            date                                 not null,
    location          varchar(120)                         not null comment 'plain text, never HTML',
    desk_from         time                                 null comment 'set only while they also have a desk that day',
    desk_to           time                                 null,
    deleted           tinyint(1) default 0                 not null,
    date_added        datetime   default CURRENT_TIMESTAMP null,
    date_updated      datetime                             null on update CURRENT_TIMESTAMP,
    -- one entry per person per day; saving again updates it
    constraint spaces_offsite_user_date_uindex
        unique (user_id, `date`)
)
    comment 'Spaces: where people are on a day they are not at a desk'
    engine = InnoDB
    charset = utf8mb4
    collate = utf8mb4_unicode_ci;
