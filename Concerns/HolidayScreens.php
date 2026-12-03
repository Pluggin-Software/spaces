<?php
declare(strict_types=0);

namespace estuaries_modules\Spaces\Concerns;

use estuaries_modules\Spaces\Holidays;

/**
 * The Holidays admin screen and the standard-holiday generator, moved from
 * Desk Reservations (rout_holidays(), holiday_pick_fieldset(),
 * holiday_generator_form(), generate_standard_holidays(),
 * sweep_future_holidays()), with `Deskreservations_holidays` renamed to
 * `spaces_holidays` and the row logic itself moved out to Holidays.php — this
 * trait only orchestrates: who may act, which dates were chosen, what to
 * say back.
 *
 * Part of the Spaces class, split out by topic; runs as Spaces, with all of
 * its properties, constants and methods (simplecrud_arr['holidays'], links,
 * is_admin, module_path, db, core) belonging to the host class, plus
 * Forms' csrf()/hidden()/select_drop()/attr() (Spaces::class uses Forms
 * directly) and Manage's admin_screen()/module_simplecrud().
 *
 * clear_holiday() is a stub until Task 5: DeskBookings doesn't exist yet, so
 * there is nothing to wipe from a new holiday's date. It answers zeros, and
 * HolidayWipeTest (Desk Reservations' own test of that behavior) moves here
 * in Task 5 once clear_holiday() actually calls DeskBookings::clear_day().
 */
trait HolidayScreens
{
    /**
     * Every desk and room admin screen's other half: the holidays list.
     * Admin only, same gate as rout_manage() — a non-admin is redirected to
     * the booking page rather than shown a page body nobody should see.
     *
     * Saving a holiday here always lands back on this page, so a holiday
     * added or restored by hand (not through the generator, which sweeps
     * its own dates) gets its day wiped too, right away.
     */
    public function rout_holidays($get = [], $post = []): string
    {
        $this->set_area_flag('holidays_admin');

        if (!$this->is_admin) {
            header('Location: ' . $this->links['index']);
            exit;
        }

        $this->sweep_future_holidays();

        return $this->admin_screen(
            $this->module_simplecrud('holidays', $get, $post),
            'A holiday takes its date out of the booking week: the grid shows the day as a holiday, nobody can book a desk or room on it, and any bookings already on it are removed.',
            $this->holiday_generator_form()
        );
    }

    /**
     * Every not-deleted holiday dated today or later, wiped of whatever is
     * still on it. Cheap on purpose: one read of future holiday dates
     * (Holidays::future()), then clear_holiday()'s own cost per date — so
     * opening this page never does more work than the generator already
     * does per date it touches.
     */
    private function sweep_future_holidays(): void
    {
        $dates = (new Holidays($this->db))->future(date('Y-m-d'));

        $cleared = ['desks' => 0, 'offsite' => 0, 'failed' => 0];
        foreach ($dates as $date) {
            $result = $this->clear_holiday((string) $date);
            $cleared['desks']   += $result['desks'];
            $cleared['offsite'] += $result['offsite'];
            $cleared['failed']  += $result['failed'];
        }

        $parts = [];
        if ($cleared['desks'] > 0 || $cleared['offsite'] > 0) {
            $parts[] = 'Cleared ' . $cleared['desks'] . ' ' . ($cleared['desks'] === 1 ? 'desk booking' : 'desk bookings')
                . ' and ' . $cleared['offsite'] . ' ' . ($cleared['offsite'] === 1 ? 'off-site entry' : 'off-site entries')
                . ' from holiday dates.';
        }
        if ($cleared['failed'] > 0) {
            $parts[] = $cleared['failed'] . ' ' . ($cleared['failed'] === 1 ? 'booking' : 'bookings')
                . ' could not be removed because the calendar did not respond; try again from the Holidays page.';
        }

        if ($parts) {
            $message = implode(' ', $parts);

            if ($cleared['failed'] > 0) {
                $this->core->set_message_error($message);
            } else {
                $this->core->set_message_success($message);
            }
        }
    }

