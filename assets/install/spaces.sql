-- Every desk and room, one row each. `kind` is VARCHAR rather than an ENUM
-- so a later kind (a booth) needs no ALTER. A desk's label is its
-- room-desk pair (room_number, desk_number); a room's own label is `name`.
create table spaces
(
    spaces_id                int auto_increment
        primary key,
    kind                     varchar(12)                           not null,
    name                     varchar(120) default ''               not null,
    room_number              varchar(20)                           null,
    desk_number              varchar(20)                           null,
    capacity                 int                                   null,
    standing_desk            tinyint(1)   default 0                not null,
    number_of_monitors       int          default 0                not null,
    has_desktop_computer     tinyint(1)   default 0                not null,
    can_reserve_whole_office tinyint(1)   default 0                not null,
    comments                 varchar(255)                          null,
    -- who may book; empty means every Spaces user
    roles                    varchar(255) default ''               not null,
    approval                 enum('never', 'overnight', 'always') default 'never' not null,
    -- rooms; a desk's calendar comes from the settings screen instead
    google_calendar_id       varchar(255)                          null,
    plan_id                  int          default 1                not null,
    plan_x                   decimal(6, 3)                         null comment 'floor plan box, percent of the image; null = not on the plan',
    plan_y                   decimal(6, 3)                         null,
    plan_w                   decimal(6, 3)                         null,
    plan_h                   decimal(6, 3)                         null,
    -- assigned to this person only; 0 = bookable by anyone with the role
    user_id                  int          default 0                not null,
    deleted                  int          default 0                not null,
    date_added               datetime     default CURRENT_TIMESTAMP null,
    date_updated             datetime                              null on update CURRENT_TIMESTAMP,
    key kind_deleted (kind, deleted)
)
    comment 'Spaces: every desk and room'
    engine = InnoDB
    charset = utf8mb4
    collate = utf8mb4_unicode_ci;
