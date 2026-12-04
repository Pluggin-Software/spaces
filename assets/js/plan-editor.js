/*
 * Spaces: Arrange plan (moved from Desk Reservations 1.16.1; rooms added in
 * Spaces 1.0.0).
 *
 * An admin's in-place editor for the floor plan under the week table. Arrange
 * plan (or, with no plan yet, Add a floor plan) puts #es_sp_weekbody into
 * arranging mode (class es_sp_arranging, which javascript.js reads to stop
 * redrawing the week and to leave a click on a desk alone) and opens a panel
 * beside the plan: the picture's upload and alt text, the tray of desks and
 * rooms not on the plan (a room wears a "Room" badge), the caption, the
 * locations as text with Write it for me, and Save layout / Cancel.
 *
 * Desks and rooms are the same to the editor: an item is any svg g carrying
 * data-spaces-id (ITEM). A room comes from the server wrapped in a link to
 * its booking (a.es_sp_plan_room); arranging unwraps it, so a click while
 * arranging never follows the link — Cancel and Save both redraw the plan
 * from the server, link and all.
 *
 * Positions are percents of the picture, as stored: x and w of its width, y
 * and h of its height. The svg's viewBox is 100 wide and 100 x ratio tall, so
 * on screen a y or h is the percent times the ratio.
 *
 * Desks move by pointer (drag the box; drag its corner handle to resize; drop
 * it on the tray to take it off) or by keyboard (Tab to a box, arrows move it
 * 0.5, Shift+arrows 5, Delete or Backspace takes it off; Enter on a tray desk
 * puts it in the middle). Every box is kept inside the plan as FloorPlan::clean
 * keeps it on the server.
 *
 * An upload (ajax_plan_upload) is stored on disk at once, but waits there —
 * it previews in the editor and is remembered by its file id, without
 * touching the plan the page shows anyone else. Save layout (ajax_plan_save)
 * posts that file id along with everything else and answers the week
 * redrawn, which is the only point the new picture actually becomes the
 * plan. Cancel puts the markup back as it was and, if an upload is still
 * waiting, posts ajax_plan_discard for it (fire and forget) so it is not
 * left on disk unused; uploading again before Save discards the first one
 * the same way. Every post goes through $.ajax to the page, as
 * javascript.js does, so csrf.js's XMLHttpRequest hook adds the token; the
 * field is named as well, for the multipart upload.
 */
