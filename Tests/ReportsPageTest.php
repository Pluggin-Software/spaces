<?php
declare(strict_types=1);

namespace estuaries_modules\Spaces\Tests;

use estuaries_modules\Spaces\Reports;
use estuaries_modules\Spaces\Tests\Support\SpacesHarness;
use PHPUnit\Framework\TestCase;
use Tests\Support\Paths;

/**
 * The Reports page (Task 12), moved from Desk Reservations 1.15.0/1.16.0's
 * ReportsPageTest and gaining rooms: who sees which report, the charts'
 * data, the list fragments and their gates. The numbers are Reports' own
 * (ReportsTest, RoomReportsTest); this is the page around them.
 */
final class ReportsPageTest extends TestCase
{
    private const ME = 28;

    use SpacesHarness;

    protected function setUp(): void
    {
        $this->setUpSpaces(self::ME, [3, 901]);
        $this->person(self::ME, 'Kevin', 'Bruce');
        $this->person(3, 'Person', '3');
    }

    protected function tearDown(): void
    {
        $this->tearDownSpaces();
    }

    private function week(): array
    {
        //pastWorkday(1) is the most recent past weekday (closest to today);
        //pastWorkday(5) is five weekdays further back — so `from` is the
        //larger n (earlier date) and `to` the smaller one (later date).
        return ['from' => $this->pastWorkday(5), 'to' => $this->pastWorkday(1)];
    }

    /** @return list<string> every data-chart attribute's value, decoded from HTML */
    private static function charts(string $html): array
    {
        preg_match_all('/<div class="es_sp_chart[^"]*" data-chart="([^"]*)"/', $html, $m);

        return array_map(static fn ($v) => html_entity_decode($v, ENT_QUOTES), $m[1]);
    }

    public function testAnAdminWithNoFiltersSeesTheOffice(): void
    {
        $this->actAs(self::ME, [3, 900]);

        $html = $this->spaces->reports_content([]);

        self::assertStringContainsString('Office days', $html);
        self::assertStringContainsString('The whole office', $html);
        self::assertCount(5, self::charts($html), 'the four desk charts plus the rooms chart');
        self::assertStringContainsString('id="es_sp_rep_people"', $html);
        self::assertStringContainsString('id="es_sp_rep_rooms"', $html);
        self::assertStringContainsString("id='es_sp_rep_person'", $html, 'the Person picker');
        self::assertStringContainsString('This fiscal year', $html);
        self::assertStringContainsString('/reports/csv?', $html);
        self::assertStringContainsString('/reports/pdf?', $html);
    }

    public function testAnAdminNamingAPersonSeesTheirReport(): void
    {
        $this->actAs(self::ME, [3, 900]);

        $html = $this->spaces->reports_content(['person' => '3'] + $this->week());

        self::assertStringContainsString('Days in', $html);
        self::assertStringContainsString('Person 3', $html);
        self::assertCount(2, self::charts($html), "the person's two desk charts; the rooms chart is office-only");
        self::assertStringContainsString('id="es_sp_rep_days"', $html);
        self::assertStringContainsString('Your room bookings', $html);
        self::assertStringNotContainsString('id="es_sp_rep_people"', $html);
        self::assertStringNotContainsString('id="es_sp_rep_rooms"', $html);
    }

    public function testAnAdminOnTheirOwnReportIsToldItIsTheirs(): void
    {
        $this->actAs(self::ME, [3, 900]);

        self::assertStringContainsString('Your report', $this->spaces->reports_content(['person' => (string) self::ME] + $this->week()));
    }

    public function testEveryChartCarriesValidJson(): void
    {
        $this->actAs(self::ME, [3, 900]);
        $admin = $this->spaces->reports_content($this->week());
        $this->actAs(self::ME, [3, 901]);
        $plain = $this->spaces->reports_content($this->week());

        foreach ([$admin, $plain] as $html) {
            $charts = self::charts($html);
            self::assertNotEmpty($charts);
            foreach ($charts as $json) {
                $chart = json_decode($json, true);
                self::assertIsArray($chart, $json);
                self::assertSame('bar', $chart['type']);
                self::assertNotEmpty($chart['series']);
            }
        }
    }

    public function testTheOfficeChartsCarryTheDeskNumbers(): void
    {
        $this->actAs(self::ME, [3, 900]);
        $charts = array_map(static fn ($j) => json_decode($j, true), self::charts($this->spaces->reports_content($this->week())));

        self::assertSame(['Mon', 'Tue', 'Wed', 'Thu', 'Fri'], $charts[1]['labels']);
        self::assertTrue($charts[2]['horizontal'], 'desk use is horizontal');
        self::assertSame('#C99A00', $charts[3]['series'][0]['color']);
        self::assertTrue($charts[4]['horizontal'], 'rooms chart is horizontal too');
        self::assertSame('#3F2A60', $charts[4]['series'][0]['color']);
    }

