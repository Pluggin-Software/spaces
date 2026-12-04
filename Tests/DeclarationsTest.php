<?php
declare(strict_types=1);

namespace estuaries_modules\Spaces\Tests;

use PHPUnit\Framework\TestCase;

/**
 * What Spaces' config.php declares to Achievements: the desk_lead_days fact
 * and the Camper badge built on it, moved from Desk Reservations (1.16.1,
 * which still carries the same declarations word for word until Task 19
 * removes them). The keys stay the same on purpose — an award already
 * earned must keep pointing at a live definition.
 */
final class DeclarationsTest extends TestCase
{
    private static function config(): array
    {
        $config = null;
        include dirname(__DIR__) . '/config.php';

        return $config;
    }

    private static function statsWith(int $leadDays): array
    {
        return ['facts' => ['desk_lead_days' => $leadDays]];
    }

    private static function camper(): array
    {
        return self::config()['badges']['camper'] ?? [];
    }

    public function testTheDeskLeadDaysFactIsDeclared(): void
    {
        $fact = self::config()['facts']['desk_lead_days'] ?? [];

        self::assertSame('spaces_bookings', $fact['table'] ?? null);
        self::assertSame('user_id', $fact['user'] ?? null);
        self::assertSame('MAX', $fact['agg'] ?? null);
        //Room bookings share this table; only a live desk day counts.
        self::assertSame('slot_key IS NOT NULL', $fact['where'] ?? null);
    }

    /**
     * Calibrated, not invented — the rule badges.php states. 180 days is a
     * real target: measured over 5,324 reservations on 2026-08-31, three
     * people were already past it and the furthest anyone had booked was
     * 281. A year would be a badge nobody ever earns, which is why
     * badges.php cut its eleventh.
     */
    public function testCamperIsEarnedAtSixMonthsAndNotADayBefore(): void
    {
        $camper = self::camper();

        self::assertNotSame([], $camper, 'Camper is not declared');
        self::assertSame(180, $camper['threshold']);

        self::assertFalse(($camper['test'])(self::statsWith(179)));
        self::assertTrue(($camper['test'])(self::statsWith(180)));
        self::assertTrue(($camper['test'])(self::statsWith(281)), 'the furthest anyone has actually booked');
    }

    public function testCamperReportsProgressTowardsTheBar(): void
    {
        self::assertSame(210, (self::camper()['progress'])(self::statsWith(210)));
    }

    /**
     * The badge must survive a stats array that has no 'facts' key at all.
     * stats() always sends one, but a badge test is called from four render
     * paths and an undefined index is echoed into whichever response is
     * being assembled — which on an AJAX write breaks the JSON.
     */
    public function testCamperSurvivesAStatsArrayWithNoFactsAtAll(): void
    {
        $camper = self::camper();

        self::assertFalse(($camper['test'])([]));
        self::assertSame(0, ($camper['progress'])([]));
    }
}
