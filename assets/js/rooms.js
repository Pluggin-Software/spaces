/*
 * Spaces Rooms (1.0.0): book a conference room by the hour.
 *
 * BookingFor (javascript.js) already drives the "Booking for" picker — this
 * screen renders the exact same ids and classes, so that script binds here
 * unchanged. This file only adds the room-specific pieces: reading the
 * rooms for the posted window (ajax_room_picks), and booking one
 * (submit_room_booking).
 */
var RoomBooking = {

    soon: null,
    preselected: false,

    $form: function () {
        return $('#es_sp_room_form');
    },

    $picks: function () {
        return $('#es_sp_room_picks');
    },

    who: function () {
        return {
            'user_other_email': $('#user_other_email').val(),
            'user_other_name': $('#user_other_name').val(),
            'user_id': $('#useridd').val()
        };
    },

    // "Ends on another day" is open only once its own date field is shown.
    window: function () {
        let dateFrom = $('#es_sp_room_date').val();
        let anotherDay = $('#es_sp_room_date_to_wrap').is(':visible');

        return {
            date_from: dateFrom,
            time_from: $('#es_sp_room_from').val(),
            date_to: anotherDay ? $('#es_sp_room_date_to').val() : dateFrom,
            time_to: $('#es_sp_room_to').val()
        };
    },

    announce: function (text) {
        let live = document.getElementById('es_sp_room_live');
        if (!live || !text) {
            return;
        }
        live.textContent = '';
        setTimeout(function () { live.textContent = text; }, 50);
    },

    // after the current event, so the fields are read as they end up
    refreshSoon: function () {
        clearTimeout(this.soon);
        this.soon = setTimeout(function () { RoomBooking.refresh(); }, 200);
    },

    refresh: function () {
        if (!this.$picks().length) {
            return;
        }

        $.ajax({
            url: document.location.href,
            type: 'POST',
            dataType: 'json',
            cache: false,
            global: false,
            data: $.extend({
                'useclass': 'Spaces',
                'usemethod': 'ajax_room_picks',
                'action': 'ajax'
            }, this.window())
        }).done(function (answer) {
            if (answer && typeof answer.html === 'string') {
                RoomBooking.$picks().html(answer.html);
                RoomBooking.applyPreselect();
            }
        });
    },

    book: function (spacesId, $btn) {
        if ($btn.attr('aria-busy') === 'true') {
            return;
        }
        $btn.attr('aria-busy', 'true');

        $.ajax({
            url: document.location.href,
            type: 'POST',
            dataType: 'json',
            cache: false,
            data: $.extend({
                'useclass': 'Spaces',
                'usemethod': 'submit_room_booking',
                'action': 'ajax',
                'spaces_id': spacesId,
                'reason': $('#es_sp_room_reason').val()
            }, this.window(), this.who())
        }).done(function (answer) {
            if (answer && answer.signed_out) {
                RoomBooking.$picks().html(answer.signed_out);
                return;
            }
            if (answer && typeof answer.html === 'string') {
                RoomBooking.$picks().html(answer.html);
                RoomBooking.applyPreselect();
            }
            RoomBooking.announce(answer && typeof answer.message === 'string' ? answer.message : '');
        }).fail(function () {
            RoomBooking.announce('That did not go through. Check your connection and try again.');
        }).always(function () {
            $btn.attr('aria-busy', 'false');
        });
    },

    // The room named by ?space= (rout_rooms()'s own `preselect`, cast and
    // checked server-side): highlighted and brought into view once, the
    // first time the picks list carries it.
    applyPreselect: function () {
        if (this.preselected) {
            return;
        }
        let id = String(this.$form().data('preselect') || '0');
        if (id === '0') {
            this.preselected = true;
            return;
        }
        let $row = this.$picks().find('.es_sp_room_pick[data-spaces-id="' + id + '"]');
        if ($row.length) {
            $row.addClass('es_sp_room_pick_selected');
            $row[0].scrollIntoView({block: 'center'});
            this.preselected = true;
        }
    }
};

$(function () {
    if (!RoomBooking.$form().length) {
        return;
    }

    RoomBooking.applyPreselect();

    $(document).on('change', '#es_sp_room_date, #es_sp_room_from, #es_sp_room_to, #es_sp_room_date_to, #useridd, #user_other_email', function () {
        RoomBooking.refreshSoon();
    });

    $(document).on('click', '.es_sp_room_another_day', function () {
        let $wrap = $('#es_sp_room_date_to_wrap');
        let opening = $wrap.is(':hidden');

        $wrap.prop('hidden', !opening);
        $(this).attr('aria-expanded', opening ? 'true' : 'false');

        if (opening && !$('#es_sp_room_date_to').val()) {
            $('#es_sp_room_date_to').val($('#es_sp_room_date').val());
        }

        RoomBooking.refreshSoon();
    });

    $(document).on('click', '.es_sp_room_book', function () {
        RoomBooking.book($(this).data('spaces-id'), $(this));
    });
});
