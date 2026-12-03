<?php
declare(strict_types=1);

namespace estuaries_modules\Spaces\Tests;

use estuaries\Core;
use estuaries\GoogleAPI;
use estuaries_modules\Spaces\GoogleCalendar;
use estuaries_modules\Spaces\Tests\Support\RecordingCalendar;
use estuaries_modules\Spaces\Tests\Support\SpacesHarness;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * No Spaces test may reach Google (global-constraints.md, "Local DDEV holds
 * the real Google token", "the harness's own guards"). Two layers here:
 *
 *   - every Spaces test gets a RecordingCalendar, never a real
 *     GoogleCalendar, through Spaces::calendar() (SpacesHarness wires it in
 *     automatically — testTheHarnessNeverReachesGoogle proves it);
 *   - GoogleCalendar itself, exercised directly against a mocked GoogleAPI
 *     (never a real one), never builds that mock at all for a blank
 *     calendar or a claim token, and turns every GoogleAPI answer or
 *     \Throwable into the Calendar interface's own three-way (create/
 *     update/delete) or four-way (check) answer.
 */
#[AllowMockObjectsWithoutExpectations]
final class NoRealGoogleTest extends TestCase
{
    use SpacesHarness;

    protected function tearDown(): void
    {
        if (isset($this->spaces)) {
            $this->tearDownSpaces();
        }
    }

    public function testTheHarnessNeverReachesGoogle(): void
    {
        $this->setUpSpaces();

        self::assertInstanceOf(RecordingCalendar::class, (fn () => $this->calendar())->call($this->spaces));
    }

    public function testGoogleCalendarSkipsABlankCalendarWithoutBuildingGoogle(): void
    {
        $google = $this->createMock(GoogleAPI::class);
        $google->expects(self::never())->method('set_event');

        $cal = new GoogleCalendar($this->core(), $google);
        self::assertSame('', $cal->create('', 'T', 'a', 'b', 'd', true));
        self::assertTrue($cal->delete('cal', 'claim:abc'));
    }

    /* --------------------------------------------------------------- create */

    public function testCreateForwardsToSetEventAndAnswersItsEventId(): void
    {
        $google = $this->createMock(GoogleAPI::class);
        $google->expects(self::once())
            ->method('set_event')
            ->with('cal-1', 'Title', 'a', 'b', 'Desc', null, [], 1)
            ->willReturn('ev-99');

        $cal = new GoogleCalendar($this->core(), $google);

        self::assertSame('ev-99', $cal->create('cal-1', 'Title', 'a', 'b', 'Desc', true));
    }

    public function testCreatePassesNullNotOneForATimedEvent(): void
    {
        $google = $this->createMock(GoogleAPI::class);
        $google->expects(self::once())
            ->method('set_event')
            ->with('cal-1', 'Title', 'a', 'b', 'Desc', null, [], null)
            ->willReturn('ev-1');

        $cal = new GoogleCalendar($this->core(), $google);

        self::assertSame('ev-1', $cal->create('cal-1', 'Title', 'a', 'b', 'Desc', false));
    }

    public function testCreateCatchesAThrowableLogsItAndAnswersFalse(): void
    {
        $google = $this->createMock(GoogleAPI::class);
        $google->expects(self::once())->method('set_event')->willThrowException(new \RuntimeException('token expired'));

        $core = $this->core();
        $core->expects(self::once())->method('logger')->with(self::callback(
            static fn (string $message): bool => str_contains($message, 'Spaces') && str_contains($message, 'create') && str_contains($message, 'token expired')
        ));

        $cal = new GoogleCalendar($core, $google);

        self::assertFalse($cal->create('cal-1', 'Title', 'a', 'b', 'Desc', true));
    }

    /* --------------------------------------------------------------- update */

    public function testUpdateSkipsABlankCalendarOrEventWithoutBuildingGoogle(): void
    {
        $google = $this->createMock(GoogleAPI::class);
        $google->expects(self::never())->method('update_event');

        $cal = new GoogleCalendar($this->core(), $google);

        self::assertTrue($cal->update('', 'ev-1', 'T', 'a', 'b', 'd', true));
        self::assertTrue($cal->update('cal-1', '', 'T', 'a', 'b', 'd', true));
    }

    public function testUpdateForwardsToUpdateEventAndAnswersTrue(): void
    {
        $google = $this->createMock(GoogleAPI::class);
        $google->expects(self::once())
            ->method('update_event')
            ->with('cal-1', 'ev-1', 'Title', 'a', 'b', 'Desc')
            ->willReturn('ev-1');

        $cal = new GoogleCalendar($this->core(), $google);

        self::assertTrue($cal->update('cal-1', 'ev-1', 'Title', 'a', 'b', 'Desc', true));
    }

