<?php
declare(strict_types=1);

namespace estuaries_modules\Spaces\Tests;

use PHPUnit\Framework\TestCase;
use Tests\Support\Paths;

/**
 * The in-place plan editor, plan-editor.js (moved from Desk Reservations
 * 1.16.1; rooms added in Spaces 1.0.0). There is
 * no JavaScript test runner here, so these pin what the file must say: the
 * events it drives by, the two handlers it posts to, that it posts the way
 * javascript.js does (so csrf.js's XMLHttpRequest hook adds the token), the
 * wording "Write it for me" shares with FloorPlan::text(), and that the page
 * loads it and the grid leaves the plan alone while it is being arranged.
 */
final class PlanEditorSourceTest extends TestCase
{
    private function source(string $file): string
    {
        return (string) file_get_contents(Paths::module('Spaces') . '/' . $file);
    }

    public function testItDragsByPointerAndMovesByKeyboard(): void
    {
        $js = $this->source('assets/js/plan-editor.js');

        self::assertStringContainsString("'pointerdown'", $js);
        self::assertStringContainsString('setPointerCapture', $js);
        self::assertStringContainsString('getScreenCTM().inverse()', $js);
        self::assertStringContainsString("'keydown'", $js);
        self::assertStringContainsString("'use strict'", $js);
    }

    public function testItPostsToBothHandlers(): void
    {
        $js = $this->source('assets/js/plan-editor.js');

        self::assertStringContainsString("'usemethod': 'ajax_plan_save'", $js);
        self::assertStringContainsString("'ajax_plan_upload'", $js);
        self::assertStringContainsString("append('plan'", $js, 'the file field ajax_plan_upload reads');
        self::assertStringContainsString("'week_start': DeskWeek.body().data('datestart')", $js);
    }

    /**
     * Upload waits for Save (1.16.1): the file id a successful upload hands
     * back is posted with Save layout, which is the only thing that makes
     * the new picture the plan.
     */
    public function testSaveLayoutPostsThePendingUploadsFileId(): void
    {
        $js = $this->source('assets/js/plan-editor.js');

        self::assertStringContainsString("'plan_file_id': this.pendingFileId || ''", $js);
        self::assertStringContainsString('Plan.pendingFileId = answer.file_id;', $js);
        self::assertStringContainsString('Plan.pendingFileId = null;', $js, 'cleared once Save layout has made it the plan');
    }

    /**
     * Cancel discards an upload nobody saved (1.16.1), fire and forget, and
     * posts to the same handler a stray second upload discards.
     */
    public function testCancelAndASecondUploadDiscardThePendingUpload(): void
    {
        $js = $this->source('assets/js/plan-editor.js');

        self::assertStringContainsString("'usemethod': 'ajax_plan_discard'", $js);
        self::assertStringContainsString('if (pending) {', $js);
        self::assertStringContainsString('this.discard(pending);', $js);
        self::assertStringContainsString('let replacedPending = this.pendingFileId;', $js);
        self::assertStringContainsString('Plan.discard(replacedPending);', $js);
    }

    /** The panel says what actually happens now: Save is what uses the picture. */
    public function testItSaysTheNewPictureWaitsForSave(): void
    {
        $js = $this->source('assets/js/plan-editor.js');

        self::assertStringContainsString('The new picture is used once you press Save layout.', $js);
        self::assertStringNotContainsString('Cancel does not undo it', $js);
        self::assertStringContainsString('aria-describedby="es_sp_pe_upload_help"', $js);
    }

    /** A signed-out answer to the upload is HTML, not JSON, so it fails the JSON parse. */
    public function testASignedOutUploadAnswerIsExplained(): void
    {
        $js = $this->source('assets/js/plan-editor.js');

        self::assertSame(2, substr_count($js, "textStatus === 'parsererror'"), 'the upload and the save');
        self::assertSame(2, substr_count($js, "You've been signed out. Sign in again and retry."));
    }

    /**
     * javascript.js never handles the token itself: it posts with $.ajax to
     * the page, and csrf.js puts the token on every same-origin XHR. The
     * editor does the same, and names the field too for the multipart post.
     */
    public function testItCarriesTheCsrfTokenTheWayTheGridDoes(): void
    {
        $js = $this->source('assets/js/plan-editor.js');
        $grid = $this->source('assets/js/javascript.js');

        self::assertStringContainsString('url: document.location.href', $grid);
        self::assertStringContainsString('$.ajax({', $js);
        self::assertStringContainsString('url: document.location.href', $js);
        self::assertStringContainsString('es_csrf_token()', $js);
        self::assertStringContainsString("'_token'", $js);
    }