    public function testTheRoomsChartCarriesEveryBookedRoomsHours(): void
    {
        $this->actAs(self::ME, [3, 900]);
        $room = $this->room('Board Room');
        $day  = $this->pastWorkday(2);
        $this->roomBooking($room, "$day 09:00:00", "$day 10:00:00");

        $charts = array_map(static fn ($j) => json_decode($j, true), self::charts($this->spaces->reports_content($this->week())));

        self::assertSame(['Board Room'], $charts[4]['labels']);
        //assertEquals, not assertSame: a whole-number float (1.0 hours)
        //round-trips through json_encode() without JSON_PRESERVE_ZERO_FRACTION
        //as the bare integer 1, same as office_charts()'s own avg values.
        self::assertEquals([1.0], $charts[4]['series'][0]['values']);
    }

    public function testANameWithMarkupPrintsEscaped(): void
    {
        $this->actAs(self::ME, [3, 900]);
        $this->db->exec("UPDATE users SET user_last = '<b>X</b>' WHERE user_id = 3");

        foreach ([$this->spaces->reports_content($this->week()), $this->spaces->reports_content(['person' => '3'] + $this->week())] as $html) {
            self::assertStringContainsString('&lt;b&gt;X&lt;/b&gt;', $html);
            self::assertStringNotContainsString('<b>X</b>', $html);
        }
    }

    public function testTheFilterFormIsAGetAndCarriesNoToken(): void
    {
        $this->actAs(self::ME, [3, 900]);
        $html = $this->spaces->reports_content([]);

        self::assertMatchesRegularExpression('/<form[^>]*\bmethod="get"/', $html);
        self::assertStringNotContainsString('csrf_token', $html);
        self::assertStringNotContainsString('csrf_field', (string) file_get_contents(Paths::module('Spaces') . '/assets/templates/content-reports.twig'));
    }

    public function testThePeopleTableLinksEachPerson(): void
    {
        $this->actAs(self::ME, [3, 900]);
        $desk = $this->desk('0101', 'A');
        $this->deskBooking($desk, 3, $this->pastWorkday(2));

        $html = $this->spaces->reports_content($this->week());

        self::assertStringContainsString('href="?person=3&amp;from=', $html);
    }

    public function testThePeopleHandlerIsForAdminsOnly(): void
    {
        $this->actAs(self::ME, [3, 901]);
        $refused = $this->spaces->ajax_reports_people([], $this->week());
        self::assertStringContainsString('Spaces admins', $refused);
        self::assertStringNotContainsString('<table', $refused);

        $this->actAs(self::ME, [3, 900]);
        $desk = $this->desk('0101', 'A');
        $this->deskBooking($desk, 3, $this->pastWorkday(2));
        $answer = $this->spaces->ajax_reports_people([], $this->week() + ['value' => 'Person 3']);
        self::assertStringContainsString('<table', $answer);
        self::assertStringContainsString('Person 3', $answer);
    }

    public function testTheDaysHandlerKeepsSomeoneElseToTheirOwnDays(): void
    {
        $desk = $this->desk('0101', 'A');
        $this->deskBooking($desk, 3, $this->pastWorkday(2));
        $this->deskBooking($desk, self::ME, $this->pastWorkday(3));

        //Not an admin: report_filters() keeps this person to their own days
        //whatever `person` the request names.
        $html = $this->spaces->ajax_reports_days([], ['person' => '3'] + $this->week());

        self::assertStringContainsString('<table', $html);
        self::assertStringNotContainsString(date('D M j, Y', strtotime($this->pastWorkday(2))), $html, "person 3's booking stays out");
    }

    public function testTheHandlersRefuseSomeoneSignedOutWithTheSignInPromptNotTheAdminsOnlyMessage(): void
    {
        $this->actAs(0, []);
        self::assertStringContainsString('Sign in', $this->spaces->ajax_reports_days([], $this->week()));
        self::assertStringContainsString('Sign in', $this->spaces->ajax_reports_people([], $this->week()));
        self::assertStringContainsString('Sign in', $this->spaces->ajax_reports_rooms([], $this->week()));
    }

    public function testTheAdminOnlyHandlersRefuseASignedInNonAdminWithTheAdminsOnlyMessage(): void
    {
        self::assertStringContainsString('Spaces admins', $this->spaces->ajax_reports_people([], $this->week()));
        self::assertStringContainsString('Spaces admins', $this->spaces->ajax_reports_rooms([], $this->week()));
    }

    public function testSignedOutGetsThePrompt(): void
    {
        $this->actAs(0, []);
        $html = $this->spaces->reports_content([]);

        self::assertNotSame('', $html);
        self::assertStringContainsString('Sign in', $html);
        self::assertStringNotContainsString('es_sp_chart', $html);
    }

    /* =====================================================================
     * The CSV and PDF downloads
     * ===================================================================== */

