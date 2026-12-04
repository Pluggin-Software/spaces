/*
 * Spaces: the desk week (moved from Desk Reservations' own javascript.js).
 *
 * WHO GETS A DESK IS DECIDED BY THE SERVER (1.10.4). add_desk_booking()
 * refuses a desk someone already holds, and the database keeps only one of two
 * simultaneous claims. This file keeps the screen reasonably fresh, so a stale
 * screen costs a refused click and nothing more:
 *   - the whole week in ONE request (get_week_ajax), every 30 seconds, and
 *     only while the tab is visible; coming back to the tab refreshes at once;
 *   - while a click is in flight, or for a few seconds after its answer, a
 *     refresh is not drawn, so it cannot undo the click or wipe its message;
 *   - the table is replaced only when its markup changed.
 *
 * THE TABLE IS ONE TAB STOP (1.11.0). It is role="grid": Tab enters it on one
 * desk, the arrow keys move between desks and days, Home/End go to the ends of
 * a row, Ctrl+Home/End to the corners, and Tab leaves. Whichever cell was last
 * focused stays the way in, and survives every redraw. A cell that can do
 * nothing is aria-disabled, so it can be reached and read but not pressed.
 */
var DeskWeek = {

    REFRESH_MS: 30000,
    //how long a click's answer stays on screen before a refresh may replace it
    HOLD_MS: 10000,

    timer: null,
    inflight: null,
    soon: null,
    pending: false,   // a click is in flight
    answered: 0,      // when the last click's answer arrived
    shown: null,      // the table markup on screen
    showCol: null,    // the day a phone is showing (1-5), once someone picks one
    focusKey: null,   // "deskId|date" of the grid's tab stop

    body: function () {
        return $('#es_sp_weekbody');
    },

    who: function () {
        return {
            'user_other_email': $('#user_other_email').val(),
            'user_other_name': $('#user_other_name').val(),
            'user_id': $('#useridd').val()
        };
    },

    // a new week has been drawn: forget the old one's state, keep this one fresh
    start: function () {
        this.stop();
        this.shown = this.body().html();
        this.focusKey = null;
        this.showCol = null;
        this.applyCol();
        this.schedule();
    },

    stop: function () {
        clearInterval(this.timer);
        this.timer = null;
        if (this.inflight) {
            this.inflight.abort();
            this.inflight = null;
        }
    },

    schedule: function () {
        clearInterval(this.timer);
        this.timer = null;
        if (document.visibilityState === 'visible') {
            this.timer = setInterval(function () { DeskWeek.refresh(); }, this.REFRESH_MS);
        }
    },

    // after the current event has finished, so the form fields are read as they end up
    refreshSoon: function () {
        clearTimeout(this.soon);
        this.soon = setTimeout(function () {
            DeskWeek.shown = null;
            DeskWeek.refresh(true);
            DeskWeek.schedule();
        }, 0);
    },

    refresh: function (force) {
        //Arrange plan (plan-editor.js, 1.16.0): a redraw would wipe the editor
        if (!this.body().length || this.inflight || this.body().hasClass('es_sp_arranging')) {
            return;
        }

        let sent = Date.now();

        this.inflight = $.ajax({
            url: document.location.href,
            type: 'POST',
            dataType: 'json',
            cache: false,
            //Background: no page-wide ajax hooks. Achievements checks for a new
            //badge after every ajaxSuccess, so each refresh used to cost a
            //second request. Looking at the grid earns nothing; a click on a
            //desk (reserve_desk) still triggers the check.
            global: false,
            data: $.extend({
                'useclass': 'Spaces',
                'usemethod': 'get_week_ajax',
                'action': 'ajax',
                'week_start': this.body().data('datestart')
            }, this.who())
        }).done(function (answer) {
            if (answer && answer.signed_out) {
                DeskWeek.stop();
                $('.desk_form').html(answer.signed_out);
                return;
            }
            if (answer && answer.table) {
                DeskWeek.paint(answer.table, sent, force);
            }
            if (answer && answer.strip && !DeskWeek.pending) {
                BookingStrip.paint(answer.strip);
            }
        }).always(function () {
            DeskWeek.inflight = null;
        });
    },

    paint: function (html, sent, force) {
        //a refresh already in flight when Arrange plan began must not wipe it
        if (this.pending || this.body().hasClass('es_sp_arranging')) {
            return;
        }
        //a click answered after this refresh was sent, or only just now, wins
        if (!force && this.answered && (this.answered > sent || Date.now() - this.answered < this.HOLD_MS)) {
            return;
        }
        if (this.shown === html) {
            return;
        }
        this.replace(html);
    },

    // Swap the table without losing anyone's place: the phone's chosen day,
    // the grid's tab stop, and keyboard focus if it was in the table.
    replace: function (html, focusKey) {
        let hadFocus = $.contains(this.body()[0], document.activeElement);

        this.shown = html;
        //a redraw ends Arrange plan (plan-editor.js): the editor was in the old
        //markup, and the week bar and strip it made inert are let go
        $('[data-es-sp-pe-inert]').removeAttr('inert data-es-sp-pe-inert');
        this.body().removeClass('es_sp_arranging').html(html);
        this.applyCol();

        if (focusKey) {
            this.focusKey = focusKey;
        }
        let $stop = this.setStop(this.cellFor(this.focusKey));

        if (focusKey || hadFocus) {
            //after a click whose desk cannot be pressed any more, the outcome is the thing to hear
            let $msg = this.body().find('#es_sp_result');
            ($stop && $stop.length ? $stop : $msg).trigger('focus');
        }
    },

    /* ------------------------------------------------------------ the grid */

    key: function ($btn) {
        return $btn.data('spaces-id') + '|' + $btn.data('date');
    },

    cellFor: function (key) {
        if (!key) {
            return $();
        }
        let parts = String(key).split('|');
        return this.body().find('button.es_sp_desk[data-spaces-id="' + parts[0] + '"][data-date="' + parts[1] + '"]');
    },

    visible: function ($btn) {
        return $btn.length && $btn[0].offsetParent !== null;
    },

    // Exactly one desk button in the table has tabindex 0. Prefer the given
    // one; else the first that can be pressed; else the first at all.
    setStop: function ($want) {
        let $all = this.body().find('button.es_sp_desk');
        if (!$all.length) {
            return null;
        }
        let $stop = this.visible($want) ? $want : $();
        if (!$stop.length) {
            $stop = $all.filter(function () { return this.offsetParent !== null && $(this).attr('aria-disabled') !== 'true'; }).first();
        }
        if (!$stop.length) {
            $stop = $all.filter(function () { return this.offsetParent !== null; }).first();
        }
        $all.attr('tabindex', '-1');
        $stop.attr('tabindex', '0');
        this.focusKey = $stop.length ? this.key($stop) : null;
        this.planSync();
        return $stop;
    },

    // The next desk button from $btn in a direction, skipping cells that hold
    // none (a holiday) and columns a phone is not showing.
    step: function ($btn, dRow, dCol) {
        let $rows = this.body().find('tbody tr');
        let $td = $btn.closest('td');
        let r = $rows.index($td.closest('tr'));
        let c = $td.parent().children('td').index($td);
        let width = $td.parent().children('td').length;

        for (let i = 0; i < 50; i++) {
            r += dRow;
            c += dCol;
            if (r < 0 || r >= $rows.length || c < 0 || c >= width) {
                return $();
            }
            let $next = $rows.eq(r).children('td').eq(c).find('button.es_sp_desk');
            if (this.visible($next)) {
                return $next;
            }
        }
        return $();
    },

    edge: function ($btn, which, wholeGrid) {
        let $scope = wholeGrid ? this.body().find('tbody') : $btn.closest('tr');
        let $btns = $scope.find('button.es_sp_desk').filter(function () { return this.offsetParent !== null; });
        return which === 'first' ? $btns.first() : $btns.last();
    },

    move: function ($to) {
        if ($to && $to.length) {
            this.setStop($to);
            $to.trigger('focus');
        }
    },

    /* ---------------------------------------------------------- floor plan */

    // Show the plan for the day of the focused cell (else the phone's day, else
    // the server's), and ring the focused desk. Each desk carries its state
    // for every day as data-s1 … data-s5, so this needs no request.
    planSync: function () {
        let $svg = this.body().find('svg.es_sp_plan');
        //while it is being arranged the editor owns each desk's class
        if (!$svg.length || this.body().hasClass('es_sp_arranging')) {
            return;
        }
        let $stop = this.cellFor(this.focusKey);
        let col = $stop.length ? $stop.closest('td').data('col')
            : (this.showCol || this.body().find('.es_sp_table').data('show-col') || $svg.data('col'));
        let desk = $stop.length ? String($stop.data('spaces-id')) : null;

        $svg.attr('data-col', col);
        $svg.find('g.es_sp_plan_desk').each(function () {
            let state = this.getAttribute('data-s' + col) || 'free';
            let ringed = desk !== null && this.getAttribute('data-spaces-id') === desk;
            this.setAttribute('class', 'es_sp_plan_desk es_sp_' + state + (ringed ? ' es_sp_plan_focus' : ''));
        });

        //the day, in words, for the eye and for the image's description
        let $head = this.body().find('th[data-col="' + col + '"]');
        let long = $head.find('.es_sp_colname .es_sp_sr').text().trim();
        let state = $head.hasClass('es_sp_holiday') ? 'office closed'
            : $head.hasClass('es_sp_past') ? 'a day that has passed'
            : $head.find('.es_sp_count').text().trim().replace(/ free$/, ' desks free');
        let hasRooms = String(this.body().find('.es_sp_table').data('has-rooms')) === '1';
        let locations = hasRooms ? 'Desk and room locations are listed below the plan.' : 'Desk locations are listed below the plan.';
        this.body().find('#es_sp_plan_day').text(long);
        this.body().find('#es_sp_plan_desc').text(long + ': ' + state + '. ' + locations);
    },

    /* -------------------------------------------------------------- phones */

    // The column a phone shows: the one picked, else the server's default.
    applyCol: function () {
        let $table = this.body().find('.es_sp_table');
        if (!$table.length) {
            return;
        }
        let col = this.showCol || $table.data('show-col');
        $table.attr('data-show-col', col);
        this.body().find('.es_sp_daybtn').each(function () {
            $(this).attr('aria-pressed', String($(this).data('col')) === String(col) ? 'true' : 'false');
        });
        this.planSync();
    },

    /* ------------------------------------------------------------- speech */

    // Say something through the page's live region. Emptied first, so the
    // same words twice in a row are still read.
    announce: function (text) {
        let live = document.getElementById('es_sp_live');
        if (!live || !text) {
            return;
        }
        live.textContent = '';
        setTimeout(function () { live.textContent = text; }, 50);
    }
};