    /**
     * A desk unplaced during this session (1.16.1) lands where the Desks
     * list would put it, not always at the end of the tray.
     */
    public function testAnUnplacedDeskIsInsertedByRank(): void
    {
        $js = $this->source('assets/js/plan-editor.js');

        self::assertStringContainsString("Plan.rank[id] = parseInt(this.getAttribute('data-rank'), 10) || 0;", $js);
        self::assertStringContainsString('this.order.splice(at, 0, id);', $js);
    }

    /**
     * A desk that already carries a saved position from before there was
     * any picture at all (1.16.1) is drawn once a picture exists, read from
     * es_sp_plan_placed as a fallback for anything the svg does not already
     * carry.
     */
    public function testADeskWithAPositionButNoPictureIsDrawnOnTheNewPlan(): void
    {
        $js = $this->source('assets/js/plan-editor.js');

        self::assertStringContainsString("document.getElementById('es_sp_plan_placed')", $js);
        self::assertStringContainsString('plan.newDesk(id);', $js);
    }

    public function testWriteItForMeUsesFloorPlansWording(): void
    {
        $js = $this->source('assets/js/plan-editor.js');
        $php = \Tests\Support\SourceOf::class_text(\estuaries_modules\Spaces\FloorPlan::class);

        foreach (["'Row '", "', from left: '", "'Rooms: '", "'Not on the plan: '"] as $words) {
            self::assertStringContainsString($words, $php);
            self::assertStringContainsString($words, $js);
        }
    }

    /** Every post names Spaces, never Desk Reservations. */
    public function testItPostsToSpaces(): void
    {
        $js = $this->source('assets/js/plan-editor.js');

        self::assertSame(2, substr_count($js, "'useclass': 'Spaces'"), 'the save and the discard');
        self::assertStringContainsString("form.append('useclass', 'Spaces');", $js, 'the upload');
        self::assertStringNotContainsString('DeskReservations', $js);
        self::assertStringNotContainsString('es_dr_', $js);
        self::assertStringNotContainsString('data-desk-id', $js);
    }

    /**
     * Rooms are items like desks: any g with data-spaces-id, the kind read
     * from data-kind, a "Room" badge in the tray, a room's link unwrapped
     * while arranging so a drag never follows it, and the text version
     * naming the rooms after the desks.
     */
    public function testRoomsArePlacedLikeDesks(): void
    {
        $js = $this->source('assets/js/plan-editor.js');

        self::assertStringContainsString("var ITEM = 'g[data-spaces-id]';", $js);
        self::assertSame(3, substr_count($js, "getAttribute('data-kind') === 'room'"), 'read off the svg, the unplaced tray and the placed template');
        self::assertStringContainsString("$('<span class=\"es_sp_pe_badge\" aria-hidden=\"true\"></span>').text('Room')", $js);
        self::assertStringContainsString("svg.querySelectorAll('a.es_sp_plan_room')", $js);
        self::assertStringContainsString("g.setAttribute('class', this.desks[id].room ? 'es_sp_plan_roombox' : 'es_sp_plan_desk es_sp_free');", $js);
        self::assertStringNotContainsString('g.es_sp_plan_desk', $js, 'the editor never picks out desks only');
    }

    public function testAPictureOverTheLimitIsStoppedBeforeItIsSent(): void
    {
        $js = $this->source('assets/js/plan-editor.js');

        self::assertStringContainsString('5 * 1024 * 1024', $js);
        self::assertStringContainsString('That picture is over 5 MB.', $js);
    }

    public function testThePageLoadsItAfterTheGrid(): void
    {
        $config = [];
        include Paths::module('Spaces') . '/config.php';
        $js = $config['js'];

        self::assertContains('plan-editor.js', $js);
        self::assertGreaterThan(array_search('javascript.js', $js, true), array_search('plan-editor.js', $js, true));
    }

