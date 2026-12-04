<?php
declare(strict_types=1);

namespace estuaries_modules\Spaces\Tests;

use estuaries_modules\Spaces\FloorPlan;
use PHPUnit\Framework\TestCase;

/**
 * FloorPlan's rules (moved from Desk Reservations 1.16.1): desk and room
 * labels, the rows a set of placed desks reads as, the plain-text version of
 * the plan (rooms after the desks), and cleaning a posted layout down to
 * something safe to store.
 */
final class FloorPlanTest extends TestCase
{
    public function testALabelIsRoomAndDesk(): void
    {
        self::assertSame(['text' => '110c', 'long' => false], FloorPlan::label('110', 'c'));
    }

    public function testAWordDeskNumberIsTheLabel(): void
    {
        self::assertSame(['text' => 'Reception', 'long' => true], FloorPlan::label('100', 'Reception'));
        self::assertSame(['text' => 'Nook', 'long' => false], FloorPlan::label('2', 'Nook'));
    }

    public function testLengthIsCountedInCharactersNotBytes(): void
    {
        self::assertSame(['text' => '1Ré', 'long' => false], FloorPlan::label('1', 'Ré'));
        self::assertSame(['text' => 'Café', 'long' => false], FloorPlan::label('1', 'Café'));
    }

    public function testARoomsLabelIsItsName(): void
    {
        self::assertSame(['text' => 'Board Room', 'long' => true], FloorPlan::room_label(' Board Room '));
        self::assertSame(['text' => 'Den', 'long' => false], FloorPlan::room_label('Den'));
    }

    public function testRowsGroupByOverlapAndReadLeftToRight(): void
    {
        $d = fn ($id, $x, $y, $h = 10) => ['id' => $id, 'label' => "D{$id}", 'x' => $x, 'y' => $y, 'w' => 8, 'h' => $h];
        $rows = FloorPlan::rows([$d(1, 50, 2), $d(2, 10, 5), $d(3, 30, 40), $d(4, 5, 45)]);
        self::assertSame([[2, 1], [4, 3]], array_map(fn ($r) => array_column($r, 'id'), $rows));
    }

    public function testTextNamesRowsThenUnplaced(): void
    {
        $d = fn ($id, $x, $y) => ['id' => $id, 'label' => "D{$id}", 'x' => $x, 'y' => $y, 'w' => 8, 'h' => 10];
        self::assertSame(
            "Row 1, from left: D2, D1.\nRow 2, from left: D3.\nNot on the plan: D9.",
            FloorPlan::text([$d(1, 50, 2), $d(2, 10, 5), $d(3, 30, 40)], ['D9'])
        );
        self::assertSame('', FloorPlan::text([], []));
        self::assertSame('Not on the plan: D9.', FloorPlan::text([], ['D9']));
    }

    public function testTextNamesRoomsAfterTheDesksAndBeforeTheUnplaced(): void
    {
        $d = fn ($id, $x, $y) => ['id' => $id, 'label' => "D{$id}", 'x' => $x, 'y' => $y, 'w' => 8, 'h' => 10];
        self::assertSame(
            "Row 1, from left: D1.\nRooms: Board Room, Chesapeake Room.\nNot on the plan: D9, Den.",
            FloorPlan::text([$d(1, 50, 2)], ['D9', 'Den'], ['Board Room', 'Chesapeake Room'])
        );
        self::assertSame('Rooms: Board Room.', FloorPlan::text([], [], ['Board Room']));
    }

    public function testUnplacedLineIsBlankWithNothingUnplaced(): void
    {
        self::assertSame('', FloorPlan::unplaced_line([]));
    }

    public function testUnplacedLineNamesEveryUnplacedDesk(): void
    {
        self::assertSame('Not on the plan: D1, D2.', FloorPlan::unplaced_line(['D1', 'D2']));
    }

    /** Rooms are spaces like desks: one id list, the same clamping. */
    public function testCleanTakesRoomIdsAsWellAsDesks(): void
    {
        $out = FloorPlan::clean([
            '10' => ['x' => 20, 'y' => 20, 'w' => 30, 'h' => 20],
            '11' => ['x' => 1, 'y' => 1, 'w' => 8, 'h' => 8],
        ], [1, 10]);
        self::assertSame([10 => ['x' => 20.0, 'y' => 20.0, 'w' => 30.0, 'h' => 20.0]], $out);
    }