/*
 * "Your upcoming bookings" (1.12.0). Redrawn from every week answer, keeping
 * focus on the same button when it is still there. Show jumps the table to
 * the booking's week and focuses its cell; Cancel cancels it and moves focus
 * to the next booking's Cancel, or to the strip's heading when none is left.
 */
var BookingStrip = {

    shown: null,

    wrap: function () {
        return $('#es_sp_upcoming_wrap');
    },

    paint: function (html, focusIndex) {
        if (!this.wrap().length || typeof html !== 'string') {
            return;
        }
        let active = document.activeElement;
        let inside = $.contains(this.wrap()[0], active);
        let keep = inside && $(active).is('button')
            ? {cls: $(active).hasClass('es_sp_cancel') ? 'es_sp_cancel' : 'es_sp_show', date: $(active).data('date'), desk: $(active).data('spaces-id')}
            : null;

        if (html !== this.shown) {
            this.shown = html;
            this.wrap().html(html);
        }

        if (typeof focusIndex === 'number') {
            let $cancels = this.wrap().find('.es_sp_cancel');
            ($cancels.length ? $cancels.eq(Math.min(focusIndex, $cancels.length - 1)) : $('#es_sp_upcoming_head')).trigger('focus');
        } else if (keep) {
            let $same = this.wrap().find('.' + keep.cls + '[data-date="' + keep.date + '"][data-spaces-id="' + keep.desk + '"]');
            ($same.length ? $same : $('#es_sp_upcoming_head')).trigger('focus');
        }
    }
};

