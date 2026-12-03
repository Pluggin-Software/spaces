-- A desk day or a room window. slot_key is what makes a desk claim
-- first-come: it is only ever set on a LIVE desk booking
-- ("{spaces_id}:{Y-m-d}"), never on a room booking or a canceled one, and
-- its UNIQUE index is what the claim relies on. MySQL and SQLite both allow
-- many NULLs under a UNIQUE key, so a canceled row (slot_key NULL) never
-- blocks a re-booking. "A live desk booking" is read everywhere as
-- `slot_key IS NOT NULL`.
create table spaces_bookings
(
    spaces_bookings_id int auto_increment
        primary key,
    spaces_id          int                                           not null,
    user_id            int                                           null,
    submitter_user_id  int                                           not null,
    users_external_id  int                                           null,
    starts_at          datetime                                      not null,
    ends_at            datetime                                      not null,
    reason             varchar(255)                                  null,
    status             enum('booked', 'pending', 'denied', 'canceled') default 'booked' not null,
    approved_by        int                                           null,
    deny_reason        text                                          null,
    google_event_id    varchar(255)                                  null,
    slot_key           varchar(40)                                   null,
    deleted            tinyint      default 0                        not null,
    date_added         datetime     default CURRENT_TIMESTAMP        null,
    date_updated       datetime                                      null on update CURRENT_TIMESTAMP,
    constraint spaces_bookings_slot_key_uindex
        unique (slot_key),
    key spaces_id_starts_at (spaces_id, starts_at),
    key user_id_starts_at (user_id, starts_at),
    key status (status)
)
    comment 'Spaces bookings: desk days and room windows'
    engine = InnoDB
    charset = utf8mb4
    collate = utf8mb4_unicode_ci;
