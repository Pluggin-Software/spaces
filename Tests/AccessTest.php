<?php
declare(strict_types=1);

namespace estuaries_modules\Spaces\Tests;

use estuaries_modules\Spaces\Tests\Support\SpacesHarness;
use PHPUnit\Framework\TestCase;

/**
 * Who is signed in, who is an admin, approver or user, and whether that
 * person may book a given space (estuaries_modules\Spaces\Access; task 2 of
 * the build plan, "Access, the inventory and the Manage screen").
 */
final class AccessTest extends TestCase
{
    use SpacesHarness;

    protected function tearDown(): void
    {
        $this->tearDownSpaces();
    }

    public function testAPlainSignedInPersonWithoutASpacesRoleMayNotBook(): void
    {
        $this->setUpSpaces(30, [3]);
        $desk = $this->desk('0101', 'A');

        self::assertFalse($this->spaces_access()->may_book($desk));
    }

    public function testASpaceLimitedToARoleRefusesOthersButNotAnAdmin(): void
    {
        $this->setUpSpaces(30, [3, 901]);
        $room = $this->room('Board Room', ['roles' => '77']);

        self::assertFalse($this->spaces_access()->may_book($room));

        $this->actAs(31, [3, 900]);
        self::assertTrue($this->spaces_access()->may_book($room));
    }

    public function testAnApproverIsNotAnAdmin(): void
    {
        $this->setUpSpaces(32, [3, 902]);

        self::assertTrue($this->spaces_access()->is_approver());
        self::assertFalse($this->spaces_access()->is_admin());
    }

    public function testMayUseIsFalseForASessionWithNoUserId(): void
    {
        $this->setUpSpaces(0, [3, 901]);

        self::assertFalse($this->spaces_access()->may_use());
    }

    public function testMeIsZeroWithNoUserId(): void
    {
        $this->setUpSpaces(0, [3]);

        self::assertSame(0, $this->spaces_access()->me());
    }

    public function testMeIsTheSignedInUserId(): void
    {
        $this->setUpSpaces(44, [3, 901]);

        self::assertSame(44, $this->spaces_access()->me());
    }

    public function testRolesComeBackAsInts(): void
    {
        $this->setUpSpaces(44, ['3', '901']);

        self::assertSame([3, 901], $this->spaces_access()->roles());
    }

    public function testAPlainUserMayUseSpacesButIsNeitherAdminNorApprover(): void
    {
        $this->setUpSpaces(30, [3, 901]);

        self::assertTrue($this->spaces_access()->may_use());
        self::assertFalse($this->spaces_access()->is_admin());
        self::assertFalse($this->spaces_access()->is_approver());
    }

    public function testAnAdminMayUseAndMayBookAnUnrestrictedSpace(): void
    {
        $this->setUpSpaces(30, [3, 900]);
        $desk = $this->desk('0101', 'A');

        self::assertTrue($this->spaces_access()->is_admin());
        self::assertTrue($this->spaces_access()->may_book($desk));
    }

    public function testASuperUserWithNoSpacesRoleStillMayBookAnUnrestrictedSpace(): void
    {
        $this->setUpSpaces(30, [1]);
        $desk = $this->desk('0101', 'A');

        self::assertTrue($this->spaces_access()->may_use());
        self::assertTrue($this->spaces_access()->may_book($desk));
    }
}
