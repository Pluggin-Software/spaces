<?php
declare(strict_types=0);

namespace estuaries_modules\Spaces\Tests\Support;

use estuaries_modules\Spaces\Calendar;

/**
 * The only Calendar a Spaces test ever builds. SpacesHarness::setUpSpaces()
 * wires one into Spaces::$calendar_override automatically, so no Spaces test
 * reaches Google, ever (Tests/NoRealGoogleTest.php proves it).
 *
 * Honors the interface's own short-circuits for a blank id exactly the way
 * GoogleCalendar does: create()/update()/delete()/check() with nothing to act on
 * record no call at all — "nothing is called" is true here too, there being
 * nothing external to call — and answer the same way GoogleCalendar would
 * without ever reaching this class's own $next_create/$delete_answer knobs.
 */
final class RecordingCalendar implements Calendar
{
    private const CLAIM_PREFIX = 'claim:';

    /** @var list<array{action: string, args: array}> every call actually made, in order. */
    public array $calls = [];

    /**
     * create()'s next answer. A string is handed back once and then
     * auto-incremented (ev-1 -> ev-2 -> ev-3, …) so a test booking several
     * spaces in a row gets a distinct event id for each without setting
     * this itself; a test simulating Google refusing sets it to false,
     * which stays false (nothing left to increment).
     */
    public string|false $next_create = 'ev-1';

    /** update()'s answer whenever there is something to actually update. */
    public bool $update_answer = true;

    /** delete()'s answer whenever there is something to actually delete. */
    public bool $delete_answer = true;

    /** check()'s answer: 'ok' | 'missing' | 'unreachable'. */
    public string $check_answer = 'ok';

    public function create(string $calendar_id, string $title, string $from, string $to, string $description, bool $all_day): string|false
    {
        if ($calendar_id === '') {
            return '';
        }

        $this->calls[] = ['action' => 'create', 'args' => [$calendar_id, $title, $from, $to, $description, $all_day]];

        $answer = $this->next_create;

        if (is_string($answer) && preg_match('/^(.*?)(\d+)$/', $answer, $m)) {
            $this->next_create = $m[1] . ((string) ((int) $m[2] + 1));
        }

        return $answer;
    }

    public function update(string $calendar_id, string $event_id, string $title, string $from, string $to, string $description, bool $all_day): bool
    {
        if ($calendar_id === '' || $event_id === '') {
            return true;
        }

        $this->calls[] = ['action' => 'update', 'args' => [$calendar_id, $event_id, $title, $from, $to, $description, $all_day]];

        return $this->update_answer;
    }

    public function delete(string $calendar_id, string $event_id): bool
    {
        if ($calendar_id === '' || $event_id === '' || str_starts_with($event_id, self::CLAIM_PREFIX)) {
            return true;
        }

        $this->calls[] = ['action' => 'delete', 'args' => [$calendar_id, $event_id]];

        return $this->delete_answer;
    }

    public function check(string $calendar_id): string
    {
        if (trim($calendar_id) === '') {
            return 'ok';
        }

        $this->calls[] = ['action' => 'check', 'args' => [$calendar_id]];

        return $this->check_answer;
    }
}
