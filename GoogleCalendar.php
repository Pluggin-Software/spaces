<?php
declare(strict_types=0);

namespace estuaries_modules\Spaces;

use estuaries\Core;
use estuaries\GoogleAPI;
use Google_Service_Exception;

/**
 * Calendar's only real implementation: wraps estuaries\GoogleAPI's event
 * methods (set_event(), update_event(), delete_calendar_event(),
 * get_calendar_events()), the way Desk Reservations' own
 * calendar_event_set()/_update()/_delete() did before this seam existed.
 *
 * GoogleAPI is built lazily, on the first call that actually needs it —
 * never in the constructor — so a blank calendar id or a claim token (see
 * delete()) never builds one at all. In production that first call never
 * happens either: Spaces::calendar() only reaches this class when
 * $calendar_override is null, and nothing on a developer's machine turns
 * Spaces on (root CLAUDE.md; global-constraints.md, "Local DDEV holds the
 * real Google token").
 *
 * Every \Throwable from GoogleAPI is caught here and logged with
 * $core->logger(), exactly the shape Desk Reservations' own
 * calendar_event_set()/_delete() logged with
 * (serialize(['DeskReservations' => '<method>', 'google_api_error' => …])) —
 * 'Spaces' here instead. A caller never needs its own try/catch.
 */
final class GoogleCalendar implements Calendar
{
    /**
     * A booking whose claim never finished (its request died before the
     * event was made — see Desk Reservations' claim_desk()) names no real
     * event. Never sent to Google.
     */
    private const CLAIM_PREFIX = 'claim:';

    private Core $core;

    private ?GoogleAPI $google;

    public function __construct(Core $core, ?GoogleAPI $google = null)
    {
        $this->core = $core;
        $this->google = $google;
    }

    public function create(string $calendar_id, string $title, string $from, string $to, string $description, bool $all_day): string|false
    {
        if ($calendar_id === '') {
            return '';
        }

        try {
            $event = $this->google()->set_event($calendar_id, $title, $from, $to, $description, null, [], $all_day ? 1 : null);
        } catch (\Throwable $e) {
            $this->core->logger(serialize(['Spaces' => 'create', 'google_api_error' => $e->getMessage()]));

            return false;
        }

        return $event ?: false;
    }

    public function update(string $calendar_id, string $event_id, string $title, string $from, string $to, string $description, bool $all_day): bool
    {
        if ($calendar_id === '' || $event_id === '') {
            return true;
        }

        try {
            $this->google()->update_event($calendar_id, $event_id, $title, $from, $to, $description);

            return true;
        } catch (\Throwable $e) {
            $this->core->logger(serialize(['Spaces' => 'update', 'google_api_error' => $e->getMessage()]));

            return false;
        }
    }

    public function delete(string $calendar_id, string $event_id): bool
    {
        if ($calendar_id === '' || $event_id === '' || str_starts_with($event_id, self::CLAIM_PREFIX)) {
            return true;
        }

        //delete_calendar_event() already treats a 404/410 as success (the
        //event is off the calendar either way) and only returns false or
        //throws for a genuine failure; an expired token throws something
        //delete_calendar_event() does not catch itself.
        try {
            return $this->google()->delete_calendar_event($calendar_id, $event_id);
        } catch (\Throwable $e) {
            $this->core->logger(serialize(['Spaces' => 'delete', 'google_api_error' => $e->getMessage()]));

            return false;
        }
    }

    public function check(string $calendar_id): string
    {
        //A blank id is "no calendar": there is nothing to check, and no
        //GoogleAPI is built for it (create/update/delete skip it the same way).
        if (trim($calendar_id) === '') {
            return 'ok';
        }

        //A debug site never calls Google for real (root CLAUDE.md,
        //"$core->debug and ESTUARIES_DEBUG"): the id is trusted unchecked,
        //and GoogleAPI is never built for it.
        if ($this->core->debug) {
            return 'ok';
        }

        try {
            $this->google()->get_calendar_events($calendar_id, 'now', '+1 day');

            return 'ok';
        } catch (Google_Service_Exception $e) {
            if (in_array((int) $e->getCode(), [403, 404], true)) {
                return 'missing';
            }

            $this->core->logger(serialize(['Spaces' => 'check', 'google_api_error' => $e->getMessage()]));

            return 'unreachable';
        } catch (\Throwable $e) {
            $this->core->logger(serialize(['Spaces' => 'check', 'google_api_error' => $e->getMessage()]));

            return 'unreachable';
        }
    }

    private function google(): GoogleAPI
    {
        return $this->google ??= new GoogleAPI($this->core);
    }
}
