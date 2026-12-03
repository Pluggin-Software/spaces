<?php
declare(strict_types=1);

namespace estuaries_modules\Spaces\Tests;

use estuaries_modules\Spaces\OffSite;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Paths;
use Tests\Support\SqliteDB;
use estuaries_modules\Spaces\Tests\Support\SpacesSchema;

/**
 * Off-Site's storage and rules (moved from Desk Reservations 1.14.0): one
 * entry per person per day, where they are, and their desk hours when they
 * also have a desk that day. Spec
 * docs/superpowers/specs/2026-11-20-desk-reservations-offsite-design.md.
 *
 * Desk Reservations pinned these as statements against FakeDB; here they
 * run against spaces_offsite in SQLite and the rows are what is pinned.
 */
final class OffSiteTest extends TestCase
{
    private SqliteDB $db;

    private ?array $saved_session = null;

    protected function setUp(): void
    {
        $this->saved_session = $_SESSION ?? [];
        $this->db = new SqliteDB();
        SpacesSchema::create($this->db);
    }

    protected function tearDown(): void
    {
        $_SESSION = $this->saved_session ?? [];
    }

    public function testAPlaceIsTrimmedCollapsedAndCapped(): void
    {
        self::assertSame('Horn Point Lab', OffSite::clean_location("  Horn   Point\n Lab "));
        self::assertSame(120, mb_strlen(OffSite::clean_location(str_repeat('é', 200))));
        self::assertSame('', OffSite::clean_location("  \t "));
    }

    public static function times(): array
    {
        return [
            'HH:MM'    => ['13:00', '13:00'],
            'HH:MM:SS' => ['08:30:00', '08:30'],
            'spaces'   => [' 09:15 ', '09:15'],
            'no hour'  => ['24:00', null],
            'words'    => ['noon', null],
            'empty'    => ['', null],
            'null'     => [null, null],
            'newline'  => ["13:00\n", null],
        ];
    }

    #[DataProvider('times')]
    public function testATimeIsHoursAndMinutesOrNothing(?string $in, ?string $out): void
    {
        self::assertSame($out, OffSite::time_value($in));
    }

    public function testDeskHoursNeedBothTimesWithFromFirst(): void
    {
        self::assertNull(OffSite::hours_problem('08:00', '17:00'));
        self::assertNull(OffSite::hours_problem('13:00:00', '16:30:00'));
        self::assertStringContainsString('from and a to', (string) OffSite::hours_problem('08:00', null));
        self::assertStringContainsString('from and a to', (string) OffSite::hours_problem('', '17:00'));
        self::assertStringContainsString('earlier', (string) OffSite::hours_problem('17:00', '08:00'));
        self::assertStringContainsString('earlier', (string) OffSite::hours_problem('09:00', '09:00'));
    }

    public function testHoursReadShortInTheGridAndInFullWhenSpoken(): void
    {
        self::assertSame('1–4:30', OffSite::hours_short('13:00', '16:30'));
        self::assertSame('8–5', OffSite::hours_short('08:00', '17:00'));
        self::assertSame('12–12:30', OffSite::hours_short('12:00', '12:30'));
        self::assertSame('1:00 PM to 4:30 PM', OffSite::hours_long('13:00', '16:30'));
    }

    public function testANewEntryIsInserted(): void
    {
        $day = $this->day(1);

        self::assertTrue((new OffSite($this->db))->save(7, 7, $day, 'Horn Point Lab', null, null));

        self::assertSame(
            [['user_id' => 7, 'submitter_user_id' => 7, 'date' => $day, 'location' => 'Horn Point Lab', 'desk_from' => null, 'desk_to' => null, 'deleted' => 0]],
            $this->entries()
        );
    }

    public function testSavingAgainUpdatesTheRowAndRevivesARemovedOne(): void
    {
        $day = $this->day(1);
        $off = new OffSite($this->db);
        $off->save(7, 7, $day, 'Horn Point Lab', null, null);
        $off->remove(7, $day);

        self::assertTrue($off->save(7, 2, $day, 'Annapolis', '13:00', '16:30'));

        self::assertSame(
            [['user_id' => 7, 'submitter_user_id' => 2, 'date' => $day, 'location' => 'Annapolis', 'desk_from' => '13:00', 'desk_to' => '16:30', 'deleted' => 0]],
            $this->entries(),
            'one row: updated and revived, not a second one'
        );
    }

    public function testRemovingIsSoftAndClearsTheHours(): void
    {
        $day = $this->day(1);
        $off = new OffSite($this->db);
        $off->save(7, 7, $day, 'Annapolis', '13:00', '16:30');

        self::assertTrue($off->remove(7, $day));

        self::assertSame(
            [['user_id' => 7, 'submitter_user_id' => 7, 'date' => $day, 'location' => 'Annapolis', 'desk_from' => null, 'desk_to' => null, 'deleted' => 1]],
            $this->entries()
        );
    }

