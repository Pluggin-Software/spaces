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

    /**
     * Every table SpacesSchema mirrors from OUTSIDE the module —
     * coreTables()/sourceTables(), never spacesTables() — must not invent
     * a column the real table does not have. install_tables() never
     * ALTERs a table it did not create, so a module reading a column a
     * borrowed table lacks fails silently in production (DB::query()
     * never throws, root CLAUDE.md, "DB does not throw on bad SQL") while
     * a test harness that built that very column itself can never catch
     * it — this is Task 10's own `users.user_email` bug (Fix round 1),
     * generalized to never happen again on any of these 26 tables.
     *
     * The real install SQL is read and parsed directly, independently of
     * SpacesSchema's own create()/sources() (which only ever ADD columns
     * to a SQLite copy of whatever the mirror says — they cannot catch
     * their own mistake).
     *
     * A module-added folder (DeskReservations, AssetManager) is
     * gitignored by the main repository and is not cloned in CI
     * (.github/workflows/ci.yml runs a plain actions/checkout@v4 on this
     * repository alone) — a missing install file there is skipped, not
     * failed, so this test keeps checking every table it can everywhere
     * else, and still fails loudly if NOTHING could be checked at all.
     *
     * meetings/meeting_occurrences are allowed two columns neither has on
     * the real table today: room_spaces_id and spaces_booking_id arrive
     * with Meetings 1.5.0 (Task 16, once rooms move to Spaces) — that is
     * the one place this mirror is deliberately ahead of the real schema,
     * and SpacesSchema's own doc comment says so.
     */
    public function testBorrowedTablesMayNotInventAColumn(): void
    {
        $db = new SqliteDB();
        SpacesSchema::create($db);
        SpacesSchema::sources($db);

        $checked  = 0;
        $skipped  = [];
        $problems = [];

        foreach ($this->borrowedTables() as $table => $relativePath) {
            $file = Paths::web() . $relativePath;

            if (!is_file($file)) {
                $skipped[] = $table;

                continue;
            }

            $real    = $this->columnsFromCreateTable((string) file_get_contents($file));
            $allowed = array_map('strtolower', self::ALLOWED_EXTRA_COLUMNS[$table] ?? []);
            $mirror  = array_map(
                static fn(array $row): string => strtolower((string) $row['name']),
                $db->pdo->query("PRAGMA table_info({$table})")->fetchAll(\PDO::FETCH_ASSOC)
            );

            $checked++;
            $invented = array_values(array_diff($mirror, $real, $allowed));

            if ($invented !== []) {
                $problems[$table] = $invented;
            }
        }

        self::assertGreaterThan(
            0,
            $checked,
            'no borrowed table had a real install file to check against — '
            . (implode(', ', $skipped) ?: 'nothing was even on the list')
        );
        self::assertSame([], $problems, 'a mirrored table invented a column the real install SQL does not have');
    }

    /** table => its real install SQL file, relative to web/. */
    private function borrowedTables(): array
    {
        return [
            'users'                     => '/core/assets/install/users.sql',
            'user_registry'             => '/core/assets/install/user_registry.sql',
            'users_external'            => '/core/assets/install/users_external.sql',
            'user_roles'                => '/core/assets/install/user_roles.sql',
            'user_roles_lu'             => '/core/assets/install/user_roles_lu.sql',
            'core_settings'             => '/core/assets/install/core_settings.sql',
            'core_pages'                => '/core/assets/install/core_pages.sql',
            'core_redirects'            => '/core/assets/install/core_redirects.sql',
            'core_nav_items'            => '/core/assets/install/core_nav_items.sql',
            'core_modules'              => '/core/assets/install/core_modules.sql',
            'core_quicklinks'           => '/core/assets/install/core_quicklinks.sql',
            'core_quicklinks_hidden'    => '/core/assets/install/core_quicklinks_hidden.sql',
            'core_quicklinks_mine'      => '/core/assets/install/core_quicklinks_mine.sql',
            'core_files'                => '/core/assets/install/core_files.sql',
            'core_logger'               => '/core/assets/install/core_logger.sql',
            'Dashboard'                 => '/core/modules/Dashboard/assets/install/Dashboard.sql',
            'Dashboard_widgets'         => '/core/modules/Dashboard/assets/install/Dashboard_widgets.sql',
            'DeskReservations'          => '/modules-added/DeskReservations/assets/install/DeskReservations.sql',
            'DeskReservations_desks'    => '/modules-added/DeskReservations/assets/install/DeskReservations_desks.sql',
            'DeskReservations_offsite'  => '/modules-added/DeskReservations/assets/install/DeskReservations_offsite.sql',
            'Deskreservations_holidays' => '/modules-added/DeskReservations/assets/install/Deskreservations_holidays.sql',
            'asset_types'               => '/modules-added/AssetManager/assets/install/asset_types.sql',
            'assets'                    => '/modules-added/AssetManager/assets/install/assets.sql',
            'asset_checkout'            => '/modules-added/AssetManager/assets/install/asset_checkout.sql',
            'meetings'                  => '/modules/Meetings/assets/install/meetings.sql',
            'meeting_occurrences'       => '/modules/Meetings/assets/install/meeting_occurrences.sql',
        ];
    }

    /** A column a mirror may carry that its real table does not have yet — a schema this build is deliberately ahead of. */
    private const ALLOWED_EXTRA_COLUMNS = [
        'meetings'            => ['room_spaces_id', 'spaces_booking_id'],
        'meeting_occurrences' => ['room_spaces_id', 'spaces_booking_id'],
    ];

    /**
     * Every column name a `CREATE TABLE (...)` statement declares, lower
     * cased, in order — generic to any column type (unlike the keyword
     * list testTheSqliteSchemaHasTheInstallScriptsColumns() matches
     * against, which would silently miss a `longtext`, a `year` or a
     * `boolean` column and read it as "invented"). A top-level comma
     * (outside any parens — an enum's own value list nests safely) splits
     * one column from the next; `primary key`/`unique`/`constraint`/
     * `key`/`foreign`/`index`/`check` on their own are table-level
     * clauses, not columns, and are skipped.
     *
     * Quoted string literals (a column's own `comment '…'`, a `default
     * '…'`) are stripped first — MySQL escapes an embedded quote by
     * doubling it ('it''s') — and `-- …` line comments second, in that
     * order: a line comment can hold a lone apostrophe of its own ("a
     * page's URL", core_pages.sql) that would otherwise look like an
     * opening quote and pair up with a real column's comment far below
     * it, erasing every column in between.
     */
    private function columnsFromCreateTable(string $sql): array
    {
        if (!preg_match('/create\s+table\s+[`"]?[a-zA-Z0-9_]+[`"]?\s*\(/i', $sql, $m, PREG_OFFSET_CAPTURE)) {
            return [];
        }

        $openPos = $m[0][1] + strlen($m[0][0]) - 1;
        $depth   = 0;
        $end     = null;
        $len     = strlen($sql);

        for ($i = $openPos; $i < $len; $i++) {
            if ($sql[$i] === '(') {
                $depth++;
            } elseif ($sql[$i] === ')') {
                $depth--;
                if ($depth === 0) {
                    $end = $i;

                    break;
                }
            }
        }

        if ($end === null) {
            return [];
        }

        $body = substr($sql, $openPos + 1, $end - $openPos - 1);
        $body = preg_replace('/--[^\n]*/', '', $body);
        $body = preg_replace("/'(?:''|[^'])*'/s", '', (string) $body);

        $columns = [];
        $depth   = 0;
        $current = '';

        foreach (str_split((string) $body) as $ch) {
            if ($ch === '(') {
                $depth++;
            } elseif ($ch === ')') {
                $depth--;
            }

            if ($ch === ',' && $depth === 0) {
                $this->captureColumn($current, $columns);
                $current = '';
            } else {
                $current .= $ch;
            }
        }
        $this->captureColumn($current, $columns);

        return $columns;
    }

    private function captureColumn(string $piece, array &$columns): void
    {
        $piece = trim($piece);
        if ($piece === '' || !preg_match('/^[`"]?([a-zA-Z_][a-zA-Z0-9_]*)[`"]?\s/', $piece, $m)) {
            return;
        }

        $first = strtolower($m[1]);
        if (in_array($first, ['primary', 'unique', 'constraint', 'key', 'foreign', 'index', 'check'], true)) {
            return;
        }

        $columns[] = $first;
    }
}
