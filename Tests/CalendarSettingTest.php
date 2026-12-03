<?php
declare(strict_types=1);

namespace estuaries_modules\Spaces\Tests;

use estuaries\Core;
use estuaries\Settings;
use estuaries_modules\Spaces\Spaces;
use estuaries_modules\Spaces\Tests\Support\RecordingCalendar;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Tests\Support\FakeDB;
use Tests\Support\Paths;
use Tests\Support\SourceOf;

if (!defined('DEFAULT_HOMEPAGE')) {
    define('DEFAULT_HOMEPAGE', '/');
}

/**
 * Where desk bookings are copied to: the Settings screen's calendar, else
 * config['api']['reservations_calendar_id'], else none — and the Settings
 * screen's own save, checked against Google through the calendar seam
 * (Calendar::check()) rather than calling GoogleAPI directly.
 *
 * Moved from Desk Reservations' own Tests/CalendarSettingTest.php
 * (1.16.0/1.16.1), with the setting key renamed desk_reservations_calendar_id
 * -> spaces_desk_calendar and every GoogleAPI mock replaced by a
 * RecordingCalendar. The four booking tests that lived here
 * (testWithNoCalendarABookingIsSavedWithNoEvent and its siblings — all
 * about add_room_reservation()/calendar_event_delete()/_get(), none of which
 * exists on Spaces yet) move to Task 5's DeskBookings test file instead.
 *
 * The old suite distinguished a 404 from a 403, a network error, a debug
 * site and "no Google object at all" — four different reasons save_settings()
 * might skip or soften its Google check. Spaces::save_settings() no longer
 * makes any of those distinctions itself: it asks calendar()->check() and
 * switches on its three-way answer ('missing' | 'unreachable' | 'ok'), and
 * EVERY case that used to answer "nothing wrong, save plainly" (a real,
 * reachable calendar; a debug site; no Google object configured) now folds
 * into the single 'ok' answer. The 404-vs-403 and debug-vs-no-object
 * distinctions still exist — they are GoogleCalendar's own behavior now, not
 * save_settings()'s, and are exercised directly against a mocked GoogleAPI
 * in Tests/NoRealGoogleTest.php.
 */
#[AllowMockObjectsWithoutExpectations]
final class CalendarSettingTest extends TestCase
{
    private FakeDB $db;
    private RecordingCalendar $calendar;
    private Core&MockObject $core;

    /** core_settings' value for the calendar, or null for no row. */
    private ?string $setting = null;

    private array $saved_session = [];

    protected function setUp(): void
    {
        $this->saved_session = $_SESSION ?? [];
        Settings::forget();
    }

    protected function tearDown(): void
    {
        Settings::forget();
        $_SESSION = $this->saved_session;
    }

    /* ------------------------------------------------------- desk_calendar_id() */

    public function testTheSettingWinsOverTheConfig(): void
    {
        $this->setting = 'cal-set';

        self::assertSame('cal-set', $this->module(config: 'cal-config')->desk_calendar_id());
    }

    public function testABlankSettingFallsBackToTheConfig(): void
    {
        self::assertSame('cal-config', $this->module(config: 'cal-config')->desk_calendar_id());

        Settings::forget();
        $this->setting = '   ';
        self::assertSame('cal-config', $this->module(config: 'cal-config')->desk_calendar_id());
    }

    public function testNeitherMeansNoCalendar(): void
    {
        self::assertSame('', $this->module()->desk_calendar_id());
    }

    /* ------------------------------------------------------ save_settings */

    /**
     * calendar()->check() answering 'missing' (Google can't find the
     * calendar, or this site's account can't see it — a 404 or 403, folded
     * into one answer by the seam) refuses the save outright.
     */
    public function testAMissingCalendarRefusesTheSaveAndWritesNothing(): void
    {
        $module = $this->module(admin: true);
        $this->calendar->check_answer = 'missing';
        $this->core->expects(self::once())->method('post_save_action')->with(
            null,
            "Google can't find that calendar, or this site's Google account can't see it. Check the calendar id and its sharing.",
            $this->anything()
        );

        self::assertFalse($module->save_settings([], ['calendar_id' => 'bad-cal']));
        self::assertSame([], $this->settingsWrites());
        self::assertSame([['action' => 'check', 'args' => ['bad-cal']]], $this->calendar->calls);
    }

    /**
     * Anything else calendar()->check() answers but 'missing' (a network
     * blip, a quota — not the id's fault) still saves, with a warning it
     * could not be checked just now.
     */
    public function testAnUnreachableCalendarStillSavesWithAWarning(): void
    {
        $module = $this->module(admin: true);
        $this->calendar->check_answer = 'unreachable';
        $this->core->expects(self::once())->method('post_save_action')->with(
            "Saved, but Google couldn't be reached to check the calendar. Bookings will show an error if the id is wrong.",
            null,
            $this->anything()
        );

        self::assertTrue($module->save_settings([], ['calendar_id' => 'cal-new']));
        self::assertCount(1, $this->settingsWrites());
    }

    /**
     * 'ok' — a real calendar Google confirms, and (GoogleCalendar's own
     * concern, not save_settings()'s) what a debug site or an unconfigured
     * Google object both answered before this seam existed — saves plainly,
     * with no warning.
     */
    public function testAnOkCalendarSavesPlainlyWithNoWarning(): void
    {
        $module = $this->module(admin: true);
        $this->core->expects(self::once())->method('post_save_action')->with(
            'Settings saved.',
            null,
            $this->anything()
        );

        self::assertTrue($module->save_settings([], ['calendar_id' => 'cal-new']));
        self::assertCount(1, $this->settingsWrites());
    }

