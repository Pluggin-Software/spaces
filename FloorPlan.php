<?php
declare(strict_types=0);

namespace estuaries_modules\Spaces;

/**
 * FloorPlan (moved from Desk Reservations 1.16.1): the rules behind the plan
 * editor and what it shows, with no request or database of its own — labels,
 * how a set of placed desks reads as rows, the plan's plain-text version, and
 * cleaning a posted layout down to something safe to store.
 *
 * Spaces puts desks AND rooms on the one plan: clean() takes every live
 * space's id, room_label() is a room's label, and text() names the placed
 * rooms after the desks' rows.
 */
final class FloorPlan
{
    /** Never a request handler. */
    public const REQUEST_METHODS = [];

    /**
     * A desk's label and whether it needs the smaller, longer-text style.
     * A desk number longer than 3 characters (a word, not a slot number) is
     * the label on its own; otherwise the label is the room and desk number
     * run together, with no separator.
     */
    public static function label(string $room, string $desk): array
    {
        if (mb_strlen($desk) > 3) {
            return ['text' => $desk, 'long' => mb_strlen($desk) > 5];
        }

        return ['text' => trim($room . $desk), 'long' => false];
    }

    /**
     * A room's label on the plan: its name, in the smaller type when it is
     * longer than 5 characters, as a long desk label is.
     */
    public static function room_label(string $name): array
    {
        $name = trim($name);

        return ['text' => $name, 'long' => mb_strlen($name) > 5];
    }

    /**
     * Placed desks grouped into the rows they read as: sorted top to bottom,
     * a desk joins the row it overlaps vertically with, otherwise it starts a
     * new one; each row is then left to right.
     *
     * @param list<array{id: int, label: string, x: float, y: float, w: float, h: float}> $desks
     * @return list<list<array{id: int, label: string, x: float, y: float, w: float, h: float}>>
     */
    public static function rows(array $desks): array
    {
        if ($desks === []) {
            return [];
        }

        usort($desks, static fn (array $a, array $b): int => $a['y'] <=> $b['y']);

        $rows = [];
        $current = [];
        $bottom = 0.0;

        foreach ($desks as $desk) {
            if ($current === [] || $desk['y'] >= $bottom) {
                if ($current !== []) {
                    $rows[] = $current;
                }
                $current = [$desk];
                $bottom = $desk['y'] + $desk['h'];
            } else {
                $current[] = $desk;
                $bottom = max($bottom, $desk['y'] + $desk['h']);
            }
        }

        if ($current !== []) {
            $rows[] = $current;
        }

        foreach ($rows as &$row) {
            usort($row, static fn (array $a, array $b): int => $a['x'] <=> $b['x']);
        }

        return $rows;
    }

    /**
     * The plan read as plain text: one line per row of desks, left to right,
     * then the rooms on the plan ("Rooms: Board Room, Chesapeake Room."),
     * then which desks and rooms are not on the plan at all. Empty when there
     * is nothing to say.
     *
     * @param list<array{id: int, label: string, x: float, y: float, w: float, h: float}> $placed
     * @param list<string> $unplaced_labels
     * @param list<string> $room_labels the placed rooms, in the order to name them
     */
    public static function text(array $placed, array $unplaced_labels, array $room_labels = []): string
    {
        $lines = [];

        foreach (self::rows($placed) as $i => $row) {
            $labels = array_map(static fn (array $desk): string => $desk['label'], $row);
            $lines[] = 'Row ' . ($i + 1) . ', from left: ' . implode(', ', $labels) . '.';
        }

        if ($room_labels !== []) {
            $lines[] = 'Rooms: ' . implode(', ', $room_labels) . '.';
        }

        $line = self::unplaced_line($unplaced_labels);
        if ($line !== '') {
            $lines[] = $line;
        }

        return implode("\n", $lines);
    }

    /**
     * The line naming desks and rooms that exist but are not on the plan, or
     * '' when none are unplaced. The one place this wording is built (1.16.1), so an
     * admin's own written text can have it appended without disagreeing with
     * what text() would have written on its own.
     *
     * @param list<string> $unplaced_labels
     */
    public static function unplaced_line(array $unplaced_labels): string
    {
        if ($unplaced_labels === []) {
            return '';
        }

        return 'Not on the plan: ' . implode(', ', $unplaced_labels) . '.';
    }

    /**
     * A posted layout cut down to what is safe to store: only spaces (desks
     * and rooms) that still exist, positions within the plan, sizes within sane bounds, and
     * anything incomplete or non-numeric dropped rather than guessed at.
     *
     * @param array<int|string, array{x: mixed, y: mixed, w: mixed, h: mixed}|null> $positions
     * @param list<int> $live_ids
     * @return array<int, array{x: float, y: float, w: float, h: float}|null>
     */
    public static function clean(array $positions, array $live_ids): array
    {
        $live = array_map('intval', $live_ids);
        $out = [];

        foreach ($positions as $key => $value) {
            $id = (int) $key;

            if (!in_array($id, $live, true)) {
                continue;
            }

            if ($value === null) {
                $out[$id] = null;
                continue;
            }

            if (
                !is_array($value)
                || !isset($value['x'], $value['y'], $value['w'], $value['h'])
                || !is_numeric($value['x']) || !is_numeric($value['y'])
                || !is_numeric($value['w']) || !is_numeric($value['h'])
            ) {
                continue;
            }

            $w = self::clamp((float) $value['w'], 2, 50);
            $h = self::clamp((float) $value['h'], 2, 50);
            $x = self::clamp((float) $value['x'], 0, 100 - $w);
            $y = self::clamp((float) $value['y'], 0, 100 - $h);

            $out[$id] = [
                'x' => (float) round($x, 3),
                'y' => (float) round($y, 3),
                'w' => (float) round($w, 3),
                'h' => (float) round($h, 3),
            ];
        }

        return $out;
    }