/*
 * "Booking for: {name} · Change" (1.11.1).
 *
 * The picker (staff dropdown, guest email and name) is folded behind one line
 * that names whom the grid is drawn for. Change opens it, Done or Escape
 * closes it, and "Back to me" appears whenever the grid is for anyone but the
 * person signed in, when the line also turns yellow. The fields themselves are
 * unchanged, so DeskWeek.who() and the server read them exactly as before.
 *
 * Mirrors the server's rule (default_to_me()): a guest email wins; otherwise
 * the chosen staff member; a cleared dropdown means the person signed in.
 */
var BookingFor = {

    me: null,
    soon: null,
    said: null,

    init: function () {
        let $s = $('.es_sp_for');
        if (!$s.length) {
            return;
        }
        this.me = {id: String($s.data('me-id')), name: String($s.data('me-name'))};
        this.update(false);
    },

    // "Bruce, Kevin | bruce@…" as the dropdown lists people, to "Kevin Bruce"
    staffName: function (text) {
        let left = String(text).split('|')[0].trim();
        let parts = left.split(',');
        return parts.length > 1 ? parts[1].trim() + ' ' + parts[0].trim() : left;
    },

    current: function () {
        let email = ($('#user_other_email').val() || '').trim();
        let name = ($('#user_other_name').val() || '').trim();
        if (email) {
            return {name: name || email, guest: true, me: false};
        }
        let id = String($('#useridd').val() || '');
        if (id === '' || id === this.me.id) {
            return {name: this.me.name, guest: false, me: true};
        }
        return {name: this.staffName($('#useridd option:selected').text()), guest: false, me: false};
    },

    update: function (announce) {
        if (!this.me) {
            return;
        }
        let c = this.current();
        $('#es_sp_for_name').text(c.name);
        $('#es_sp_for_kind').text(c.guest ? '(guest)' : '');
        $('.es_sp_for').toggleClass('es_sp_for_other', !c.me);
        $('.es_sp_for_me').prop('hidden', c.me);

        let words = c.me ? 'Booking for yourself' : 'Booking for ' + c.name + (c.guest ? ', a guest' : '');
        if (announce && words !== this.said) {
            DeskWeek.announce(words);
        }
        this.said = words;
    },

    // after the current event, so the fields are read as they end up. An
    // update that is due to be said stays due when a quiet one (typing the
    // guest's name) replaces it before it runs.
    owed: false,
    updateSoon: function (announce) {
        this.owed = this.owed || !!announce;
        clearTimeout(this.soon);
        this.soon = setTimeout(function () {
            let say = BookingFor.owed;
            BookingFor.owed = false;
            BookingFor.update(say);
        }, 0);
    },

    open: function () {
        $('#es_sp_for_panel').prop('hidden', false);
        //select2 sized itself while the panel was hidden and wrote width:auto
        //inline; full width now that it can be measured
        $('#useridd').next('.select2-container').css('width', '100%');
        $('.es_sp_for_change').attr('aria-expanded', 'true');
        $('#useridd').trigger('focus');
    },

    close: function () {
        $('#es_sp_for_panel').prop('hidden', true);
        $('.es_sp_for_change').attr('aria-expanded', 'false').trigger('focus');
    },

    backToMe: function () {
        $('#user_other_email').val('');
        $('#user_other_name').val('');
        $('#useridd').val(this.me.id).trigger('change');
        $('.es_sp_for_change').trigger('focus');
    }
};