    public function testTheCsvBodyStartsWithTheBomAndHeaderAndNamesTheOfficeFile(): void
    {
        $this->actAs(self::ME, [3, 900]);
        $csv = $this->spaces->reports_csv_body($this->week());

        self::assertStringStartsWith("\xEF\xBB\xBF" . 'Date,Weekday,Person,Type,Space,Place,Hours,"Booked by"', $csv['body']);
        self::assertStringStartsWith('spaces-office-' . $this->week()['from'] . '-to-', $csv['filename']);
    }

    public function testTheCsvFilenameNamesThePersonForANonAdmin(): void
    {
        $csv = $this->spaces->reports_csv_body($this->week());

        self::assertStringStartsWith('spaces-kevin-bruce-' . $this->week()['from'] . '-to-', $csv['filename']);
    }

    public function testACsvForANonAdminAskingForSomeoneElseKeepsOnlyTheirOwnRows(): void
    {
        $desk = $this->desk('0101', 'A');
        $this->deskBooking($desk, 3, $this->pastWorkday(2));
        $this->deskBooking($desk, self::ME, $this->pastWorkday(3));

        $csv = $this->spaces->reports_csv_body(['person' => '3'] + $this->week());

        self::assertStringContainsString(date('Y-m-d', strtotime($this->pastWorkday(3))), $csv['body'], "their own booking");
        self::assertStringNotContainsString(date('Y-m-d', strtotime($this->pastWorkday(2))), $csv['body'], "person 3's booking stays out");
    }

    public function testTheCsvAndPdfRoutesRefuseSomeoneSignedOut(): void
    {
        $this->actAs(0, []);
        self::assertStringContainsString('Sign in', $this->spaces->rout_reports_csv());
        self::assertStringContainsString('Sign in', $this->spaces->rout_reports_pdf());
    }

    public function testThePdfHtmlForTheOfficeHasFiveChartsThePeopleAndRoomsTables(): void
    {
        $this->actAs(self::ME, [3, 900]);
        $room = $this->room('Board Room');
        $day  = $this->pastWorkday(2);
        $this->roomBooking($room, "$day 09:00:00", "$day 10:00:00");

        $pdf = $this->spaces->reports_pdf_html($this->week());

        self::assertSame('Spaces report: The whole office', $pdf['title']);
        self::assertSame(5, substr_count($pdf['html'], 'data:image/png;base64,'));
        self::assertMatchesRegularExpression('/<th>Office days<\/th>/', $pdf['html']);
        self::assertStringContainsString('<h2>Rooms</h2>', $pdf['html']);
        self::assertStringContainsString('Board Room', $pdf['html']);
        self::assertSame(date('M j, Y', strtotime($this->week()['from'])) . ' – ' . date('M j, Y', strtotime($this->week()['to'])), $pdf['meta']['Range']);
        self::assertMatchesRegularExpression('/^[A-Z][a-z]{2} \d{1,2}, \d{4} \d{1,2}:\d{2} [AP]M$/', $pdf['meta']['Generated']);
    }

    public function testThePdfHtmlForAPersonHasTwoChartsAndYourRoomBookings(): void
    {
        $room = $this->room('Board Room');
        $day  = $this->pastWorkday(2);
        $this->roomBooking($room, "$day 09:00:00", "$day 10:00:00");

        $pdf = $this->spaces->reports_pdf_html($this->week());

        self::assertSame('Spaces report: Kevin Bruce', $pdf['title']);
        self::assertSame(2, substr_count($pdf['html'], 'data:image/png;base64,'));
        self::assertStringContainsString('<h2>Your room bookings</h2>', $pdf['html']);
        self::assertStringContainsString('Board Room', $pdf['html']);
    }

    public function testThePdfTablesCarryEveryRowWithNoPager(): void
    {
        $this->actAs(self::ME, [3, 900]);
        $desk = $this->desk('0101', 'A');
        $this->deskBooking($desk, 3, $this->pastWorkday(2));

        $office = $this->spaces->reports_pdf_html($this->week());
        self::assertStringContainsString('<h2>People</h2>', $office['html']);
        self::assertStringContainsString('Person 3', $office['html']);
        self::assertStringNotContainsString('es_list_pager', $office['html'], 'no pager in a PDF');

        $person = $this->spaces->reports_pdf_html(['person' => '3'] + $this->week());
        self::assertStringContainsString('<h2>Day by day</h2>', $person['html']);
    }

    public function testTheEntryPointsRegisterReportsJs(): void
    {
        $config = [];
        require Paths::module('Spaces') . '/config.php';
        self::assertContains('reports.js', $config['js']);

        $upcoming = (string) file_get_contents(Paths::module('Spaces') . '/assets/templates/upcoming.twig');
        self::assertStringContainsString('{{ report_url }}', $upcoming);
    }
}