    public function testTheGridLeavesThePlanAloneWhileItIsArranged(): void
    {
        $grid = $this->source('assets/js/javascript.js');

        self::assertSame(4, substr_count($grid, "hasClass('es_sp_arranging')"), 'the refresh, a refresh already in flight (paint), the plan sync and a click on a desk');
        self::assertStringContainsString("$('[data-es-sp-pe-inert]').removeAttr('inert data-es-sp-pe-inert');\n        this.body().removeClass('es_sp_arranging').html(html);", $grid, 'a redraw lets go of the week bar and strip');
    }

    /** The week bar and the strip cannot drop unsaved work while arranging. */
    public function testTheWeekCannotChangeUnderTheEditor(): void
    {
        $js = $this->source('assets/js/plan-editor.js');

        self::assertStringContainsString("$('.es_sp_weekbar, #es_sp_upcoming_wrap').attr({'inert': '', 'data-es-sp-pe-inert': ''});", $js);
    }

    /**
     * Generated text nobody has edited is never saved as hand-written text:
     * it follows every place, move and unplace, and is sent blank so the
     * server keeps writing it from the positions.
     */
    public function testUntouchedGeneratedTextFollowsThePlanAndIsSentBlank(): void
    {
        $js = $this->source('assets/js/plan-editor.js');

        self::assertStringContainsString("if (this.autoText !== null && $('#es_sp_pe_text').val() === this.autoText) {", $js);
        self::assertStringContainsString('if (text === this.autoText || text.trim() === this.text().trim()) {', $js);
        self::assertSame(2, substr_count($js, 'this.syncText();'), 'placing and unplacing');
        self::assertSame(2, substr_count($js, 'Plan.syncText();'), 'a drag that moved or resized, and a key that moved');
        self::assertSame(3, substr_count($js, 'writeText();'), 'opening with no stored text, Write it for me, and following the plan');
    }

    /** The small type for a placed tray desk is the server's call. */
    public function testATrayDesksTypeSizeComesFromTheServer(): void
    {
        $js = $this->source('assets/js/plan-editor.js');
        $twig = $this->source('assets/templates/week-table.twig');

        self::assertStringContainsString("li.getAttribute('data-long') === '1'", $js);
        self::assertStringContainsString('{% if u.long %} data-long="1"{% endif %}', $twig);
    }

    /**
     * A late upload reply must not revive a closed editor (1.16.1 review
     * fix): Cancel aborts the in-flight jqXHR, and the done handler itself
     * refuses to act — discarding the staged picture instead — when
     * this.saved is already null, which is what a closed editor looks like
     * whether Cancel or an already-finished Save closed it.
     */
    public function testCancelAbortsAnInFlightUploadAndItsReplyIsDiscarded(): void
    {
        $js = $this->source('assets/js/plan-editor.js');

        self::assertStringContainsString('uploadXhr: null,', $js);
        self::assertStringContainsString('this.uploadXhr = $.ajax({', $js);
        self::assertStringContainsString('this.uploadXhr.abort();', $js);
        self::assertStringContainsString('if (Plan.saved === null) {', $js);
        self::assertStringContainsString("if (textStatus === 'abort') {\n                    return;\n                }", $js);
    }

    /**
     * Once the server refuses a Save because the pending picture is no
     * longer available, pendingFileId is cleared and the preview reverts to
     * whatever is really on the plan (1.16.1 review fix) — otherwise every
     * later Save keeps posting the same dead id and keeps being refused.
     */
    public function testASaveRefusalForTheMissingPendingPictureClearsItAndRestoresThePreview(): void
    {
        $js = $this->source('assets/js/plan-editor.js');

        self::assertStringContainsString('committedImage: null,', $js);
        self::assertStringContainsString('/no longer available/.test(answer.error)', $js);
        self::assertStringContainsString('Plan.pendingFileId = null;', $js);
        self::assertStringContainsString('Plan.picture(Plan.committedImage.url, Plan.committedImage.ratio);', $js);
    }

    /** Parts the editor hides with the hidden attribute stay hidden, and focus shows. */
    public function testTheEditorsStylesKeepHiddenAndShowFocus(): void
    {
        $css = $this->source('assets/css/styles.css');

        self::assertMatchesRegularExpression('/\.es_sp_plan_editor \[hidden\] \{\s*display: none;/', $css);
        self::assertMatchesRegularExpression('/es_sp_plan_selected rect:not\(\.es_sp_plan_handle\) \{\s*stroke: #FBB040;\s*stroke-width: 0\.8px;/', $css);
    }
}