    /**
     * One checkbox per standard holiday, name="holidays[]", ticked by
     * default — generate_standard_holidays() only adds what is still ticked
     * when the form comes back. Built by hand rather than through
     * Forms::checkboxes(): that builder's value attribute is single-quoted
     * and unescaped, and "New Year's Day" would close it early; attr()
     * (ENT_QUOTES) keeps the apostrophe inside the attribute, in both
     * directions, so the posted value is the name back exactly.
     */
    private function holiday_pick_fieldset(int $year): string
    {
        $out = "<fieldset class='es_sp_generator_pick'><legend>Holidays your office closes for</legend>\n";

        foreach (array_keys(Holidays::standard($year)) as $name) {
            $escaped = self::attr($name);
            $out .= "<label class='es_sp_holiday_pick'>"
                  . "<input type=\"checkbox\" name=\"holidays[]\" value=\"{$escaped}\" checked=\"checked\"> {$escaped}"
                  . "</label>\n";
        }

        return $out . "</fieldset>\n";
    }

    /**
     * Year picker + one checkbox per standard holiday, above the holidays
     * list, and the standing note about what this cannot do for you. The
     * UMD holiday calendar link Desk Reservations dropped in 1.16.1 stays
     * dropped — nothing here names a specific employer.
     */
    private function holiday_generator_form(): string
    {
        $this_year = (int) date('Y');

        $years = [];
        //This year through three ahead. Backwards is pointless — a holiday
        //that has already passed cannot stop anyone booking a space on it.
        for ($y = $this_year; $y <= $this_year + 3; $y++) {
            $years[$y] = $y;
        }

        $form = $this->select_drop('Year', 'holiday_year', $years, $this_year + 1, 'holiday_year');
        $picks = $this->holiday_pick_fieldset($this_year);

        return "
        <div class='es_sp_generator'>
            <h2 class='es_sp_generator_title'>Add the standard holidays</h2>
            <p>Standard US federal holidays for {$this_year}; untick any your office keeps open.</p>
            <form method='post' action='" . htmlspecialchars($this->links['holidays'], ENT_QUOTES) . "'>
                " . $this->csrf() . "
                " . $this->hidden('useclass', 'Spaces') . "
                " . $this->hidden('usemethod', 'generate_standard_holidays') . "
                {$form}
                {$picks}
                <button type='submit' class='btn btn-primary'>Add them</button>
            </form>
            <p class='es_sp_generator_note'>
                Nothing is overwritten and nothing is removed &mdash; only dates that
                are not on the list yet get added, so pressing this twice is safe.
            </p>
            <p class='es_sp_generator_note'>
                <strong>Add the rest by hand below.</strong> Holidays your
                organization sets each year &mdash; banked days, breaks,
                administrative leave &mdash; follow no rule.
            </p>
        </div>";
    }

