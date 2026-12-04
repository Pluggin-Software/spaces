<?php
declare(strict_types=1);

namespace estuaries_modules\Spaces\Tests;

use estuaries_modules\Spaces\Spaces;
use PHPUnit\Framework\TestCase;
use Tests\Support\SourceOf;

/**
 * The Manage form's definition, built in the constructor (which the harness
 * never runs), read from the source.
 */
final class ManageFormTest extends TestCase
{
    /**
     * A select_drop always opens on a blank, and a space saved with it left
     * there stored approval '' (checkpoint B, 2026-12-04). Radio buttons have
     * no blank: nothing picked posts nothing, and the column's default,
     * 'never', applies.
     */
    public function testApprovalIsAChoiceWithNoBlank(): void
    {
        $source = SourceOf::method(Spaces::class, '__construct');
        $approval = substr($source, strpos($source, "'approval' => ["), 400);

        self::assertStringContainsString("'type'   => 'radiobuttons'", $approval);
        self::assertStringNotContainsString('select_drop', $approval);
    }
}
