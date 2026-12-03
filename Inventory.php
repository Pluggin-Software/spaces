<?php
declare(strict_types=0);

namespace estuaries_modules\Spaces;

use estuaries\DB;

/**
 * Reads of the `spaces` table: the live inventory, a label for the booking
 * grid, and which desk (if any) is assigned to a given person. Nothing here
 * writes — DeskBookings and RoomBookings (later tasks) own that.
 */
final class Inventory
{
    public function __construct(private DB $db)
    {
    }

    /**
     * Every live space (deleted = 0), optionally narrowed to one kind.
     * Ordered by kind, then room_number/desk_number (a desk's own order)
     * then name (a room's), so a mixed list and a single-kind list both
     * come out in the same stable order.
     *
     * @return list<array<string,mixed>>
     */
    public function all(?string $kind = null): array
    {
        $sql    = 'SELECT * FROM spaces WHERE deleted = 0';
        $params = [];

        if ($kind !== null) {
            $sql .= ' AND kind = :kind';
            $params['kind'] = $kind;
        }

        $sql .= ' ORDER BY kind, room_number, desk_number, name';

        return $this->db->select($sql, $params) ?: [];
    }

    /** Any row by id, deleted or not — for an edit screen that still has to show a removed row. */
    public function get(int $spaces_id): ?array
    {
        $row = $this->db->select('SELECT * FROM spaces WHERE spaces_id = :id', ['id' => $spaces_id], true);

        return $row === [] ? null : $row;
    }

    /** A row by id, live only (deleted = 0) — for anything that books against it. */
    public function live(int $spaces_id): ?array
    {
        $row = $this->db->select('SELECT * FROM spaces WHERE spaces_id = :id AND deleted = 0', ['id' => $spaces_id], true);

        return $row === [] ? null : $row;
    }

    /** A label for the booking grid: a room's name, or a desk's room-desk pair. */
    public static function label(array $space): string
    {
        if (($space['kind'] ?? '') === 'room') {
            return (string) ($space['name'] ?? '');
        }

        $room = (string) ($space['room_number'] ?? '');
        $desk = (string) ($space['desk_number'] ?? '');

        // FloorPlan doesn't exist yet (Task 8 adds it) — same namespace, so
        // this resolves with no `use` import and class_exists() answers
        // false harmlessly until then.
        if (class_exists(FloorPlan::class) && method_exists(FloorPlan::class, 'label')) {
            $label = FloorPlan::label($room, $desk);
            if (is_array($label) && array_key_exists('text', $label)) {
                return (string) $label['text'];
            }
        }

        return $room . '-' . $desk;
    }

    /** The live desk (kind = 'desk', deleted = 0) assigned to $user_id, if any. */
    public function assigned_desk(int $user_id): ?array
    {
        $row = $this->db->select(
            'SELECT * FROM spaces WHERE kind = :kind AND user_id = :user_id AND deleted = 0',
            ['kind' => 'desk', 'user_id' => $user_id],
            true
        );

        return $row === [] ? null : $row;
    }
}