/*
 * Off-Site (1.14.0): the day panel in the core modal (es_modal), posted here
 * so the answer repaints the week the page is on, as a booking does. A
 * refused save answers {panel} and the panel is redrawn with the reason.
 */
const OffSitePanel = {
    back: null,   // the cell that opened it, focused again on close

    post: function (usemethod, data) {
        return $.ajax({
            url: document.location.href,
            type: 'POST',
            data: $.extend({
                'useclass': 'Spaces',
                'usemethod': usemethod,
                'action': 'ajax',
                'week_start': DeskWeek.body().data('datestart'),
                'cache': false
            }, DeskWeek.who(), data),
            cache: false
        });
    },

    content: function () {
        return $(es_modal_content_selector(es_modal_top_level() || 1));
    },

    open: function (date, forUser, $back) {
        this.back = $back || this.back;
        if (!es_modal_top_level()) {
            es_modal('', 'show', 'noscroll');
        }
        this.post('offsite_panel', {'date': date, 'offsite_user_id': forUser || ''}).done(function (html) {
            OffSitePanel.content().html(html);
            $('#es_sp_off_location').trigger('focus');
        }).fail(function () {
            OffSitePanel.failedRequest();
        });
    },

    // Return focus to the cell that opened the panel (set by open(), or by
    // reserve_desk() for the desk-hours form): used on a normal close AND
    // whenever the modal went away some other way (Escape, the core modal's
    // ✕, the backdrop) or the answer carried no table to focus into.
    restoreFocus: function () {
        if (this.back && this.back.length) {
            let $cell = DeskWeek.cellFor(DeskWeek.key(this.back));
            ($cell.length ? $cell : this.back).trigger('focus');
        }
        this.back = null;
    },

    close: function () {
        es_modal('', 'hide');
        this.restoreFocus();
    },

    // An ajax request for the panel, the save or the remove failed outright
    // (the server never answered: offline, timed out, a 500). Close the modal
    // only when it is showing nothing but the loading state — open() leaves
    // it empty until the panel arrives — so a failed re-fetch (the admin
    // picker, say) does not throw away a panel already on screen.
    failedRequest: function () {
        if (!this.content().find('#es_sp_offsite_panel').length) {
            es_modal('', 'hide');
            this.restoreFocus();
        }
        DeskWeek.announce('That did not go through. Check your connection and try again.');
    },

    // A JSON answer from save/remove/booking: repaint, or show the panel again.
    answered: function (answer) {
        if (answer && answer.signed_out) {
            es_modal('', 'hide');
            $('.desk_form').html(answer.signed_out);
            return;
        }
        if (answer && answer.panel) {
            this.content().html(answer.panel);
            if ($('#es_sp_off_error').length) {
                $('#es_sp_off_location').trigger('focus');
            }
            return;
        }
        let key = this.back ? DeskWeek.key(this.back) : null;
        es_modal('', 'hide');
        DeskWeek.answered = Date.now();
        if (answer && answer.table) {
            DeskWeek.replace(answer.table, key);
            this.back = null;
        } else {
            //a plain {message}, no table to focus into: the cell that opened
            //the panel is the next best thing (1.14.0 review fix)
            this.restoreFocus();
        }
        if (answer && answer.strip) {
            BookingStrip.paint(answer.strip);
        }
        DeskWeek.announce(answer && answer.message ? answer.message.text : '');
    }
};