(function ($) {
    'use strict';

    var MAX_BYTES = 5 * 1024 * 1024;
    var SVGNS = 'http://www.w3.org/2000/svg';
    var NEW_SIZE = 8;   // a desk placed from the tray: 8% of the width, square on the picture
    var NEW_ROOM_SIZE = 16; // a room placed from the tray: twice a desk's
    var ITEM = 'g[data-spaces-id]'; // a desk or a room on the plan

    function clamp(v, min, max) {
        return Math.max(min, Math.min(max, v));
    }

    function round3(v) {
        return Math.round(v * 1000) / 1000;
    }

    function token() {
        return typeof window.es_csrf_token === 'function' ? window.es_csrf_token() : '';
    }

    // FloorPlan::clean, for one box
    function clean(box) {
        var w = clamp(box.w, 2, 50);
        var h = clamp(box.h, 2, 50);
        return {
            x: round3(clamp(box.x, 0, 100 - w)),
            y: round3(clamp(box.y, 0, 100 - h)),
            w: round3(w),
            h: round3(h)
        };
    }

    function same(a, b) {
        if (a === null || b === null) {
            return a === b;
        }
        return a.x === b.x && a.y === b.y && a.w === b.w && a.h === b.h;
    }

    // FloorPlan::rows: top to bottom, a desk joins the row it overlaps
    // vertically, otherwise starts a new one; each row left to right
    function rows(desks) {
        var sorted = desks.slice().sort(function (a, b) { return a.y - b.y; });
        var out = [];
        var current = [];
        var bottom = 0;

        sorted.forEach(function (desk) {
            if (!current.length || desk.y >= bottom) {
                if (current.length) {
                    out.push(current);
                }
                current = [desk];
                bottom = desk.y + desk.h;
            } else {
                current.push(desk);
                bottom = Math.max(bottom, desk.y + desk.h);
            }
        });
        if (current.length) {
            out.push(current);
        }
        out.forEach(function (row) {
            row.sort(function (a, b) { return a.x - b.x; });
        });
        return out;
    }

    // FloorPlan::text, word for word: the desks' rows, the rooms on the
    // plan, then what is not on it
    function planText(placed, unplacedLabels, roomLabels) {
        var lines = rows(placed).map(function (row, i) {
            return 'Row ' + (i + 1) + ', from left: ' + row.map(function (d) { return d.label; }).join(', ') + '.';
        });
        if (roomLabels.length) {
            lines.push('Rooms: ' + roomLabels.join(', ') + '.');
        }
        if (unplacedLabels.length) {
            lines.push('Not on the plan: ' + unplacedLabels.join(', ') + '.');
        }
        return lines.join('\n');
    }

    var PANEL =
        '<section class="es_sp_plan_editor" aria-labelledby="es_sp_pe_head">' +
            '<h4 id="es_sp_pe_head" class="es_sp_pe_head" tabindex="-1">Arrange plan</h4>' +
            '<p id="es_sp_pe_status" class="es_sp_pe_status" role="status"></p>' +
            '<div class="es_sp_pe_part">' +
                '<label for="es_sp_pe_file">Picture of your office <span class="es_sp_pe_hint">PNG or JPG, up to 5 MB</span></label>' +
                '<input type="file" id="es_sp_pe_file" accept="image/png,image/jpeg">' +
                '<button type="button" class="btn btn-default" id="es_sp_pe_upload" aria-describedby="es_sp_pe_upload_help">Upload</button>' +
                '<p id="es_sp_pe_upload_help" class="es_sp_pe_hint">The new picture is used once you press Save layout.</p>' +
            '</div>' +
            '<fieldset class="es_sp_pe_needs">' +
                '<legend class="es_sp_sr">The plan</legend>' +
                '<div class="es_sp_pe_part">' +
                    '<label for="es_sp_pe_alt">The picture in a few words</label>' +
                    '<input type="text" id="es_sp_pe_alt" class="form-control" maxlength="255" placeholder="Office floor plan">' +
                '</div>' +
                '<div class="es_sp_pe_part es_sp_pe_trayzone">' +
                    '<h5 id="es_sp_pe_tray_head" class="es_sp_pe_label">Not on the plan</h5>' +
                    '<p id="es_sp_pe_tray_help" class="es_sp_pe_hint">Drag a desk or room onto the plan, or select it to put it in the middle. Drag one back here to take it off the plan.</p>' +
                    '<ul class="es_sp_plan_tray" aria-labelledby="es_sp_pe_tray_head" aria-describedby="es_sp_pe_tray_help"></ul>' +
                    '<p class="es_sp_pe_tray_none es_sp_pe_hint">Every desk and room is on the plan.</p>' +
                '</div>' +
                '<div class="es_sp_pe_part">' +
                    '<label for="es_sp_pe_caption">Caption under the plan</label>' +
                    '<input type="text" id="es_sp_pe_caption" class="form-control" maxlength="255">' +
                '</div>' +
                '<div class="es_sp_pe_part">' +
                    '<label for="es_sp_pe_text">Desk and room locations as text</label>' +
                    '<textarea id="es_sp_pe_text" class="form-control" rows="4" maxlength="4000" aria-describedby="es_sp_pe_text_help"></textarea>' +
                    '<p id="es_sp_pe_text_help" class="es_sp_pe_hint">For anyone who cannot see the plan. Left as written for you, it keeps up with the plan.</p>' +
                    '<button type="button" class="btn btn-default btn-sm" id="es_sp_pe_write">Write it for me</button>' +
                '</div>' +
            '</fieldset>' +
            '<div class="es_sp_pe_actions">' +
                '<button type="button" class="btn btn-primary" id="es_sp_pe_save">Save layout</button>' +
                '<button type="button" class="btn btn-default" id="es_sp_pe_cancel">Cancel</button>' +
            '</div>' +
            '<p class="es_sp_pe_hint">On the plan, drag a desk or room to move it and drag its corner to resize it. By keyboard, Tab to one and use the arrow keys (with Shift to move further); Delete takes it off the plan.</p>' +
        '</section>';

    var Plan = {

        saved: null,        // #es_sp_weekbody's markup when arranging began, for Cancel
        pendingFileId: null, // a core_files id waiting to become the plan, from an upload not yet saved
        uploadXhr: null,    // the in-flight upload's jqXHR, so Cancel can abort it
        committedImage: null, // {url, ratio} of the picture actually on the plan when arranging began
        svg: null,
        ratio: 0.75,
        desks: {},       // id -> {label, long, room, box: {x, y, w, h} | null}: every desk and room
        start: {},       // id -> the box as saved (null: not on the plan)
        order: [],       // ids in the order the tray lists them
        rank: {},        // id -> its place in the spaces list (server order: desks, then rooms), for the tray
        drag: null,
        autoText: null,  // the generated text the textarea holds, while nobody has edited it

        body: function () {
            return DeskWeek.body();
        },

        on: function () {
            return this.body().hasClass('es_sp_arranging') && this.body().find('.es_sp_plan_editor').length > 0;
        },

        /* -------------------------------------------------------- begin, end */

        begin: function () {
            let $body = this.body();
            if (this.on() || !$body.length) {
                return;
            }
            let $fig = $body.find('figure.es_sp_plan_fig');
            let $empty = $body.find('.es_sp_plan_empty');
            let $src = $fig.length ? $fig : $empty;
            if (!$src.length) {
                return;
            }

            this.saved = $body.html();
            this.pendingFileId = null;
            this.uploadXhr = null;
            this.committedImage = null;
            this.desks = {};
            this.start = {};
            this.order = [];
            this.rank = {};
            this.drag = null;
            this.svg = null;

            let caption = String($src.attr('data-caption') || '');
            let stored = String($src.attr('data-text') || '');
            let alt = String($src.attr('data-alt') || '');

            if (!$fig.length) {
                $fig = $('<figure id="map" class="es_sp_plan_fig"></figure>')
                    .append($('<h4 class="es_sp_plan_head"></h4>').text('Floor plan'))
                    .append('<div class="es_sp_plan_wrap"><p class="es_sp_pe_none">Upload a picture of your office to start.</p></div>');
                $empty.replaceWith($fig);
            }

            let svg = $fig.find('svg.es_sp_plan')[0];
            if (svg) {
                this.svg = svg;
                this.ratio = parseFloat(svg.getAttribute('data-ratio')) || 0.75;
                let committedImg = svg.querySelector('image.es_sp_plan_img');
                this.committedImage = {url: committedImg ? committedImg.getAttribute('href') : null, ratio: this.ratio};
                $(svg).find(ITEM).each(function () {
                    let id = this.getAttribute('data-spaces-id');
                    let text = this.querySelector('text');
                    let box = {
                        x: parseFloat(this.getAttribute('data-x')),
                        y: parseFloat(this.getAttribute('data-y')),
                        w: parseFloat(this.getAttribute('data-w')),
                        h: parseFloat(this.getAttribute('data-h'))
                    };
                    Plan.desks[id] = {
                        label: text ? text.textContent.trim() : id,
                        long: !!(text && text.classList.contains('es_sp_plan_long')),
                        room: this.getAttribute('data-kind') === 'room',
                        box: box
                    };
                    Plan.start[id] = $.extend({}, box);
                    Plan.rank[id] = parseInt(this.getAttribute('data-rank'), 10) || 0;
                });
            }

            let tpl = document.getElementById('es_sp_plan_unplaced');
            if (tpl && tpl.content) {
                tpl.content.querySelectorAll('li[data-spaces-id]').forEach(function (li) {
                    let id = li.getAttribute('data-spaces-id');
                    let label = li.getAttribute('data-label') || id;
                    //the server's FloorPlan::label() says which labels take the small type
                    Plan.desks[id] = {label: label, long: li.getAttribute('data-long') === '1', room: li.getAttribute('data-kind') === 'room', box: null};
                    Plan.start[id] = null;
                    Plan.rank[id] = parseInt(li.getAttribute('data-rank'), 10) || 0;
                    Plan.order.push(id);
                });
            }

            // a desk that already carried a saved position from before there
            // was any picture at all: not drawn (there was no svg to draw it
            // on) and not in the tray either (it is not unplaced), so without
            // this it would simply vanish. picture() draws it once a picture
            // exists. Skipped for anything the svg above already gave us.
            let placedTpl = document.getElementById('es_sp_plan_placed');
            if (placedTpl && placedTpl.content) {
                placedTpl.content.querySelectorAll('li[data-spaces-id]').forEach(function (li) {
                    let id = li.getAttribute('data-spaces-id');
                    if (Plan.desks[id]) {
                        return;
                    }
                    let box = {
                        x: parseFloat(li.getAttribute('data-x')),
                        y: parseFloat(li.getAttribute('data-y')),
                        w: parseFloat(li.getAttribute('data-w')),
                        h: parseFloat(li.getAttribute('data-h'))
                    };
                    Plan.desks[id] = {label: li.getAttribute('data-label') || id, long: li.getAttribute('data-long') === '1', room: li.getAttribute('data-kind') === 'room', box: box};
                    Plan.start[id] = $.extend({}, box);
                    Plan.rank[id] = parseInt(li.getAttribute('data-rank'), 10) || 0;
                });
            }

            $fig.find('.es_sp_plan_wrap').after(PANEL);
            $('#es_sp_pe_alt').val(alt);
            $('#es_sp_pe_caption').val(caption);
            this.autoText = null;
            if (stored !== '') {
                $('#es_sp_pe_text').val(stored);
            } else {
                this.writeText();
            }

            //the rest of the week cannot be pressed while the plan is arranged,
            //nor the week changed under it; DeskWeek.replace() lets them go
            $body.children().not($fig).not('template').attr('inert', '');
            $('.es_sp_weekbar, #es_sp_upcoming_wrap').attr({'inert': '', 'data-es-sp-pe-inert': ''});
            $body.addClass('es_sp_arranging');

            if (this.svg) {
                this.prepareSvg();
            }
            this.renderTray();
            this.ready();
            $('#es_sp_pe_head').trigger('focus');
            DeskWeek.announce('Arranging the plan');
        },

        cancel: function () {
            let html = this.saved;
            let pending = this.pendingFileId;
            this.drag = null;
            $('.es_sp_plan_ghost').remove();
            //stop a reply that has not arrived yet from previewing on, and
            //staging a file id for, an editor that is about to close. A
            //reply already on its way when abort() is called still reaches
            //the done handler below, which checks this.saved itself.
            if (this.uploadXhr) {
                this.uploadXhr.abort();
                this.uploadXhr = null;
            }
            if (html === null) {
                return;
            }
            //the plan was never touched server-side (the upload only staged a
            //file), so putting the pre-arranging markup back is enough on its
            //own; no re-fetch needed
            DeskWeek.replace(html);
            this.saved = null;
            this.pendingFileId = null;
            if (pending) {
                this.discard(pending);
            }
            this.body().find('[data-plan-arrange]').first().trigger('focus');
        },

        // an uploaded picture nobody saved: removed fire-and-forget, so
        // leaving the editor never leaves it on disk unused
        discard: function (fileId) {
            $.ajax({
                url: document.location.href,
                type: 'POST',
                dataType: 'json',
                cache: false,
                data: {
                    'useclass': 'Spaces',
                    'usemethod': 'ajax_plan_discard',
                    'action': 'ajax',
                    '_token': token(),
                    'plan_file_id': fileId
                }
            });
        },

        // the parts that need a picture, on once there is one
        ready: function () {
            let has = !!this.svg;
            $('.es_sp_pe_needs').prop('disabled', !has);
            $('#es_sp_pe_save').prop('disabled', !has);
            $('.es_sp_plan_editor').toggleClass('es_sp_pe_nopic', !has);
        },

        say: function (text, isError) {
            $('#es_sp_pe_status').text(text || '').toggleClass('es_sp_pe_error', !!isError);
        },

        /* ----------------------------------------------------------- the svg */

        prepareSvg: function () {
            let svg = this.svg;
            svg.setAttribute('role', 'group');
            svg.removeAttribute('aria-labelledby');
            svg.setAttribute('aria-label', 'Floor plan being arranged');
            //a room's link to its booking: unwrapped while arranging, so
            //dragging or pressing a room never follows it
            svg.querySelectorAll('a.es_sp_plan_room').forEach(function (a) {
                while (a.firstChild) {
                    a.parentNode.insertBefore(a.firstChild, a);
                }
                a.remove();
            });
            $(svg).find(ITEM).each(function () {
                Plan.prepareDesk(this);
                Plan.paint(this.getAttribute('data-spaces-id'));
            });
        },

        prepareDesk: function (g) {
            let id = g.getAttribute('data-spaces-id');
            g.setAttribute('tabindex', '0');
            g.setAttribute('role', 'button');
            g.setAttribute('aria-label', this.noun(id) + ' ' + this.desks[id].label + ', on the plan');
            if (!g.querySelector('rect.es_sp_plan_handle')) {
                let handle = document.createElementNS(SVGNS, 'rect');
                handle.setAttribute('class', 'es_sp_plan_handle');
                handle.setAttribute('width', '2');
                handle.setAttribute('height', '2');
                g.appendChild(handle);
            }
        },

        deskEl: function (id) {
            return this.svg ? this.svg.querySelector('g[data-spaces-id="' + id + '"]') : null;
        },

        // what to call an item out loud: Desk or Room
        noun: function (id) {
            return this.desks[id] && this.desks[id].room ? 'Room' : 'Desk';
        },

        // draw one desk's box where its percents say, in viewBox units
        paint: function (id) {
            let g = this.deskEl(id);
            let box = this.desks[id] && this.desks[id].box;
            if (!g || !box) {
                return;
            }
            let r = this.ratio;
            let rect = g.querySelector('rect:not(.es_sp_plan_handle)');
            let text = g.querySelector('text');
            let handle = g.querySelector('rect.es_sp_plan_handle');

            rect.setAttribute('x', box.x);
            rect.setAttribute('y', round3(box.y * r));
            rect.setAttribute('width', box.w);
            rect.setAttribute('height', round3(box.h * r));
            if (text) {
                text.setAttribute('x', round3(box.x + box.w / 2));
                text.setAttribute('y', round3((box.y + box.h / 2) * r));
            }
            if (handle) {
                handle.setAttribute('x', round3(box.x + box.w - 1));
                handle.setAttribute('y', round3((box.y + box.h) * r - 1));
            }
            g.setAttribute('data-x', box.x);
            g.setAttribute('data-y', box.y);
            g.setAttribute('data-w', box.w);
            g.setAttribute('data-h', box.h);
        },

        newDesk: function (id) {
            let g = document.createElementNS(SVGNS, 'g');
            g.setAttribute('class', this.desks[id].room ? 'es_sp_plan_roombox' : 'es_sp_plan_desk es_sp_free');
            g.setAttribute('data-spaces-id', id);
            if (this.desks[id].room) {
                g.setAttribute('data-kind', 'room');
            }
            let rect = document.createElementNS(SVGNS, 'rect');
            rect.setAttribute('rx', '0.8');
            let text = document.createElementNS(SVGNS, 'text');
            if (this.desks[id].long) {
                text.setAttribute('class', 'es_sp_plan_long');
            }
            text.textContent = this.desks[id].label;
            g.appendChild(rect);
            g.appendChild(text);
            this.svg.appendChild(g);
            this.prepareDesk(g);
            return g;
        },

        // a stored picture: draw the plan in its shape, building it if there was none
        picture: function (url, ratio) {
            this.ratio = ratio > 0 ? ratio : 0.75;
            let height = round3(100 * this.ratio);

            if (!this.svg) {
                let svg = document.createElementNS(SVGNS, 'svg');
                svg.setAttribute('class', 'es_sp_plan');
                svg.setAttribute('data-can-arrange', '');
                let img = document.createElementNS(SVGNS, 'image');
                img.setAttribute('class', 'es_sp_plan_img');
                img.setAttribute('x', '0');
                img.setAttribute('y', '0');
                img.setAttribute('width', '100');
                img.setAttribute('preserveAspectRatio', 'none');
                svg.appendChild(img);
                this.body().find('.es_sp_plan_wrap').empty().append(svg);
                this.svg = svg;
            }
            this.svg.setAttribute('viewBox', '0 0 100 ' + height);
            this.svg.setAttribute('data-ratio', this.ratio);
            let img = this.svg.querySelector('image.es_sp_plan_img');
            img.setAttribute('href', url);
            img.setAttribute('height', height);

            // a desk that already carried a saved position before there was
            // any picture (es_sp_plan_placed) is drawn now that one exists,
            // rather than staying invisible on both the plan and the tray;
            // prepareSvg() below paints it along with every other desk
            let plan = this;
            Object.keys(this.desks).forEach(function (id) {
                if (plan.desks[id].box && !plan.deskEl(id)) {
                    plan.newDesk(id);
                }
            });

            this.prepareSvg();
            this.renderTray();
            this.ready();
        },

        // client coordinates to percents of the picture
        point: function (e) {
            let pt = this.svg.createSVGPoint();
            pt.x = e.clientX;
            pt.y = e.clientY;
            let p = pt.matrixTransform(this.svg.getScreenCTM().inverse());
            return {x: p.x, y: p.y / this.ratio};
        },

        overTray: function (e) {
            let el = document.elementFromPoint(e.clientX, e.clientY);
            return !!(el && el.closest('.es_sp_pe_trayzone'));
        },

        overPlan: function (e) {
            let el = document.elementFromPoint(e.clientX, e.clientY);
            return !!(el && this.svg && el.closest('svg.es_sp_plan') === this.svg);
        },

        /* -------------------------------------------------- placing, moving */

        select: function (id) {
            if (!this.svg) {
                return;
            }
            this.svg.querySelectorAll('g.es_sp_plan_selected').forEach(function (g) {
                g.classList.remove('es_sp_plan_selected');
            });
            let g = this.deskEl(id);
            if (g) {
                g.classList.add('es_sp_plan_selected');
            }
        },

        // a tray desk onto the plan, centered on a point (the middle if none)
        place: function (id, at) {
            if (!this.svg || !this.desks[id] || this.desks[id].box) {
                return null;
            }
            let size = this.desks[id].room ? NEW_ROOM_SIZE : NEW_SIZE;
            let w = size;
            let h = size / this.ratio;
            let c = at || {x: 50, y: 50};
            this.desks[id].box = clean({x: c.x - w / 2, y: c.y - h / 2, w: w, h: h});
            let g = this.newDesk(id);
            this.paint(id);
            this.renderTray();
            this.select(id);
            this.say('');
            this.syncText();
            return g;
        },

        unplace: function (id, focusTray) {
            if (!this.desks[id] || !this.desks[id].box) {
                return;
            }
            this.desks[id].box = null;
            let g = this.deskEl(id);
            if (g) {
                g.remove();
            }
            if (this.order.indexOf(id) < 0) {
                // insert where this desk belongs among the others already in
                // the tray, by its place in the Desks list (data-rank), not
                // always at the end
                let rank = this.rank[id] || 0;
                let at = this.order.length;
                for (let i = 0; i < this.order.length; i++) {
                    if ((this.rank[this.order[i]] || 0) > rank) {
                        at = i;
                        break;
                    }
                }
                this.order.splice(at, 0, id);
            }
            this.renderTray();
            this.syncText();
            if (focusTray) {
                this.body().find('.es_sp_plan_tray li[data-spaces-id="' + id + '"]').trigger('focus');
            }
            DeskWeek.announce(this.noun(id) + ' ' + this.desks[id].label + ' is off the plan');
        },

        renderTray: function () {
            let $ul = this.body().find('.es_sp_plan_tray').empty();
            let left = 0;
            this.order.forEach(function (id) {
                if (Plan.desks[id] && Plan.desks[id].box === null) {
                    let $li = $('<li class="es_sp_plan_chip" tabindex="0" role="button"></li>')
                        .attr('data-spaces-id', id)
                        .text(Plan.desks[id].label);
                    if (Plan.desks[id].room) {
                        //said as "Room Board Room"; the badge is for the eye
                        $li.attr('aria-label', 'Room ' + Plan.desks[id].label)
                            .append(' ', $('<span class="es_sp_pe_badge" aria-hidden="true"></span>').text('Room'));
                    }
                    $ul.append($li);
                    left++;
                }
            });
            this.body().find('.es_sp_pe_tray_none').prop('hidden', left > 0);
        },

        // "Write it for me": the text from where the desks are now, remembered
        // as generated so it keeps following the plan until someone edits it
        writeText: function () {
            this.autoText = this.text();
            $('#es_sp_pe_text').val(this.autoText);
        },

        // after a desk is placed, moved or taken off: an untouched generated
        // text follows it
        syncText: function () {
            if (this.autoText !== null && $('#es_sp_pe_text').val() === this.autoText) {
                this.writeText();
            }
        },

        // the desks and rooms as the text version reads them, from where they
        // are now: desks in rows, rooms named in the spaces list's order
        text: function () {
            let placed = [];
            let rooms = [];
            let unplaced = [];
            Object.keys(this.desks).forEach(function (id) {
                let d = Plan.desks[id];
                if (d.box && d.room) {
                    rooms.push(id);
                } else if (d.box) {
                    placed.push({id: id, label: d.label, x: d.box.x, y: d.box.y, w: d.box.w, h: d.box.h});
                }
            });
            rooms.sort(function (a, b) { return (Plan.rank[a] || 0) - (Plan.rank[b] || 0); });
            this.order.forEach(function (id) {
                if (Plan.desks[id] && Plan.desks[id].box === null) {
                    unplaced.push(Plan.desks[id].label);
                }
            });
            return planText(placed, unplaced, rooms.map(function (id) { return Plan.desks[id].label; }));
        },

        /* ------------------------------------------------------ upload, save */

        upload: function () {
            let input = document.getElementById('es_sp_pe_file');
            let file = input && input.files && input.files[0];
            if (!file) {
                this.say('Choose a picture of your office to upload.', true);
                return;
            }
            if (!/^image\/(png|jpeg)$/.test(file.type)) {
                this.say('The floor plan must be a PNG or JPEG picture.', true);
                return;
            }
            //over PHP's limit the post arrives with nothing in it, so say it here
            if (file.size > MAX_BYTES) {
                this.say('That picture is over 5 MB. Save it smaller and try again.', true);
                return;
            }

            let form = new FormData();
            form.append('useclass', 'Spaces');
            form.append('usemethod', 'ajax_plan_upload');
            form.append('action', 'ajax');
            form.append('_token', token());
            form.append('plan', file);

            let $btn = $('#es_sp_pe_upload').prop('disabled', true).text('Uploading…');
            this.say('');

            //uploading again before Save discards whatever this editor
            //already has waiting, rather than leaving it on disk unused
            let replacedPending = this.pendingFileId;

            this.uploadXhr = $.ajax({
                url: document.location.href,
                type: 'POST',
                data: form,
                processData: false,
                contentType: false,
                dataType: 'json',
                cache: false
            }).done(function (answer) {
                Plan.uploadXhr = null;
                //the editor closed (Cancel, or a Save that already finished)
                //while this was in flight: nobody is left to use the staged
                //picture, so it is discarded rather than left on disk, and
                //neither pendingFileId nor the preview is touched on a
                //closed editor
                if (Plan.saved === null) {
                    if (answer && answer.file_id) {
                        Plan.discard(answer.file_id);
                    }
                    return;
                }
                if (!answer || answer.error || !answer.image || !answer.file_id) {
                    Plan.say(answer && answer.error ? answer.error : "The picture didn't arrive. Try again.", true);
                    return;
                }
                if (replacedPending) {
                    Plan.discard(replacedPending);
                }
                Plan.pendingFileId = answer.file_id;
                Plan.picture(String(answer.image), parseFloat(answer.ratio));
                input.value = '';
                Plan.say(Plan.order.length ? 'Picture ready. Now put the desks and rooms on it, then Save layout.' : 'Picture ready. Press Save layout to use it.');
            }).fail(function (jqXHR, textStatus) {
                Plan.uploadXhr = null;
                if (textStatus === 'abort') {
                    return;
                }
                if (textStatus === 'parsererror') {
                    Plan.say("You've been signed out. Sign in again and retry.", true);
                } else {
                    Plan.say('That did not go through. Check your connection and try again.', true);
                }
            }).always(function () {
                $btn.prop('disabled', false).text('Upload');
            });
        },

        save: function () {
            let positions = {};
            Object.keys(this.desks).forEach(function (id) {
                if (!same(Plan.desks[id].box, Plan.start[id])) {
                    positions[id] = Plan.desks[id].box;
                }
            });

            //generated text nobody has edited, or text that matches what the
            //plan would say on its own, is sent blank: the server then writes
            //it from the positions, so it keeps up as desks move later
            let text = String($('#es_sp_pe_text').val() || '');
            if (text === this.autoText || text.trim() === this.text().trim()) {
                text = '';
            }

            let $btn = $('#es_sp_pe_save').prop('disabled', true).text('Saving…');
            this.say('');

            $.ajax({
                url: document.location.href,
                type: 'POST',
                dataType: 'json',
                cache: false,
                data: $.extend({
                    'useclass': 'Spaces',
                    'usemethod': 'ajax_plan_save',
                    'action': 'ajax',
                    '_token': token(),
                    'positions': JSON.stringify(positions),
                    'plan_file_id': this.pendingFileId || '',
                    'caption': String($('#es_sp_pe_caption').val() || ''),
                    'text': text,
                    'alt': String($('#es_sp_pe_alt').val() || ''),
                    'week_start': DeskWeek.body().data('datestart')
                }, DeskWeek.who())
            }).done(function (answer) {
                if (answer && answer.signed_out) {
                    $('[data-es-sp-pe-inert]').removeAttr('inert data-es-sp-pe-inert');
                    DeskWeek.stop();
                    $('.desk_form').html(answer.signed_out);
                    return;
                }
                if (!answer || answer.error || !answer.table) {
                    //the pending upload this editor was holding onto is gone
                    //server-side (another save already used it, or it was
                    //discarded elsewhere): keep posting that same dead id
                    //would refuse every Save from here on, so it is dropped
                    //and the preview goes back to whatever picture is really
                    //on the plan
                    if (answer && answer.error && Plan.pendingFileId && /no longer available/.test(answer.error)) {
                        Plan.pendingFileId = null;
                        if (Plan.committedImage && Plan.committedImage.url) {
                            Plan.picture(Plan.committedImage.url, Plan.committedImage.ratio);
                        } else {
                            Plan.svg = null;
                            Plan.body().find('.es_sp_plan_wrap').empty().append('<p class="es_sp_pe_none">Upload a picture of your office to start.</p>');
                            Plan.ready();
                        }
                    }
                    Plan.say(answer && answer.error ? answer.error : 'The layout did not save. Try again.', true);
                    $btn.prop('disabled', false).text('Save layout');
                    return;
                }
                Plan.saved = null;
                Plan.pendingFileId = null;
                Plan.drag = null;
                DeskWeek.answered = Date.now();
                DeskWeek.replace(answer.table);
                if (answer.strip) {
                    BookingStrip.paint(answer.strip);
                }
                let $msg = DeskWeek.body().find('#es_sp_result');
                ($msg.length ? $msg : DeskWeek.body().find('[data-plan-arrange]').first()).trigger('focus');
                DeskWeek.announce(answer.message ? answer.message.text : '');
            }).fail(function (jqXHR, textStatus) {
                if (textStatus === 'parsererror') {
                    Plan.say("You've been signed out. Sign in again and retry.", true);
                } else {
                    Plan.say('That did not go through. Check your connection and try again.', true);
                }
                $btn.prop('disabled', false).text('Save layout');
            });
        }
    };

    /* ------------------------------------------------------------- events */

    function endDrag() {
        $('.es_sp_plan_ghost').remove();
        $('.es_sp_plan_tray').removeClass('es_sp_plan_tray_over');
        Plan.drag = null;
    }

    $(function () {

        $(document).on('click', '#es_sp_weekbody [data-plan-arrange]', function () {
            Plan.begin();
        });
        $(document).on('click', '#es_sp_pe_upload', function () {
            Plan.upload();
        });
        $(document).on('click', '#es_sp_pe_write', function () {
            Plan.writeText();
            $('#es_sp_pe_text').trigger('focus');
        });
        $(document).on('click', '#es_sp_pe_save', function () {
            Plan.save();
        });
        $(document).on('click', '#es_sp_pe_cancel', function () {
            Plan.cancel();
        });

        // a desk or room on the plan: pick it up to move it, or by its corner to resize it
        $(document).on('pointerdown', '#es_sp_weekbody.es_sp_arranging ' + ITEM, function (e) {
            let oe = e.originalEvent;
            if (oe.button !== 0 || !Plan.on()) {
                return;
            }
            e.preventDefault();
            let id = this.getAttribute('data-spaces-id');
            if (!Plan.desks[id] || !Plan.desks[id].box) {
                return;
            }
            this.focus();
            Plan.select(id);
            Plan.drag = {
                kind: $(e.target).closest('.es_sp_plan_handle').length ? 'resize' : 'move',
                id: id,
                from: Plan.point(oe),
                box: $.extend({}, Plan.desks[id].box),
                x0: oe.clientX,
                y0: oe.clientY,
                moved: false
            };
            this.setPointerCapture(oe.pointerId);
        });

        // a tray desk or room: drag it onto the plan, or select it to put it in the middle
        $(document).on('pointerdown', '#es_sp_weekbody.es_sp_arranging .es_sp_plan_tray li', function (e) {
            let oe = e.originalEvent;
            if (oe.button !== 0 || !Plan.svg) {
                return;
            }
            e.preventDefault();
            Plan.drag = {
                kind: 'tray',
                id: this.getAttribute('data-spaces-id'),
                x0: oe.clientX,
                y0: oe.clientY,
                moved: false
            };
            this.setPointerCapture(oe.pointerId);
        });

        $(document).on('pointermove', function (e) {
            let d = Plan.drag;
            if (!d) {
                return;
            }
            let oe = e.originalEvent;
            if (!d.moved && Math.abs(oe.clientX - d.x0) + Math.abs(oe.clientY - d.y0) < 4) {
                return;
            }
            d.moved = true;

            if (d.kind === 'tray') {
                let $ghost = $('.es_sp_plan_ghost');
                if (!$ghost.length) {
                    $ghost = $('<div class="es_sp_plan_ghost" aria-hidden="true"></div>')
                        .text(Plan.desks[d.id].label).appendTo('body');
                }
                $ghost.css({left: oe.clientX + 'px', top: oe.clientY + 'px'});
                return;
            }

            let p = Plan.point(oe);
            let dx = p.x - d.from.x;
            let dy = p.y - d.from.y;
            let b = d.box;
            if (d.kind === 'move') {
                Plan.desks[d.id].box = clean({x: b.x + dx, y: b.y + dy, w: b.w, h: b.h});
                $('.es_sp_plan_tray').toggleClass('es_sp_plan_tray_over', Plan.overTray(oe));
            } else {
                //resizing keeps the top left corner where it is
                Plan.desks[d.id].box = clean({
                    x: b.x,
                    y: b.y,
                    w: clamp(b.w + dx, 2, 100 - b.x),
                    h: clamp(b.h + dy, 2, 100 - b.y)
                });
            }
            Plan.paint(d.id);
        });

        $(document).on('pointerup pointercancel', function (e) {
            let d = Plan.drag;
            if (!d) {
                return;
            }
            let oe = e.originalEvent;
            endDrag();

            if (e.type === 'pointercancel') {
                if (d.kind !== 'tray' && Plan.desks[d.id].box) {
                    Plan.desks[d.id].box = d.box;
                    Plan.paint(d.id);
                }
                return;
            }
            if (d.kind !== 'tray' && d.moved) {
                Plan.syncText();
            }
            if (d.kind === 'move' && d.moved && Plan.overTray(oe)) {
                Plan.unplace(d.id, false);
                return;
            }
            if (d.kind === 'tray') {
                let g = null;
                if (!d.moved) {
                    g = Plan.place(d.id, null);
                } else if (Plan.overPlan(oe)) {
                    g = Plan.place(d.id, Plan.point(oe));
                }
                if (g) {
                    g.focus();
                }
            }
        });

        // a desk with focus is the one selected
        $(document).on('focusin', '#es_sp_weekbody.es_sp_arranging ' + ITEM, function () {
            Plan.select(this.getAttribute('data-spaces-id'));
        });

        $(document).on('keydown', '#es_sp_weekbody.es_sp_arranging ' + ITEM, function (e) {
            let id = this.getAttribute('data-spaces-id');
            let box = Plan.desks[id] && Plan.desks[id].box;
            if (!box) {
                return;
            }
            let step = e.shiftKey ? 5 : 0.5;
            let b = $.extend({}, box);

            switch (e.key) {
                case 'ArrowLeft':  b.x -= step; break;
                case 'ArrowRight': b.x += step; break;
                case 'ArrowUp':    b.y -= step; break;
                case 'ArrowDown':  b.y += step; break;
                case 'Delete':
                case 'Backspace':
                    e.preventDefault();
                    Plan.unplace(id, true);
                    return;
                default:
                    return;
            }
            e.preventDefault();
            Plan.desks[id].box = clean(b);
            Plan.paint(id);
            Plan.syncText();
        });

        // focus gone from the plan's desks: nothing is selected
        $(document).on('focusout', '#es_sp_weekbody.es_sp_arranging ' + ITEM, function () {
            setTimeout(function () {
                let active = document.activeElement;
                if (!Plan.drag && Plan.svg && !(active && active.closest && active.closest(ITEM))) {
                    Plan.svg.querySelectorAll('g.es_sp_plan_selected').forEach(function (g) {
                        g.classList.remove('es_sp_plan_selected');
                    });
                }
            }, 0);
        });

        $(document).on('keydown', '#es_sp_weekbody.es_sp_arranging .es_sp_plan_tray li', function (e) {
            if (e.key !== 'Enter' && e.key !== ' ') {
                return;
            }
            e.preventDefault();
            let g = Plan.place(this.getAttribute('data-spaces-id'), null);
            if (g) {
                g.focus();
            } else if (!Plan.svg) {
                Plan.say('Upload a picture of your office first.', true);
            }
        });
    });

    window.SpacesPlanEditor = Plan;
}(jQuery));