    public function testCleanKeepsLiveDesksInsideThePlan(): void
    {
        $out = FloorPlan::clean([
            '1' => ['x' => 98, 'y' => -4, 'w' => 8, 'h' => 80],
            '2' => null,
            '3' => ['x' => 1, 'y' => 1, 'w' => 1, 'h' => 1],
            '7' => ['x' => 1, 'y' => 1, 'w' => 8, 'h' => 8],
            '4' => ['x' => 'a', 'y' => 1, 'w' => 8, 'h' => 8],
            '5' => ['x' => 1, 'y' => 1, 'w' => 8],
        ], [1, 2, 3, 4, 5]);
        self::assertSame([
            1 => ['x' => 92.0, 'y' => 0.0, 'w' => 8.0, 'h' => 50.0],
            2 => null,
            3 => ['x' => 1.0, 'y' => 1.0, 'w' => 2.0, 'h' => 2.0],
        ], $out);
    }

    /* -------------------------------------------------------- jpeg_orientation */

    public function testOrientationFromLittleEndianExif(): void
    {
        $jpeg = $this->jpegWithExif($this->exifApp1(6, 'II'));
        self::assertSame(6, FloorPlan::jpeg_orientation($jpeg));
    }

    public function testOrientationFromBigEndianExif(): void
    {
        $jpeg = $this->jpegWithExif($this->exifApp1(6, 'MM'));
        self::assertSame(6, FloorPlan::jpeg_orientation($jpeg));
    }

    public function testOrientationOneWhenTheTagSaysOne(): void
    {
        $jpeg = $this->jpegWithExif($this->exifApp1(1, 'II'));
        self::assertSame(1, FloorPlan::jpeg_orientation($jpeg));
    }

    public function testOrientationOneWhenThereIsNoExifAtAll(): void
    {
        //SOI, then a DQT marker (no APP1) carrying two bytes, then EOI
        $jpeg = "\xFF\xD8\xFF\xDB" . pack('n', 4) . "\x00\x00" . "\xFF\xD9";
        self::assertSame(1, FloorPlan::jpeg_orientation($jpeg));
    }

    public function testOrientationOneWhenNotAJpegAtAll(): void
    {
        self::assertSame(1, FloorPlan::jpeg_orientation('not a jpeg at all'));
        self::assertSame(1, FloorPlan::jpeg_orientation(''));
        self::assertSame(1, FloorPlan::jpeg_orientation('x'));
    }

    public function testOrientationOneWhenTheBytesAreTruncated(): void
    {
        $jpeg = $this->jpegWithExif($this->exifApp1(6, 'II'));
        self::assertSame(1, FloorPlan::jpeg_orientation(substr($jpeg, 0, 10)));
        self::assertSame(1, FloorPlan::jpeg_orientation(substr($jpeg, 0, 2)));
    }

    /* ------------------------------------------------------------ image_ratio */

    public function testRatioSwapsWidthAndHeightForARotatedOrientation(): void
    {
        $sideways = $this->jpegWithExif($this->exifApp1(6, 'II'));
        self::assertSame(1.5, FloorPlan::image_ratio($sideways, 30, 20), 'width and height swap: 30/20');

        $upright = $this->jpegWithExif($this->exifApp1(1, 'II'));
        self::assertSame(0.6667, FloorPlan::image_ratio($upright, 30, 20));
    }

    public function testRatioOfAPngIsUntouched(): void
    {
        self::assertSame(0.5, FloorPlan::image_ratio("\x89PNG\r\n\x1a\n", 20, 10));
    }

    /** Minimal hand-built JPEG bytes: SOI, one APP1 Exif segment, EOI. No real photo. */
    private function jpegWithExif(string $app1Payload): string
    {
        $app1 = "\xFF\xE1" . pack('n', strlen($app1Payload) + 2) . $app1Payload;

        return "\xFF\xD8" . $app1 . "\xFF\xD9";
    }

    /** An APP1 segment's bytes: "Exif\0\0" then a one-entry TIFF IFD0 holding Orientation. */
    private function exifApp1(int $orientation, string $byteOrder): string
    {
        $u16 = fn (int $v): string => $byteOrder === 'II' ? pack('v', $v) : pack('n', $v);
        $u32 = fn (int $v): string => $byteOrder === 'II' ? pack('V', $v) : pack('N', $v);

        $tiff = $byteOrder
            . $u16(0x002A)      // TIFF magic
            . $u32(8)           // offset to IFD0: right after this 8-byte header
            . $u16(1)           // IFD0: one entry
            . $u16(0x0112)      // tag: Orientation
            . $u16(3)           // type: SHORT
            . $u32(1)           // count: 1
            . $u16($orientation) . "\x00\x00" // value, left-justified in the 4-byte field
            . $u32(0);          // next IFD offset: none

        return "Exif\0\0" . $tiff;
    }
}