    public function testUpdateCatchesAThrowableLogsItAndAnswersFalse(): void
    {
        $google = $this->createMock(GoogleAPI::class);
        $google->expects(self::once())->method('update_event')->willThrowException(new \RuntimeException('connection reset'));

        $core = $this->core();
        $core->expects(self::once())->method('logger')->with(self::callback(
            static fn (string $message): bool => str_contains($message, 'update') && str_contains($message, 'connection reset')
        ));

        $cal = new GoogleCalendar($core, $google);

        self::assertFalse($cal->update('cal-1', 'ev-1', 'T', 'a', 'b', 'd', true));
    }

    /* --------------------------------------------------------------- delete */

    public function testDeleteSkipsABlankCalendarOrEventWithoutBuildingGoogle(): void
    {
        $google = $this->createMock(GoogleAPI::class);
        $google->expects(self::never())->method('delete_calendar_event');

        $cal = new GoogleCalendar($this->core(), $google);

        self::assertTrue($cal->delete('', 'ev-1'));
        self::assertTrue($cal->delete('cal-1', ''));
    }

    public function testDeleteForwardsToDeleteCalendarEventAndAnswersItsResult(): void
    {
        $google = $this->createMock(GoogleAPI::class);
        $google->expects(self::once())->method('delete_calendar_event')->with('cal-1', 'ev-1')->willReturn(false);

        $cal = new GoogleCalendar($this->core(), $google);

        self::assertFalse($cal->delete('cal-1', 'ev-1'));
    }

    public function testDeleteCatchesAThrowableLogsItAndAnswersFalse(): void
    {
        $google = $this->createMock(GoogleAPI::class);
        $google->expects(self::once())->method('delete_calendar_event')->willThrowException(new \RuntimeException('token expired'));

        $core = $this->core();
        $core->expects(self::once())->method('logger')->with(self::callback(
            static fn (string $message): bool => str_contains($message, 'delete') && str_contains($message, 'token expired')
        ));

        $cal = new GoogleCalendar($core, $google);

        self::assertFalse($cal->delete('cal-1', 'ev-1'));
    }

    /* ---------------------------------------------------------------- check */

    public function testCheckAsksGoogleAndAnswersOkWhenItDoes(): void
    {
        $google = $this->createMock(GoogleAPI::class);
        $google->expects(self::once())->method('get_calendar_events')->with('cal-1', 'now', '+1 day')->willReturn([]);

        $cal = new GoogleCalendar($this->core(), $google);

        self::assertSame('ok', $cal->check('cal-1'));
    }

    #[DataProvider('missingCodes')]
    public function testCheckAnswersMissingOn404Or403(int $code): void
    {
        $google = $this->createMock(GoogleAPI::class);
        $google->expects(self::once())->method('get_calendar_events')->willThrowException(new \Google_Service_Exception('nope', $code));

        $cal = new GoogleCalendar($this->core(), $google);

        self::assertSame('missing', $cal->check('cal-1'));
    }

    public static function missingCodes(): array
    {
        return [[404], [403]];
    }

    public function testCheckAnswersUnreachableOnAnyOtherGoogleServiceException(): void
    {
        $google = $this->createMock(GoogleAPI::class);
        $google->expects(self::once())->method('get_calendar_events')->willThrowException(new \Google_Service_Exception('quota', 500));

        $core = $this->core();
        $core->expects(self::once())->method('logger');

        $cal = new GoogleCalendar($core, $google);

        self::assertSame('unreachable', $cal->check('cal-1'));
    }

    public function testCheckAnswersUnreachableOnAnyOtherThrowable(): void
    {
        $google = $this->createMock(GoogleAPI::class);
        $google->expects(self::once())->method('get_calendar_events')->willThrowException(new \RuntimeException('connection reset'));

        $core = $this->core();
        $core->expects(self::once())->method('logger');

        $cal = new GoogleCalendar($core, $google);

        self::assertSame('unreachable', $cal->check('cal-1'));
    }

    public function testCheckSkipsCallingGoogleOnADebugSite(): void
    {
        $google = $this->createMock(GoogleAPI::class);
        $google->expects(self::never())->method('get_calendar_events');

        $core = $this->core();
        $core->debug = true;

        $cal = new GoogleCalendar($core, $google);

        self::assertSame('ok', $cal->check('cal-1'));
    }

    public function testCheckNeverAsksGoogleAboutABlankCalendar(): void
    {
        $google = $this->createMock(GoogleAPI::class);
        $google->expects(self::never())->method(self::anything());

        //A non-debug site: only the blank-id guard stands between this call and Google.
        $cal = new GoogleCalendar($this->core(), $google);

        self::assertSame('ok', $cal->check(''));
        self::assertSame('ok', $cal->check('   '));
    }

    /** A constructorless, mocked Core — never a real one (root CLAUDE.md, NoRealCoreInTestsTest). */
    private function core(): Core&MockObject
    {
        $core = $this->createMock(Core::class);
        $core->debug = false;

        return $core;
    }
}