    private static function clamp(float $value, float $min, float $max): float
    {
        return max($min, min($max, $value));
    }

    /**
     * A picture's height over its width (1.16.1), after EXIF orientation: a
     * phone photo whose Orientation tag says it is rotated 90° (5–8) has its
     * width and height swapped first, so it is not drawn sideways. The one
     * place both ajax_plan_upload() and ajax_plan_save() work out the plan's
     * ratio — neither ever trusts a ratio the request posted.
     */
    public static function image_ratio(string $bytes, int $width, int $height): float
    {
        if (in_array(self::jpeg_orientation($bytes), [5, 6, 7, 8], true)) {
            [$width, $height] = [$height, $width];
        }

        return $width > 0 ? round($height / $width, 4) : 0.0;
    }

    /**
     * The JPEG APP1 Exif Orientation tag (0x0112), read straight from the
     * bytes — both byte orders — with no dependency on the `exif` extension
     * (the servers are not guaranteed to have it). 1 ("as stored", the
     * default orientation) whenever the bytes are not a JPEG, carry no Exif
     * APP1 segment, or are truncated or malformed in a way that would
     * otherwise read past the end of the string; every offset is bounds
     * checked before it is read.
     */
    public static function jpeg_orientation(string $bytes): int
    {
        $len = strlen($bytes);
        if ($len < 4 || substr($bytes, 0, 2) !== "\xFF\xD8") {
            return 1;
        }

        $pos = 2;
        while ($pos + 4 <= $len) {
            if ($bytes[$pos] !== "\xFF") {
                return 1;
            }
            $marker = ord($bytes[$pos + 1]);
            $pos += 2;

            //SOS: the compressed image data follows, nothing more to read
            if ($marker === 0xDA) {
                return 1;
            }
            //markers with no length field (TEM, restart markers) carry no Exif
            if ($marker === 0x01 || ($marker >= 0xD0 && $marker <= 0xD9)) {
                continue;
            }

            if ($pos + 2 > $len) {
                return 1;
            }
            $seg_len = (ord($bytes[$pos]) << 8) | ord($bytes[$pos + 1]);
            if ($seg_len < 2 || $pos + $seg_len > $len) {
                return 1;
            }

            if ($marker === 0xE1) {
                $orientation = self::exif_orientation_from_app1(substr($bytes, $pos + 2, $seg_len - 2));
                if ($orientation !== null) {
                    return $orientation;
                }
            }

            $pos += $seg_len;
        }

        return 1;
    }

    /**
     * The Orientation tag out of one APP1 segment's own bytes (length field
     * not included), or null when this segment is not an Exif one, carries no
     * Orientation tag, or is too short to hold what it claims to.
     */
    private static function exif_orientation_from_app1(string $segment): ?int
    {
        if (!str_starts_with($segment, "Exif\0\0")) {
            return null;
        }

        $tiff = substr($segment, 6);
        $len  = strlen($tiff);
        if ($len < 8) {
            return null;
        }

        $order = substr($tiff, 0, 2);
        if ($order === 'II') {
            $u16 = static fn (int $o): ?int => $o >= 0 && $o + 2 <= $len ? unpack('v', substr($tiff, $o, 2))[1] : null;
            $u32 = static fn (int $o): ?int => $o >= 0 && $o + 4 <= $len ? unpack('V', substr($tiff, $o, 4))[1] : null;
        } elseif ($order === 'MM') {
            $u16 = static fn (int $o): ?int => $o >= 0 && $o + 2 <= $len ? unpack('n', substr($tiff, $o, 2))[1] : null;
            $u32 = static fn (int $o): ?int => $o >= 0 && $o + 4 <= $len ? unpack('N', substr($tiff, $o, 4))[1] : null;
        } else {
            return null;
        }

        $ifd_offset = $u32(4);
        if ($ifd_offset === null || $ifd_offset + 2 > $len) {
            return null;
        }

        $count = $u16($ifd_offset);
        if ($count === null) {
            return null;
        }

        for ($i = 0; $i < $count; $i++) {
            $entry = $ifd_offset + 2 + $i * 12;
            if ($entry + 12 > $len) {
                break;
            }
            if ($u16($entry) === 0x0112) {
                $value = $u16($entry + 8);

                return ($value !== null && $value >= 1 && $value <= 8) ? $value : 1;
            }
        }

        return null;
    }
}