/*
 * modal.js (core, read-only here) removes the modal's DOM outright on
 * Escape, the ✕ or the backdrop — there is no event of its own to hook
 * afterward. These run in the CAPTURE phase, so they see the panel's markup
 * BEFORE modal.js's own bubble-phase handler deletes it (capture always runs
 * before bubbling on the same ancestor, regardless of script load order),
 * and they restore focus once modal.js's removal has actually happened.
 */
function offsitePanelIsShowing() {
    return !!(OffSitePanel.back && OffSitePanel.content().find('#es_sp_offsite_panel, #es_sp_hours_form').length);
}

document.addEventListener('click', function (e) {
    if (offsitePanelIsShowing() && e.target.closest('.es_modal_close_x, .es_modal_screen_x, [data-dismiss="modal"]')) {
        setTimeout(function () { OffSitePanel.restoreFocus(); }, 0);
    }
}, true);

document.addEventListener('keyup', function (e) {
    if (e.which === 27 && offsitePanelIsShowing()) {
        setTimeout(function () { OffSitePanel.restoreFocus(); }, 0);
    }
}, true);

$(function () {
    $(document).on('submit', '#es_sp_offsite_form', function (e) {
        e.preventDefault();
        let data = {};
        $(this).serializeArray().forEach(function (f) { data[f.name] = f.value; });
        let person = $('#es_sp_off_person').val();
        if (person) {
            data['offsite_user_id'] = person;
        }
        OffSitePanel.post('save_offsite', data).done(function (raw) {
            OffSitePanel.answered(typeof raw === 'string' ? JSON.parse(raw) : raw);
        }).fail(function () {
            OffSitePanel.failedRequest();
        });
    });

    $(document).on('click', '#es_sp_offsite_remove', function () {
        let $form = $('#es_sp_offsite_form');
        OffSitePanel.post('remove_offsite', {
            'date': $form.find('input[name="date"]').val(),
            'offsite_user_id': $('#es_sp_off_person').val() || ''
        }).done(function (raw) {
            OffSitePanel.answered(typeof raw === 'string' ? JSON.parse(raw) : raw);
        }).fail(function () {
            OffSitePanel.failedRequest();
        });
    });

    $(document).on('click', '.es_sp_offsite_cancel', function () {
        OffSitePanel.close();
    });

    // an admin picked someone else: the panel for that person
    $(document).on('change', '#es_sp_off_person', function () {
        OffSitePanel.open($('#es_sp_offsite_panel').data('date'), $(this).val());
    });

    // the desk-hours step: book again, carrying the two times
    $(document).on('submit', '#es_sp_hours_form', function (e) {
        e.preventDefault();
        let $f = $(this);
        let $desk = DeskWeek.body().find('button.es_sp_desk[data-spaces-id="' + $f.data('spaces-id') + '"][data-date="' + $f.data('date') + '"]');
        let hours = {'desk_from': $('#es_sp_hours_from').val(), 'desk_to': $('#es_sp_hours_to').val()};
        es_modal('', 'hide');
        reserve_desk($desk, hours);
    });
});