    /**
     * Put whichever standard holidays for a year are not already live on
     * the list. Holidays::add() does the actual dedupe-and-restore;
     * Holidays::state() tells this method which of the three happened
     * (added, restored, already listed) so the report can say so, the same
     * three-way breakdown Desk Reservations' own version gave.
     *
     * Admin only, same gate used throughout this screen.
     */
    public function generate_standard_holidays($get = [], $post = []): bool
    {
        if (!$this->is_admin) {
            $this->core->post_save_action(
                null,
                'You do not have permission to change the holiday list.',
                $this->links['index']
            );

            return false;
        }

        $year = (int) ($post['holiday_year'] ?? date('Y'));

        //Guard rather than trust the posted value: it reaches strtotime() as
        //a year, and the select only ever offers four.
        if ($year < 2000 || $year > 2100) {
            $this->core->post_save_action(
                null,
                'That is not a year the holiday generator can work with.',
                $this->links['holidays']
            );

            return false;
        }

        $all = Holidays::standard($year);

        //Only the names actually ticked when the form came back, and only
        //ones this method itself offers — a stale form, or a posted name
        //that was never one of the nine, is dropped rather than trusted.
        $posted = is_array($post['holidays'] ?? null) ? $post['holidays'] : [];
        $chosen = array_values(array_intersect(array_keys($all), $posted));

        if (!$chosen) {
            $this->core->post_save_action(
                'No holidays were ticked, so nothing was added.',
                null,
                $this->links['holidays']
            );

            return true;
        }

        $holidays = new Holidays($this->db);

        $added = [];
        $restored = [];
        $skipped = [];
        //Every date actually put on the list this pass, added or
        //restored — what the sweep below runs clear_holiday() against. Not
        //$skipped: a holiday already listed was swept the first time it was
        //added (or by rout_holidays()' own sweep since), so sweeping it
        //again on every later press of this button would cost a query pair
        //per skipped date for nothing.
        $done_dates = [];

        foreach ($chosen as $name) {
            $date = $all[$name];
            $label = date('M j', strtotime($date)) . ' ' . $name;

            //state() asks before add() changes anything, so the report below
            //can say which of the three happened — add() itself only ever
            //answers whether $date is listed afterward, not which branch it
            //took to get there.
            $state = $holidays->state($date);

            if ($state === 'live') {
                $skipped[] = $label;
                continue;
            }

            if ($holidays->add($date)) {
                if ($state === 'deleted') {
                    $restored[] = $label;
                } else {
                    $added[] = $label;
                }
                $done_dates[] = $date;
            }
        }

        $done = array_merge($added, $restored);

        $report = $done
            ? 'Added ' . count($done) . ' ' . (count($done) === 1 ? 'holiday' : 'holidays')
              . " for {$year}: " . htmlspecialchars(implode(', ', $done), ENT_QUOTES) . '.'
              . ($restored ? ' (' . count($restored) . ' previously removed and put back.)' : '')
              . ($skipped ? ' ' . count($skipped) . ' were already listed.' : '')
            : 'All ' . count($chosen) . ' ticked ' . (count($chosen) === 1 ? 'holiday' : 'holidays')
              . " for {$year} " . (count($chosen) === 1 ? 'was' : 'were') . ' already listed &mdash; nothing to add.';

        //A new or restored holiday wipes whatever is already sitting on
        //that date, with no notice to the people affected — the admin sees
        //the totals right here. Zeros until Task 5 (clear_holiday() is a
        //stub until DeskBookings::clear_day() exists).
        $cleared = ['desks' => 0, 'offsite' => 0, 'failed' => 0];
        foreach ($done_dates as $date) {
            $result = $this->clear_holiday($date);
            $cleared['desks']   += $result['desks'];
            $cleared['offsite'] += $result['offsite'];
            $cleared['failed']  += $result['failed'];
        }

        if ($cleared['desks'] > 0 || $cleared['offsite'] > 0) {
            $report .= ' Cleared ' . $cleared['desks'] . ' ' . ($cleared['desks'] === 1 ? 'desk booking' : 'desk bookings')
                . ' and ' . $cleared['offsite'] . ' ' . ($cleared['offsite'] === 1 ? 'off-site entry' : 'off-site entries')
                . ' from those days.';
        }
        if ($cleared['failed'] > 0) {
            $report .= ' ' . $cleared['failed'] . ' ' . ($cleared['failed'] === 1 ? 'booking' : 'bookings')
                . ' could not be removed because the calendar did not respond; try again from the Holidays page.';
        }

        //post_save_action() rather than header()+exit: it hands the message
        //to Core::__destruct(), which stashes it in the session so it
        //survives the redirect, and it clears $_POST so a refresh on the
        //landing page cannot re-submit the form.
        $this->core->post_save_action($report, null, $this->links['holidays']);

        return true;
    }

    /**
     * A holiday's bookings, removed. Stub until Task 5: DeskBookings does
     * not exist yet, so there is nothing to clear_holiday() can wipe — it
     * answers zeros and both callers above (the sweep and the generator)
     * already handle an all-zero result exactly the way they handle a real
     * one with nothing to report.
     *
     * Not a request handler — never add this to REQUEST_METHODS. Both
     * callers (generate_standard_holidays(), rout_holidays()'s sweep) are
     * already admin-gated before they reach it.
     *
     * @return array{desks: int, offsite: int, failed: int}
     */
    public function clear_holiday(string $date): array
    {
        return ['desks' => 0, 'offsite' => 0, 'failed' => 0];
    }
}
