<?php
declare(strict_types=0);

namespace estuaries_modules\Spaces;

/**
 * The seam between Spaces and Google Calendar. `GoogleCalendar` is the only
 * real implementation; every test uses `Tests\Support\RecordingCalendar`
 * instead (`Spaces::$calendar_override`, wired in automatically by
 * `SpacesHarness::setUpSpaces()` — see `Tests/NoRealGoogleTest.php`).
 *
 * Every method answers rather than throwing: a caller never needs its own
 * try/catch around a calendar operation, because the implementation already
 * turned a Google failure into one of the documented answers.
 */
interface Calendar
{
    /**
     * An all-day or timed event on $calendar_id. '' when $calendar_id is ''
     * (nothing is called); the new event's id; false when Google refused
     * (and the attempt is logged).
     */
    public function create(string $calendar_id, string $title, string $from, string $to, string $description, bool $all_day): string|false;

    /** true when $calendar_id or $event_id is '' (nothing to do); otherwise whether the update reached Google. */
    public function update(string $calendar_id, string $event_id, string $title, string $from, string $to, string $description, bool $all_day): bool;

    /**
     * true when blank, when deleted, and when Google says 404/410 (already
     * gone — not a failure, the event is off the calendar either way). Also
     * true, with nothing called, for a claim token ("claim:…"): a booking
     * whose event never finished being created has nothing on the calendar
     * to remove, and DeskBookings::cancel() hands one over as it finds it.
     */
    public function delete(string $calendar_id, string $event_id): bool;

    /**
     * Whether $calendar_id is one this site's Google account can see:
     * 'ok' | 'missing' (404/403 — wrong id, or not shared) | 'unreachable'
     * (anything else — a network blip, a quota; not the id's fault). A
     * blank id (no calendar) and a debug site answer 'ok' without calling
     * Google at all.
     */
    public function check(string $calendar_id): string;
}