$(function () {

    if (DeskWeek.body().length) {
        DeskWeek.start();
    }
    BookingFor.init();

    $(document).on('click', '.es_sp_for_change', function () {
        $('#es_sp_for_panel').prop('hidden') ? BookingFor.open() : BookingFor.close();
    });
    $(document).on('click', '.es_sp_for_done', function () {
        BookingFor.close();
    });
    $(document).on('click', '.es_sp_for_me', function () {
        BookingFor.backToMe();
    });
    $(document).on('keydown', '#es_sp_for_panel', function (e) {
        if (e.key === 'Escape') {
            e.preventDefault();
            BookingFor.close();
        }
    });
    $(document).on('input', '#user_other_name', function () {
        BookingFor.updateSoon(false);
    });

    BookingStrip.shown = BookingStrip.wrap().html();

    $(document).on('click', '#es_sp_upcoming_wrap .es_sp_show', function () {
        let date = $(this).data('date');
        DeskWeek.stop();
        get_week('next', DeskWeek.body().data('datestart'), date, $(this).data('spaces-id') + '|' + date);
    });

    $(document).on('click', '#es_sp_upcoming_wrap .es_sp_cancel', function () {
        let $b = $(this);
        if ($b.attr('aria-busy') === 'true') {
            return;
        }
        let index = BookingStrip.wrap().find('.es_sp_cancel').index($b);
        $b.attr('aria-busy', 'true').contents().first().replaceWith('Cancelling…');
        DeskWeek.pending = true;

        $.ajax({
            url: document.location.href,
            type: 'POST',
            dataType: 'json',
            cache: false,
            data: $.extend({
                'useclass': 'Spaces',
                'usemethod': 'add_desk_booking',
                'action': 'ajax',
                'spaces_id': $b.data('spaces-id'),
                'add_reservation': null,
                'date': $b.data('date'),
                'week_start': DeskWeek.body().data('datestart')
            }, DeskWeek.who())
        }).done(function (answer) {
            if (answer && answer.signed_out) {
                $('.desk_form').html(answer.signed_out);
                return;
            }
            DeskWeek.answered = Date.now();
            if (answer && answer.table) {
                DeskWeek.replace(answer.table);
            }
            if (answer && answer.strip) {
                BookingStrip.paint(answer.strip, index);
            }
            DeskWeek.announce(answer && answer.message ? answer.message.text : '');
        }).fail(function () {
            DeskWeek.announce('That did not go through. Check your connection and try again.');
            DeskWeek.refresh(true);
        }).always(function () {
            DeskWeek.pending = false;
        });
    });

    document.addEventListener('visibilitychange', function () {
        if (document.visibilityState === 'visible') {
            DeskWeek.refresh();
        }
        DeskWeek.schedule();
    });

    // A desk pressed: by click, Enter or Space (it is a <button>). One that is
    // aria-disabled can be reached and read, and does nothing.
    $(document).on('click', '#es_sp_weekbody button.es_sp_desk', function () {
        if ($(this).attr('aria-disabled') === 'true' || $(this).attr('aria-busy') === 'true') {
            return;
        }
        //the Off-Site row (1.14.0) opens the day's panel; every other cell books
        if (String($(this).data('spaces-id')) === 'offsite') {
            OffSitePanel.open($(this).data('date'), '', $(this));
            return;
        }
        reserve_desk($(this));
    });

    // Whichever desk has focus is the grid's way in from now on.
    $(document).on('focusin', '#es_sp_weekbody button.es_sp_desk', function () {
        DeskWeek.setStop($(this));
    });

    $(document).on('keydown', '#es_sp_weekbody button.es_sp_desk', function (e) {
        let $b = $(this);
        let $to = null;

        switch (e.key) {
            case 'ArrowRight': $to = DeskWeek.step($b, 0, 1); break;
            case 'ArrowLeft':  $to = DeskWeek.step($b, 0, -1); break;
            case 'ArrowDown':  $to = DeskWeek.step($b, 1, 0); break;
            case 'ArrowUp':    $to = DeskWeek.step($b, -1, 0); break;
            case 'Home':       $to = DeskWeek.edge($b, 'first', e.ctrlKey || e.metaKey); break;
            case 'End':        $to = DeskWeek.edge($b, 'last', e.ctrlKey || e.metaKey); break;
            default:           return;
        }
        e.preventDefault();
        DeskWeek.move($to);
    });

    // A desk on the floor plan, clicked: go to its cell, for the day the plan
    // is showing. A mouse shortcut only; the table is the way in by keyboard.
    $(document).on('click', '#es_sp_weekbody g.es_sp_plan_desk', function () {
        //while arranging, a click picks the desk up (plan-editor.js)
        if (DeskWeek.body().hasClass('es_sp_arranging')) {
            return;
        }
        let col = $(this).closest('svg').attr('data-col');
        let $cell = DeskWeek.body()
            .find('button.es_sp_desk[data-spaces-id="' + this.getAttribute('data-spaces-id') + '"]')
            .filter(function () { return String($(this).closest('td').data('col')) === String(col); });
        if ($cell.length) {
            DeskWeek.move($cell);
            $cell[0].scrollIntoView({block: 'center'});
        }
    });

    // A phone's day buttons: show that day's column, and keep the grid's
    // place on the same desk.
    $(document).on('click', '#es_sp_weekbody .es_sp_daybtn', function () {
        let col = $(this).data('col');
        let $current = DeskWeek.cellFor(DeskWeek.focusKey);
        DeskWeek.showCol = col;
        DeskWeek.applyCol();

        let $row = $current.length ? $current.closest('tr') : DeskWeek.body().find('tbody tr').first();
        DeskWeek.setStop($row.children('td[data-col="' + col + '"]').find('button.es_sp_desk'));
    });

    // Who the grid is drawn for changed. The week itself does not depend on
    // the person, so redraw it in place rather than jumping back to this week.
    $(document).on('change', '#useridd', function () {
        $('#user_other_email').val('');
        $('#user_other_name').val('');
        DeskWeek.refreshSoon();
        BookingFor.updateSoon(true);
    });

    $(document).on('blur', '#user_other_email', function () {
        //get current values
        let contents = $('#user_other_email').val();
        let contents2 = $('#user_other_name').val();

        //Only a guest email means "not a staff member". Leaving the field
        //EMPTY used to reset the staff dropdown too, so tabbing through it —
        //or pressing Escape in the picker — quietly switched the booking back
        //to the person signed in.
        if (!String(contents || '').trim()) {
            return;
        }

        //change selection of user drop (its change handler clears the guest fields)
        $('#useridd').prop("selectedIndex", 0).change();

        //...so put them back. refreshSoon() and updateSoon() run after this, and read them.
        $('#user_other_email').val(contents);
        $('#user_other_name').val(contents2);
    });

    $(document).on('click', '.date_navigator', function () {
        let direction = $(this).hasClass('date_previous') ? 'previous' : 'next';
        let current = DeskWeek.body().data('datestart');

        DeskWeek.stop();
        DeskWeek.body().attr('aria-busy', 'true');

        get_week(direction, current);
    });

});