    public function testANonAdminCannotSave(): void
    {
        $module = $this->module();

        self::assertFalse($module->save_settings([], ['calendar_id' => 'cal-new']));
        self::assertSame([], $this->settingsWrites());
        self::assertSame([], $this->calendar->calls, 'never even checked');
    }

    public function testAnAdminSavesTheTrimmedId(): void
    {
        $module = $this->module(admin: true);

        self::assertTrue($module->save_settings([], ['calendar_id' => "  cal-new@group.calendar.google.com \n"]));

        $writes = $this->settingsWrites();
        self::assertCount(1, $writes);
        self::assertSame(
            ['k' => Spaces::DESK_CALENDAR, 'v' => 'cal-new@group.calendar.google.com', 'u' => 28],
            $writes[0]['params']
        );
    }

    public function testABlankClearsTheSettingAndNeverAsksTheCalendar(): void
    {
        $module = $this->module(admin: true);

        self::assertTrue($module->save_settings([], ['calendar_id' => '   ']));

        $writes = $this->settingsWrites();
        self::assertCount(1, $writes);
        self::assertNull($writes[0]['params']['v']);
        self::assertSame([], $this->calendar->calls, 'a blank calendar has nothing to check');
    }

    /* ------------------------------------------------------ rout_settings */

    public function testTheScreenShowsTheSettingAndTheConfigAsPlaceholder(): void
    {
        $this->setting = 'cal-set';
        $module = $this->module(admin: true, config: 'cal-config');

        $html = $module->rout_settings();

        self::assertStringContainsString('name="calendar_id"', $html);
        self::assertStringContainsString('value="cal-set"', $html);
        self::assertStringContainsString('placeholder="cal-config"', $html);
        self::assertStringContainsString('name="usemethod" value="save_settings"', $html);
        self::assertStringContainsString('method="post" action="/apps/spaces/m~/settings"', $html);
        self::assertStringContainsString('class="es_sp_backlink" href="/apps/spaces"', $html);
        self::assertStringContainsString('Google Calendar for desk bookings', $html);
        self::assertStringContainsString("Leave it blank for no calendar events. This site's config file names a calendar, which is used while this field is blank.", $html);
        self::assertStringContainsString("Find a calendar's id in Google Calendar: open the calendar's own Settings, then Integrate calendar, and copy the Calendar ID. It is checked against Google when you save it here.", $html);
    }

    public function testWithNoConfigCalendarBlankMeansNone(): void
    {
        $html = $this->module(admin: true)->rout_settings();

        self::assertStringContainsString('Leave it blank for no calendar events.</p>', $html);
        self::assertStringNotContainsString('config file', $html);
        self::assertStringNotContainsString('placeholder=', $html);
    }

    public function testASignedInNonAdminIsToldPlainly(): void
    {
        $html = $this->module()->rout_settings();

        self::assertStringContainsString('Settings are for Spaces admins.', $html);
        self::assertStringNotContainsString('<form', $html);
    }

    /**
     * Manage Admin's spaces form never draws or writes the floor plan
     * columns (core 2.99.10's not_in_form, carried over from Desk
     * Reservations): there they would post '' and save an unplaced desk or
     * room at 0,0 on every edit.
     */
    public function testTheSpacesFormLeavesThePlanColumnsOut(): void
    {
        $source = SourceOf::method(Spaces::class, '__construct');

        self::assertStringContainsString(
            "'not_in_form' => ['plan_id', 'plan_x', 'plan_y', 'plan_w', 'plan_h', 'date_added', 'date_updated'],",
            $source
        );
        self::assertSame(1, substr_count($source, "'not_in_form'"), 'on the spaces definition only');
        self::assertLessThan(strpos($source, "\$this->simplecrud_arr['holidays']"), strpos($source, "'not_in_form'"), 'inside the spaces definition');
    }

    /* ------------------------------------------------------------ helpers */

    private function settingsWrites(): array
    {
        return array_values(array_filter(
            $this->db->callsTo('insert'),
            static fn ($c) => str_contains($c['query'], 'INSERT INTO core_settings') && ($c['params']['k'] ?? '') === Spaces::DESK_CALENDAR
        ));
    }

    /** Built without its constructor (NoRealCoreInTestsTest); trimmed from Desk Reservations' own helper. */
    private function module(bool $admin = false, ?string $config = null): Spaces
    {
        $session = ['user_roles' => [3], 'user' => ['user_id' => 28]];

        $this->db = new FakeDB();
        $this->db->answerByQuery([
            'FROM core_settings' => fn () => $this->setting === null
                ? []
                : [['setting_key' => Spaces::DESK_CALENDAR, 'setting_value' => $this->setting]],
        ]);

        $this->core = $this->createMock(Core::class);
        $core = $this->core;
        $core->session = $session;
        $core->db = $this->db;
        $core->config = $config === null ? [] : ['api' => ['reservations_calendar_id' => $config]];
        $core->site = ['site_name' => 'Test Site'];
        $core->debug = false;

        $this->calendar = new RecordingCalendar();

        $module = (new ReflectionClass(Spaces::class))->newInstanceWithoutConstructor();
        $module->core = $core;
        $module->db = $this->db;
        $module->session = $session;
        $module->post = ['action' => 'ajax'];
        $module->get = [];
        $module->module_path = Paths::module('Spaces');
        $module->module_name = 'Spaces';
        $module->is_admin = $admin;
        $module->calendar_override = $this->calendar;
        $module->links = [
            'index'    => '/apps/spaces',
            'settings' => '/apps/spaces/m~/settings',
        ];

        return $module;
    }
}
