<?php
declare(strict_types=1);

namespace estuaries_modules\Spaces\Tests;

use estuaries\Core;
use estuaries_modules\Spaces\Holidays;
use estuaries_modules\Spaces\Spaces;
use estuaries_modules\Spaces\Tests\Support\SpacesHarness;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * Task 3 (moved from Desk Reservations' own Tests/HolidayChoiceTest.php,
 * 1.16.0 there): the standard-holidays generator offers each of the nine as
 * its own checkbox, ticked by default, instead of adding all nine blindly.
 * Untick one and press "Add them", and that one is left off; the words
 * around the form no longer name any one employer either
 * (StandardHolidaysTest.php covers the wording, this covers the behavior).
 *
 * Runs over the harness's real SQLite spaces_holidays table (never a FakeDB
 * recording of queries), so "only the ticked holidays were inserted" is
 * checked against what the table actually holds afterward, through a real
 * UNIQUE index, not a mock's say-so.
 */
final class HolidayChoiceTest extends TestCase
{
    use SpacesHarness;

    protected function tearDown(): void
    {
        $this->tearDownSpaces();
    }

    /**
     * setUpSpaces() builds $this->spaces->core as a real (constructorless)
     * Core — swapped here for a stub so generate_standard_holidays()'
     * post_save_action() call never reaches the real method's own
     * header()+exit(). Returns whatever report it was given.
     */
    private function reportFrom(array $post): string
    {
        $core = $this->createStub(Core::class);
        //clear_holiday() builds DeskBookings over $core->db (Task 5)
        $core->db     = $this->db;
        $core->config = $this->core->config;
        $report = null;
        $core->method('post_save_action')->willReturnCallback(function ($ok, $error) use (&$report): void {
            $report = $ok ?? $error;
        });
        $this->spaces->core = $core;

        $this->spaces->generate_standard_holidays([], $post);

        return (string) $report;
    }

    /* ----------------------------------------------------------- holiday_generator_form */

    public function testFormPrintsNineCheckedCheckboxesNamedForTheHolidays(): void
    {
        $this->setUpSpaces(28, [3, 900]);

        $form = (new ReflectionMethod(Spaces::class, 'holiday_generator_form'))->invoke($this->spaces);

        $names = array_keys(Holidays::standard((int) date('Y')));
        self::assertCount(9, $names, 'the generator still works out exactly nine');

        foreach ($names as $name) {
            //attr() (ENT_QUOTES) is how the form itself escapes the value, so
            //"New Year's Day" is checked against what actually posts back,
            //not against the raw name a single-quoted attribute would break on.
            $escaped = Spaces::attr($name);
            self::assertStringContainsString('value="' . $escaped . '"', $form, "{$name} is missing its checkbox");
        }

        self::assertSame(9, substr_count($form, 'name="holidays[]"'));
        self::assertSame(9, substr_count($form, 'checked="checked"'), 'every box starts ticked');
        self::assertStringContainsString('Holidays your office closes for', $form);
    }

    /* ---------------------------------------------------- generate_standard_holidays */

    public function testOnlyTheTickedHolidaysAreInserted(): void
    {
        $this->setUpSpaces(28, [3, 900]);
        $this->spaces->is_admin = true;

        $this->reportFrom([
            'holiday_year' => 2030,
            'holidays'     => ['Labor Day', 'Christmas Day'],
        ]);

        $standard = Holidays::standard(2030);
        self::assertSame(
            [['date' => $standard['Labor Day']], ['date' => $standard['Christmas Day']]],
            $this->rows('SELECT date FROM spaces_holidays ORDER BY date')
        );
    }

    public function testPostingNoHolidaysAddsNoneAndSaysSo(): void
    {
        $this->setUpSpaces(28, [3, 900]);
        $this->spaces->is_admin = true;

        $report = $this->reportFrom(['holiday_year' => 2030]);

        self::assertSame('No holidays were ticked, so nothing was added.', $report);
        self::assertSame([], $this->rows('SELECT date FROM spaces_holidays'));
    }

    public function testAPostedNameNotOnTheListIsIgnored(): void
    {
        $this->setUpSpaces(28, [3, 900]);
        $this->spaces->is_admin = true;

        $this->reportFrom([
            'holiday_year' => 2030,
            'holidays'     => ['Labor Day', 'Arbor Day'],
        ]);

        self::assertSame(
            [['date' => Holidays::standard(2030)['Labor Day']]],
            $this->rows('SELECT date FROM spaces_holidays')
        );
    }

    public function testANonAdminIsStillRefusedAndNothingIsWritten(): void
    {
        $this->setUpSpaces(28, [3, 900]);
        $this->spaces->is_admin = false;

        $report = $this->reportFrom([
            'holiday_year' => 2030,
            'holidays'     => ['Labor Day', 'Christmas Day'],
        ]);

        self::assertSame('You do not have permission to change the holiday list.', $report);
        self::assertSame([], $this->rows('SELECT date FROM spaces_holidays'));
    }

    /**
     * A single press can hit all three states at once: a date never listed
     * (added), one listed but soft-deleted (restored) and one already live
     * (left alone, just counted). The report names all three, the same
     * three-way breakdown Desk Reservations' own version gave.
     */
    public function testAMixedPressReportsAddedRestoredAndAlreadyListed(): void
    {
        $this->setUpSpaces(28, [3, 900]);
        $this->spaces->is_admin = true;

        $standard = Holidays::standard(2030);

        //Christmas Day: previously removed — add() restores it.
        $this->db->exec("INSERT INTO spaces_holidays (date, deleted) VALUES ('{$standard['Christmas Day']}', 1)");
        //Juneteenth: already live — left alone, only counted as skipped.
        $this->db->exec("INSERT INTO spaces_holidays (date, deleted) VALUES ('{$standard['Juneteenth']}', 0)");

        $report = $this->reportFrom([
            'holiday_year' => 2030,
            'holidays'     => ['Labor Day', 'Thanksgiving Day', 'Christmas Day', 'Juneteenth'],
        ]);

        $done = implode(', ', [
            date('M j', strtotime($standard['Labor Day'])) . ' Labor Day',
            date('M j', strtotime($standard['Thanksgiving Day'])) . ' Thanksgiving Day',
            date('M j', strtotime($standard['Christmas Day'])) . ' Christmas Day',
        ]);

        self::assertSame(
            "Added 3 holidays for 2030: {$done}. (1 previously removed and put back.) 1 were already listed.",
            $report
        );
    }

    /* ----------------------------------------------------------- Holidays::add() */

    public function testAddingADeletedHolidayRestoresItRatherThanDuplicating(): void
    {
        $this->setUpSpaces(28, [3, 900]);
        $day = $this->workday(20);
        $this->db->exec("INSERT INTO spaces_holidays (date, deleted) VALUES ('$day', 1)");

        self::assertTrue((new Holidays($this->db))->add($day));
        self::assertSame([['date' => $day, 'deleted' => 0]], $this->rows('SELECT date, deleted FROM spaces_holidays'));
    }
}