function get_week(direction, current, weekOf, focusKey) {

    $.ajax({
        'url': document.location.href,
        'type': "POST",
        data: $.extend({
            'useclass': 'Spaces',
            'usemethod': 'week_navigator',
            'action': 'ajax',
            'direction': direction,
            'current_week_start': current,
            'week_of': weekOf || '',
            'cache': false
        }, DeskWeek.who()),
        'cache': false
    }).done(function (html) {
        $('.desk_form').html(html);
        DeskWeek.announce('Showing ' + $('#es_sp_weektitle').text().trim());
        DeskWeek.start();
        if (focusKey) {
            //"Show" in the strip: straight to the booking's cell
            let $cell = DeskWeek.cellFor(focusKey);
            DeskWeek.setStop($cell);
            $cell.trigger('focus');
            $cell[0] && $cell[0].scrollIntoView({block: 'center'});
        } else {
            //the arrow that was pressed has been replaced; focus its successor
            $('.desk_form .date_' + direction).trigger('focus');
        }
    });
}

function reserve_desk(deskObj, extra) {

    let key = DeskWeek.key(deskObj);
    //the button says what it does: 'cancel' on a desk booked for this person
    let add_reservation = $(deskObj).data('action') === 'cancel' ? null : 'add_reservation';

    DeskWeek.pending = true;
    $(deskObj).attr('aria-busy', 'true')
        .find('.es_sp_short').text(add_reservation ? 'Booking…' : 'Cancelling…');

    $.ajax({
        url: document.location.href,
        type: "POST",
        dataType: 'json',
        data: $.extend({
            'useclass': 'Spaces',
            'usemethod': 'add_desk_booking',
            'action': 'ajax',
            'spaces_id': $(deskObj).data('spaces-id'),
            'add_reservation': add_reservation,
            'date': $(deskObj).data('date'),
            'week_start': DeskWeek.body().data('datestart'),
            'cache': false
        }, DeskWeek.who(), extra || {}),
        cache: false
    }).done(function (answer) {
        if (answer && answer.signed_out) {
            $('.desk_form').html(answer.signed_out);
            return;
        }
        if (answer && answer.need_hours) {
            //off-site that day: ask when they will be at the desk, then book again
            $(deskObj).removeAttr('aria-busy');
            DeskWeek.shown = null;
            DeskWeek.refresh(true);
            OffSitePanel.back = $(deskObj);
            es_modal('', 'show', 'noscroll');
            OffSitePanel.content().html(answer.need_hours);
            $('#es_sp_hours_from').trigger('focus');
            return;
        }
        DeskWeek.answered = Date.now();
        if (answer && answer.table) {
            DeskWeek.replace(answer.table, key);
        }
        if (answer && answer.strip) {
            BookingStrip.paint(answer.strip);
        }
        DeskWeek.announce(answer && answer.message ? answer.message.text : '');
    }).fail(function () {
        $(deskObj).removeAttr('aria-busy');
        DeskWeek.announce('That did not go through. Check your connection and try again.');
        DeskWeek.shown = null;
        DeskWeek.refresh(true);
    }).always(function () {
        DeskWeek.pending = false;
    });
}
