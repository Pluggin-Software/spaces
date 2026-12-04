<?php
declare(strict_types=1);

namespace estuaries_modules\Spaces\Tests;

use estuaries_modules\Spaces\Tests\Support\SpacesHarness;
use PHPUnit\Framework\TestCase;

/**
 * The tab bar every Spaces tab shares (Desks, Rooms, My bookings).
 *
 * The admin buttons used to live in each screen's own template, so Settings
 * and Holidays were on Desks only, Reports on none, and a site with no desks
 * (which opens on Rooms) could not reach Settings at all. One bar, drawn by
 * tabs_nav(), now carries them on every tab.
 */
final class TabBarTest extends TestCase
{
    use SpacesHarness;

    protected function tearDown(): void
    {
        $this->tearDownSpaces();
    }

    /** @return array<string,string> */
    private function screens(): array
    {
        return [
            'rooms' => $this->spaces->rout_rooms(),
            'mine'  => $this->spaces->rout_mine(),
            'index' => $this->spaces->rout_index(),
        ];
    }

    public function testAnAdminReachesEveryToolFromEveryTab(): void
    {
        $this->setUpSpaces(28, [3, 900]);
        $this->person(28, 'Kevin', 'Bruce');
        $this->desk('0101', 'A');

        foreach ($this->screens() as $screen => $out) {
            foreach (['manage', 'holidays', 'approvals', 'reports', 'settings'] as $route) {
                self::assertStringContainsString('href="/apps/spaces/m~/' . $route . '"', $out, "$screen has $route");
            }
        }
    }

    public function testAnApproverGetsApprovalsAndNothingElse(): void
    {
        $this->setUpSpaces(28, [3, 901, 902]);
        $this->person(28, 'Kevin', 'Bruce');

        $out = $this->spaces->rout_rooms();

        self::assertStringContainsString('href="/apps/spaces/m~/approvals"', $out);
        foreach (['manage', 'holidays', 'settings'] as $route) {
            self::assertStringNotContainsString('href="/apps/spaces/m~/' . $route . '"', $out, $route);
        }
    }

    public function testSomeoneWhoOnlyBooksSeesNoTools(): void
    {
        $this->setUpSpaces(28, [3, 901]);
        $this->person(28, 'Kevin', 'Bruce');

        self::assertStringNotContainsString('es_sp_tools', $this->spaces->rout_rooms());
    }

    /** With no desks the Desks tab would only lead back to Rooms. */
    public function testThereIsNoDesksTabUntilThereIsADesk(): void
    {
        $this->setUpSpaces(28, [3, 900]);
        $this->person(28, 'Kevin', 'Bruce');

        self::assertStringNotContainsString('</i> Desks</a>', $this->spaces->rout_rooms());

        $this->desk('0101', 'A');

        self::assertStringContainsString('</i> Desks</a>', $this->spaces->rout_rooms());
    }
}
