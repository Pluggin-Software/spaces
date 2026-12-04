<?php
declare(strict_types=1);

namespace estuaries_modules\Spaces\Tests;

use estuaries\Core;
use estuaries_modules\Spaces\Spaces;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Tests\Support\Paths;

/**
 * The Spaces user guide, moved from Desk Reservations' own
 * Tests/UserGuideTest.php (1.16.1) and Checkout's approver section, with a
 * rooms section of its own.
 *
 * Mailed in the welcome email, split by role: everyone gets the everyday
 * sections (paths, the Desks tab, the Rooms tab — rooms are nobody's
 * admin-only privilege), a [Spaces] Approver or an admin also gets
 * approving overnight bookings, and a [Spaces] Admin also gets managing the
 * desks and rooms, holidays, settings and reports. Pins who gets what by
 * heading, so a renamed or dropped section fails here, and pins the links,
 * which in an email must be absolute and must be the addresses the site
 * really answers on.
 */
#[AllowMockObjectsWithoutExpectations]
final class UserGuideTest extends TestCase
{
    private const EVERYONE = [
        'Finding your way',
        'Booking a desk',
        'Reading the table',
        'The floor plan',
        'Your upcoming bookings',
        'Off-site',
        'Booking for someone else',
        'Assigned desks',
        'On a phone, by keyboard, or with a screen reader',
        'Booking a room',
        'Guests',
        'My bookings',
    ];

    private const APPROVER = ['Approving overnight bookings'];

    private const ADMIN = ['Managing the desks and rooms', 'Holidays', 'Settings', 'Reports'];

    private function guide(array $roles): string
    {
        $core = $this->createStub(Core::class);
        $core->full_base_web_url = 'https://intranet.example.org';
        $core->reserved_url_words = ['module_marker' => 'm~'];

        $module = (new ReflectionClass(Spaces::class))->newInstanceWithoutConstructor();
        $module->core = $core;
        (new \ReflectionProperty($module, 'url_up_to_module'))->setValue($module, '/apps/spaces/m~');
        $module->module_path = Paths::module('Spaces');

        return $module->guide_html($roles);
    }

    private function headings(string $html): array
    {
        preg_match_all('#<h3[^>]*>(.*?)</h3>#s', $html, $m);

        return array_map(fn ($h) => trim(html_entity_decode(strip_tags($h))), $m[1]);
    }

    public function testEveryoneGetsTheEverydaySections(): void
    {
        $this->assertSame(self::EVERYONE, $this->headings($this->guide(['[Spaces] User'])));
    }

    public function testAnApproverGetsTheApprovalsSection(): void
    {
        $this->assertSame(
            array_merge(self::EVERYONE, self::APPROVER),
            $this->headings($this->guide(['[Spaces] Approver']))
        );
    }

    /** An admin approves too (Concerns\Guide::GUIDE_SECTIONS), so gets both the approver and the admin sections. */
    public function testAnAdminAlsoGetsApprovingAndManagingSections(): void
    {
        $this->assertSame(
            array_merge(self::EVERYONE, self::APPROVER, self::ADMIN),
            $this->headings($this->guide(['[Spaces] Admin']))
        );
    }

    /** No roles is the preview: the whole document. */
    public function testThePreviewIsTheWholeGuide(): void
    {
        $this->assertSame(
            array_merge(self::EVERYONE, self::APPROVER, self::ADMIN),
            $this->headings($this->guide([]))
        );
    }

    /**
     * Booking a room is not gated by any role (Concerns\Guide::
     * GUIDE_SECTIONS's 'rooms' entry carries no role, same as 'paths' and
     * 'user'), so it belongs in every guide regardless of which other
     * role-specific sections a recipient does or does not get.
     */
    public function testRoomsAreInEveryonesGuide(): void
    {
        foreach ([['[Spaces] User'], ['[Spaces] Approver'], ['[Spaces] Admin'], []] as $roles) {
            $this->assertContains('Booking a room', $this->headings($this->guide($roles)), implode(',', $roles) ?: 'preview');
        }
    }

    /**
     * The booking page without the module marker, the admin and approver
     * screens with it: the addresses the site answers on, absolute because
     * mail clients resolve a relative link against nothing useful.
     */
    public function testTheLinksAreTheRealAbsoluteAddresses(): void
    {
        $html = $this->guide([]);

        $this->assertStringContainsString('<a href="https&#x3A;&#x2F;&#x2F;intranet.example.org&#x2F;apps&#x2F;spaces">https://intranet.example.org/apps/spaces</a>', $html);
        $this->assertStringContainsString('https://intranet.example.org/apps/spaces/m~/manage</a>', $html);
        $this->assertStringContainsString('https://intranet.example.org/apps/spaces/m~/holidays</a>', $html);
        $this->assertStringContainsString('https://intranet.example.org/apps/spaces/m~/settings</a>', $html);
        $this->assertStringContainsString('https://intranet.example.org/apps/spaces/m~/approvals</a>', $html);
        $this->assertStringContainsString('https://intranet.example.org/apps/spaces/m~/rooms</a>', $html);
        $this->assertDoesNotMatchRegularExpression('/href="(?!https|&#x)/', $html, 'no relative links in an email');
    }

    /** An admin is told how to make the floor plan; staff are not. */
    public function testAnAdminIsToldHowToArrangeThePlan(): void
    {
        $words = '<strong>Your floor plan.</strong> Press Arrange plan under the plan to add a picture of your office, drag each desk and room onto it and save. Positions are kept as a share of the picture, so the plan fits any screen.';

        $this->assertStringContainsString($words, $this->guide(['[Spaces] Admin']));
        $this->assertStringNotContainsString('Your floor plan.', $this->guide(['[Spaces] User']));
    }

    /** It describes the page as it is, not Desk Reservations' own one-tab page. */
    public function testItDescribesTheCurrentPage(): void
    {
        $html = $this->guide([]);

        foreach ([
            'first person to book a desk gets it', 'Change', 'Back to me', 'Show', 'Cancel',
            'single Tab stop', 'Office closed', 'See note below', 'Not available',
            'Needs approval', 'Waiting for approval', '(guest)',
        ] as $phrase) {
            $this->assertStringContainsString($phrase, $html);
        }
        foreach (['Rooms Admin', 'Holidays Admin', 'Checkout Approver', 'vehicle'] as $old) {
            $this->assertStringNotContainsString($old, $html, "not Desk Reservations' or Checkout's own \"{$old}\"");
        }
    }
}
