<?php
declare(strict_types=1);

namespace estuaries_modules\Spaces\Tests;

use estuaries_modules\Spaces\Inventory;
use estuaries_modules\Spaces\Tests\Support\SpacesHarness;
use PHPUnit\Framework\TestCase;

/**
 * Reads of the `spaces` table (estuaries_modules\Spaces\Inventory; task 2 of
 * the build plan, "Access, the inventory and the Manage screen").
 */
final class InventoryTest extends TestCase
{
    use SpacesHarness;

    protected function tearDown(): void
    {
        $this->tearDownSpaces();
    }

    private function inventory(): Inventory
    {
        return new Inventory($this->db);
    }

    public function testAllExcludesDeletedRowsAndOrdersDesksByRoomThenDesk(): void
    {
        $this->setUpSpaces();
        $this->desk('0102', 'B');
        $this->desk('0101', 'B');
        $this->desk('0101', 'A');
        $this->desk('0103', 'A', ['deleted' => 1]);

        $all = $this->inventory()->all('desk');

        self::assertCount(3, $all);
        self::assertSame(
            [['0101', 'A'], ['0101', 'B'], ['0102', 'B']],
            array_map(static fn(array $row): array => [$row['room_number'], $row['desk_number']], $all)
        );
    }

    public function testAllNarrowedToRoomsExcludesDesks(): void
    {
        $this->setUpSpaces();
        $this->desk('0101', 'A');
        $this->room('Board Room');
        $this->room('Annex');

        $rooms = $this->inventory()->all('room');

        self::assertCount(2, $rooms);
        self::assertSame(['Annex', 'Board Room'], array_map(static fn(array $row): string => $row['name'], $rooms));
    }

    public function testGetReturnsARowEvenWhenDeleted(): void
    {
        $this->setUpSpaces();
        $desk = $this->desk('0101', 'A', ['deleted' => 1]);

        $found = $this->inventory()->get($desk['spaces_id']);

        self::assertNotNull($found);
        self::assertSame('0101', $found['room_number']);
    }

    public function testGetAnswersNullForAMissingId(): void
    {
        $this->setUpSpaces();

        self::assertNull($this->inventory()->get(999999));
    }

    public function testLiveRefusesADeletedRow(): void
    {
        $this->setUpSpaces();
        $desk = $this->desk('0101', 'A', ['deleted' => 1]);

        self::assertNull($this->inventory()->live($desk['spaces_id']));
    }

    public function testLiveFindsALiveRow(): void
    {
        $this->setUpSpaces();
        $room = $this->room('Board Room');

        $found = $this->inventory()->live($room['spaces_id']);

        self::assertNotNull($found);
        self::assertSame('Board Room', $found['name']);
    }

    public function testLabelForADeskIsRoomDashDesk(): void
    {
        $this->setUpSpaces();
        $desk = $this->desk('0101', 'A');

        self::assertSame('0101-A', Inventory::label($desk));
    }

    public function testLabelForARoomIsItsName(): void
    {
        $this->setUpSpaces();
        $room = $this->room('Board Room');

        self::assertSame('Board Room', Inventory::label($room));
    }

    public function testAssignedDeskFindsOnlyALiveDeskForThatUser(): void
    {
        $this->setUpSpaces();
        $this->person(50, 'Ada', 'Lovelace');
        $this->desk('0101', 'A', ['user_id' => 50]);
        $this->desk('0102', 'A', ['user_id' => 51, 'deleted' => 1]);

        $assigned = $this->inventory()->assigned_desk(50);

        self::assertNotNull($assigned);
        self::assertSame('0101', $assigned['room_number']);
        self::assertNull($this->inventory()->assigned_desk(51), 'the deleted desk does not count');
    }

    public function testAssignedDeskAnswersNullWhenNobodyIsAssignedThatDesk(): void
    {
        $this->setUpSpaces();
        $this->desk('0101', 'A');

        self::assertNull($this->inventory()->assigned_desk(99));
    }
}
