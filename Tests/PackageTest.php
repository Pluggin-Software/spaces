<?php
declare(strict_types=1);

namespace estuaries_modules\Spaces\Tests;

use estuaries\ModulePackage;
use estuaries_modules\Spaces\Tests\Support\SpacesSchema;
use PHPUnit\Framework\TestCase;
use Tests\Support\Paths;
use Tests\Support\SqliteDB;

/**
 * The module's own packaging: module.json matches config.php, every
 * declared table has exactly one install script, the SQLite mirror of
 * those scripts holds the same columns, and nothing hardcodes Spaces'
 * folder (it must run from web/modules-added/, like every other added
 * module — root CLAUDE.md, "No literal /modules/…/ or /modules-added/…/
 * paths").
 *
 * Modeled on Chat's own Tests/PackageTest.php.
 */
final class PackageTest extends TestCase
{
    private string $moduleDir;

    protected function setUp(): void
    {
        $this->moduleDir = Paths::module('Spaces');
    }

    private function manifest(): array
    {
        return json_decode((string) file_get_contents($this->moduleDir . '/module.json'), true);
    }

    private function config(): array
    {
        $config = null;
        include $this->moduleDir . '/config.php';

        return $config ?? [];
    }

    public function testTheManifestPassesTheStoresCheck(): void
    {
        $result = ModulePackage::validate_manifest($this->manifest());

        self::assertTrue($result['ok']);
        self::assertNull($result['problem']);
        self::assertSame('Spaces', $result['manifest']['name']);
    }

    public function testManifestAndConfigAgreeOnTheVersion(): void
    {
        self::assertSame($this->config()['version_number'], $this->manifest()['version']);
    }

    public function testEveryDeclaredTableHasAnInstallScriptAndNoOther(): void
    {
        $declared = $this->config()['db_tables'] ?? [];

        $onDisk = array_map(
            static fn(string $path): string => basename($path, '.sql'),
            glob($this->moduleDir . '/assets/install/*.sql') ?: []
        );

        self::assertEqualsCanonicalizing($declared, $onDisk);
    }

    public function testTheSqliteSchemaHasTheInstallScriptsColumns(): void
    {
        $db = new SqliteDB();
        SpacesSchema::create($db);

        $problems = [];
        foreach ($this->config()['db_tables'] ?? [] as $table) {
            $sql = (string) file_get_contents($this->moduleDir . "/assets/install/{$table}.sql");

            preg_match_all('/^\s+`?([a-z_]+)`?\s+(int|varchar|tinyint|datetime|date|decimal|enum|text|time)/mi', $sql, $m);
            $fromSql = $m[1];

            $fromSqlite = array_map(
                static fn(array $row): string => (string) $row['name'],
                $db->pdo->query("PRAGMA table_info({$table})")->fetchAll(\PDO::FETCH_ASSOC)
            );

            if ($fromSql !== $fromSqlite) {
                $problems[$table] = [$fromSql, $fromSqlite];
            }
        }

        self::assertSame([], $problems);
    }

    /**
     * Built from parts so this check is never itself a hit, and run over
     * the whole web root (not just Spaces' own folder): the rule is that
     * NOTHING anywhere names Spaces' folder directly — asset URLs are built
     * from $this->modules_folder . '/' . $this->module_name
     * (ModulePackage::hardcoded_paths()'s own job).
     */
    public function testNoHardcodedModulePaths(): void
    {
        self::assertSame([], ModulePackage::hardcoded_paths(Paths::web(), 'Spaces'));
    }
}