    public function testDeskHoursAreWrittenOntoTheLiveEntryOnly(): void
    {
        $off = new OffSite($this->db);
        $off->save(7, 7, $this->day(1), 'Annapolis', null, null);
        $off->save(8, 8, $this->day(1), 'Horn Point Lab', null, null);
        $off->remove(8, $this->day(1));

        $off->set_desk_hours(7, $this->day(1), '13:00', '16:30');
        $off->set_desk_hours(8, $this->day(1), '13:00', '16:30');

        self::assertSame(
            [['user_id' => 7, 'desk_from' => '13:00', 'desk_to' => '16:30'], ['user_id' => 8, 'desk_from' => null, 'desk_to' => null]],
            array_map(static fn (array $r): array => ['user_id' => $r['user_id'], 'desk_from' => $r['desk_from'], 'desk_to' => $r['desk_to']], $this->entries())
        );
    }

    public function testTheWeekIsKeyedByDateThenPerson(): void
    {
        $off = new OffSite($this->db);
        $off->save(3, 3, $this->day(1), 'Horn Point Lab', null, null);
        $off->save(7, 7, $this->day(2), 'Annapolis', '13:00:00', '16:30:00');
        $off->save(9, 9, $this->day(9), 'Too late', null, null);

        $week = $off->week($this->day(1), $this->day(5));

        self::assertSame(['user_id' => 7, 'location' => 'Annapolis', 'desk_from' => '13:00', 'desk_to' => '16:30'], $week[$this->day(2)][7]);
        self::assertSame(['user_id' => 3, 'location' => 'Horn Point Lab', 'desk_from' => null, 'desk_to' => null], $week[$this->day(1)][3]);
        self::assertSame([$this->day(1), $this->day(2)], array_keys($week));
    }

    public function testARemovedEntryIsNotAnEntry(): void
    {
        $off = new OffSite($this->db);
        $off->save(7, 7, $this->day(1), 'Annapolis', null, null);
        $off->remove(7, $this->day(1));

        self::assertNull($off->entry(7, $this->day(1)));
        self::assertNull($off->entry(7, $this->day(2)), 'nor is no entry at all');
    }

    public function testRecentPlacesAreDistinctNewestFirstAndCapped(): void
    {
        $off = new OffSite($this->db);
        $places = ['Horn Point Lab', 'Annapolis', 'Horn Point Lab', 'Solomons', 'Cambridge', 'Easton', 'Baltimore', 'Annapolis'];
        foreach ($places as $i => $place) {
            $off->save(7, 7, $this->day($i + 1), $place, null, null);
        }
        $off->save(8, 8, $this->day(1), 'Someone else\'s', null, null);

        self::assertSame(['Annapolis', 'Baltimore', 'Easton', 'Cambridge', 'Solomons'], $off->recent_places(7));
    }

    public function testUpcomingIsTodayOnwardSoonestFirstAndCapped(): void
    {
        $off = new OffSite($this->db);
        $off->save(7, 7, $this->day(-1), 'Yesterday', null, null);
        $off->save(7, 7, $this->day(3), 'Horn Point Lab', null, null);
        $off->save(7, 7, $this->day(1), 'Annapolis', null, null);
        $off->save(7, 7, $this->day(2), 'Removed', null, null);
        $off->remove(7, $this->day(2));
        $off->save(7, 7, $this->day(4), 'Past the cap', null, null);

        self::assertSame(
            [['date' => $this->day(1), 'location' => 'Annapolis'], ['date' => $this->day(3), 'location' => 'Horn Point Lab']],
            $off->upcoming(7, $this->day(0), 2)
        );
    }

    public function testTheInstallScriptAndConfigAgree(): void
    {
        $sql = (string) file_get_contents(Paths::module('Spaces') . '/assets/install/spaces_offsite.sql');
        self::assertStringContainsString('create table spaces_offsite', $sql);
        self::assertStringContainsString('unique (user_id, `date`)', $sql);
        self::assertMatchesRegularExpression('/\blocation\s+varchar\(120\)/', $sql);
        self::assertSame(120, OffSite::MAX_LOCATION, 'the column holds what clean_location() keeps');

        $config = null;
        include Paths::module('Spaces') . '/config.php';
        self::assertContains('spaces_offsite', $config['db_tables']);
    }

    /* ------------------------------------------------------------- helpers */

    /** Today plus $n days, Y-m-d — never a named date. */
    private function day(int $n): string
    {
        return date('Y-m-d', strtotime(($n >= 0 ? '+' : '') . $n . ' days'));
    }

    /** @return list<array<string,mixed>> */
    private function entries(): array
    {
        return $this->db->select(
            'SELECT user_id, submitter_user_id, date, location, desk_from, desk_to, deleted FROM spaces_offsite ORDER BY spaces_offsite_id'
        ) ?: [];
    }
}
