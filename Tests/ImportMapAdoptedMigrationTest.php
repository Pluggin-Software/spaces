<?php
declare(strict_types=1);

namespace estuaries_modules\Spaces\Tests;

use PHPUnit\Framework\TestCase;
use Tests\Support\FakeDB;
use Tests\Support\Paths;

require_once Paths::module('Spaces') . '/updates.php';

/**
 * Fix round 1, finding I3(a): spaces_import_map.adopted — a NEW migration
 * key (never 1.0.0.1, which has already run everywhere Spaces is
 * installed), re-runnable (column_exists() asked first), on the module's
 * trusted connection (install_script()), never DB::query().
 */
final class ImportMapAdoptedMigrationTest extends TestCase
{
    private function module(FakeDB $db): object
    {
        return new class($db) {
            public function __construct(public FakeDB $db) {}
        };
    }

    public function testTheKeyNamesItsFunction(): void
    {
        $updates = [];
        require Paths::module('Spaces') . '/updates.php';

        self::assertSame(
            ['__run_update_function__' => 'spaces_1_0_0_2_add_import_map_adopted_column'],
            $updates['1.0.0.2']
        );
        self::assertTrue(function_exists('spaces_1_0_0_2_add_import_map_adopted_column'));
        // 1.0.0.1 already ran everywhere Spaces is installed — it must never be touched again.
        self::assertArrayHasKey('1.0.0.1', $updates);
    }

    public function testADatabaseMissingTheColumnGetsIt(): void
    {
        $db = new FakeDB();
        $db->columnExists('spaces_import_map', 'adopted', false);

        $result = spaces_1_0_0_2_add_import_map_adopted_column($this->module($db));

        $scripts = implode("\n", array_column($db->callsTo('install_script'), 'query'));
        self::assertStringContainsString('ALTER TABLE spaces_import_map', $scripts);
        self::assertStringContainsString('ADD COLUMN adopted', $scripts);
        self::assertStringContainsString('added', $result);
    }

    public function testADatabaseThatAlreadyHasTheColumnIsLeftAlone(): void
    {
        $db = new FakeDB();
        $db->columnExists('spaces_import_map', 'adopted', true);

        $result = spaces_1_0_0_2_add_import_map_adopted_column($this->module($db));

        self::assertSame([], $db->callsTo('install_script'), 'a column already there must never be ALTERed again');
        self::assertStringContainsString('already exists', $result);
    }
}
