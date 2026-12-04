<?php
declare(strict_types=1);

namespace estuaries_modules\Spaces\Tests;

use estuaries\Settings;
use estuaries_modules\Spaces\FloorPlan;
use estuaries_modules\Spaces\Spaces;
use estuaries_modules\Spaces\Tests\Support\SpacesHarness;
use PHPUnit\Framework\TestCase;
use Tests\Support\Paths;
use Tests\Support\SourceOf;

/**
 * The floor plan drawn from each space's saved position (moved from Desk
 * Reservations' FloorPlanRenderTest): the site's own picture from Settings,
 * desks and rooms placed in percent of it, and nothing at all (or, for an
 * admin, a way to add one) when there is no picture. A desk keeps its state
 * for each day; a room is a link to its booking on the Rooms tab.
 *
 * Rendered through week_table() over the harness's real SQLite rows. Google
 * is RecordingCalendar; nothing here books anything.
 */
final class FloorPlanRenderTest extends TestCase
{
    use SpacesHarness;

    /** @var array<string,array<string,mixed>> the three desks, by label: two placed, one not */
    private array $desks = [];

    protected function setUp(): void
    {
        $this->setUpSpaces(28, [3, 901]);
        $this->person(28, 'Kevin', 'Bruce');

        $this->desks['0101A'] = $this->desk('0101', 'A', ['plan_x' => 10, 'plan_y' => 20, 'plan_w' => 8, 'plan_h' => 10]);
        $this->desks['0101B'] = $this->desk('0101', 'B', ['plan_x' => 30, 'plan_y' => 20, 'plan_w' => 8, 'plan_h' => 10]);
        $this->desks['0102C'] = $this->desk('0102', 'C');
    }

    protected function tearDown(): void
    {
        $this->tearDownSpaces();
    }

    private function id(string $label): int
    {
        return (int) $this->desks[$label]['spaces_id'];
    }

    private function setting(string $key, string $value): void
    {
        self::assertTrue(Settings::set($this->core, $key, $value, 28));
    }

    private function withImage(): void
    {
        $this->setting(Spaces::PLAN_IMAGE, '/assets/uploads/spaces-plan/a.png');
        $this->setting(Spaces::PLAN_RATIO, '0.5');
    }

    /** A future Monday, computed from time() — never a named date. */
    private function monday(): string
    {
        return date('Y-m-d', strtotime('monday next week'));
    }

    /* ------------------------------------------------------------ no picture */

    public function testNoPictureDrawsNoPlanForStaff(): void
    {
        $out = $this->week(admin: false);

        $this->assertStringNotContainsString('<figure id="map"', $out);
        $this->assertStringNotContainsString('locations as text', $out);
        $this->assertStringNotContainsString('Add a floor plan', $out);
        $this->assertStringNotContainsString('data-plan-arrange', $out);
        $this->assertStringNotContainsString('es_sp_plan_unplaced', $out);
    }

    public function testNoPictureOffersAnAdminAWayToAddOne(): void
    {
        $this->setting(Spaces::PLAN_CAPTION, 'Cap & tion');

        $out = $this->week(admin: true);

        $this->assertStringNotContainsString('<figure id="map"', $out);
        $this->assertStringNotContainsString('locations as text', $out);
        $this->assertMatchesRegularExpression('#<div class="es_sp_plan_empty"[^>]*>\s*<p>No floor plan yet\. Add a picture of your office and place the desks and rooms on it\.</p>#', $out);
        $this->assertMatchesRegularExpression('#<button type="button" class="[^"]*" data-plan-arrange>Add a floor plan</button>#', $out);
        //what the editor needs, on the empty panel
        $this->assertMatchesRegularExpression('#<div class="es_sp_plan_empty" data-caption="Cap &amp; tion" data-text="" data-alt="">#', $out);
        $this->assertStringContainsString('<template id="es_sp_plan_unplaced">', $out);
    }

    /**
     * A space that already has a saved position from before there was any
     * picture at all is not lost: es_sp_plan_placed carries it, so the
     * editor can draw it once a picture is added.
     */
    public function testAPlacedTemplateCarriesPositionsForDesksWithNoPictureYet(): void
    {
        $out = $this->week(admin: true);

        $this->assertMatchesRegularExpression(
            '#<template id="es_sp_plan_placed">\s*<li data-spaces-id="' . $this->id('0101A') . '" data-rank="0" data-label="0101A" data-x="10" data-y="20" data-w="8" data-h="10"></li>\s*<li data-spaces-id="' . $this->id('0101B') . '" data-rank="1" data-label="0101B" data-x="30" data-y="20" data-w="8" data-h="10"></li>\s*</template>#',
            $out
        );
    }

    /* ------------------------------------------------------------ the picture */

    public function testThePictureAndPlacedDesksAreDrawnInViewBoxUnits(): void
    {
        $this->withImage();

        $out = $this->week();

        $this->assertStringContainsString('<image class="es_sp_plan_img" href="/assets/uploads/spaces-plan/a.png" x="0" y="0" width="100" height="50" preserveAspectRatio="none"/>', $out);
        $this->assertMatchesRegularExpression('#<svg class="es_sp_plan" viewBox="0 0 100 50" role="img" aria-labelledby="es_sp_plan_title es_sp_plan_desc" data-col="1" data-ratio="0.5">#', $out);
        $this->assertStringContainsString('<rect x="10" y="10" width="8" height="5" rx="0.8"/>', $out);
        $this->assertStringContainsString('<rect x="30" y="10" width="8" height="5" rx="0.8"/>', $out);
        $this->assertSame(2, preg_match_all('/<g class="es_sp_plan_desk /', $out), 'the unplaced desk is not drawn');
        $this->assertDoesNotMatchRegularExpression('#<g [^>]*data-spaces-id="' . $this->id('0102C') . '"#', $out);
        $this->assertStringContainsString('<text x="14" y="12.5">0101A</text>', $out);
    }

    public function testEachDeskCarriesItsPositionInPercentForTheEditor(): void
    {
        $this->withImage();

        $g = $this->planDesk($this->week(), $this->id('0101A'));

        $this->assertStringContainsString('data-x="10" data-y="20" data-w="8" data-h="10"', $g);
    }

    /**
     * A placed desk's rank — its place in the spaces list — lets the editor
     * put a desk taken off the plan during a session back in that order,
     * rather than always at the end of the tray.
     */
    public function testEachPlacedDeskCarriesItsRankForTheEditor(): void
    {
        $this->withImage();

        $g = $this->planDesk($this->week(), $this->id('0101A'));

        $this->assertStringContainsString('data-rank="0"', $g);
    }

    public function testEachDeskCarriesItsStateForEachDay(): void
    {
        $this->withImage();
        $monday    = $this->monday();
        $wednesday = date('Y-m-d', strtotime($monday . ' +2 days'));
        $this->deskBooking($this->desks['0101A'], 28, $monday);
        $this->db->exec("INSERT INTO spaces_holidays (date, deleted) VALUES ('{$wednesday}', 0)");

        $out = $this->week();

        $g = $this->planDesk($out, $this->id('0101A'));
        $this->assertStringContainsString('class="es_sp_plan_desk es_sp_mine"', $g);
        $this->assertStringContainsString('data-s1="mine"', $g);
        $this->assertStringContainsString('data-s2="free"', $g);
        $this->assertStringContainsString('data-s3="closed"', $g);
        $this->assertStringContainsString('data-s1="free"', $this->planDesk($out, $this->id('0101B')));
    }

    public function testTheTextVersionIsWrittenFromThePositions(): void
    {
        $this->withImage();

        $out = $this->week();

        $expected = FloorPlan::text(
            [['id' => 1, 'label' => '0101A', 'x' => 10.0, 'y' => 20.0, 'w' => 8.0, 'h' => 10.0],
             ['id' => 2, 'label' => '0101B', 'x' => 30.0, 'y' => 20.0, 'w' => 8.0, 'h' => 10.0]],
            ['0102C']
        );
        $this->assertStringContainsString('<summary>Desk locations as text</summary>', $out);
        $this->assertStringContainsString('<p>' . str_replace("\n", "<br />\n", $expected) . '</p>', $out);
        $this->assertStringContainsString('Not on the plan: 0102C.', $out);
        $this->assertStringNotContainsString('<ul>', explode('<details class="es_sp_map_text">', $out)[1]);
    }

    /**
     * A saved text still gets the generated "Not on the plan" line appended,
     * for whichever spaces are not placed right now, so a space added later
     * is never silently missing from it.
     */
    public function testAWrittenTextVersionIsPrintedEscapedAndGetsTheUnplacedLineAppended(): void
    {
        $this->withImage();
        $this->setting(Spaces::PLAN_TEXT, "Front <b>row</b>\nBack row");

        $out = $this->week();

        $this->assertStringContainsString(
            '<p>Front &lt;b&gt;row&lt;/b&gt;<br />' . "\n" . 'Back row<br />' . "\n" . 'Not on the plan: 0102C.</p>',
            $out
        );
    }

    /** The saved text already ends with that identical line: it is not doubled. */
    public function testASavedTextAlreadyEndingWithTheUnplacedLineIsNotDuplicated(): void
    {
        $this->withImage();
        $this->setting(Spaces::PLAN_TEXT, "Custom layout notes.\nNot on the plan: 0102C.");

        $out = $this->week();

        $this->assertSame(1, substr_count($out, 'Not on the plan: 0102C.'));
    }

    /** Every space placed: nothing is appended at all, saved text or generated. */
    public function testNothingIsAppendedWhenEveryDeskIsPlaced(): void
    {
        $this->withImage();
        $this->db->update(
            'UPDATE spaces SET plan_x = 50, plan_y = 10, plan_w = 8, plan_h = 10 WHERE spaces_id = :id',
            ['id' => $this->id('0102C')]
        );
        $this->setting(Spaces::PLAN_TEXT, 'Every desk is placed.');

        $out = $this->week();

        $this->assertStringContainsString('<p>Every desk is placed.</p>', $out);
        $this->assertStringNotContainsString('Not on the plan', $out);
    }

    public function testTheCaptionIsPrintedEscapedAndOnlyWhenSet(): void
    {
        $this->withImage();
        $this->assertStringNotContainsString('<figcaption', $this->week());

        $this->setting(Spaces::PLAN_CAPTION, 'Kitchen <i>not</i> shown');
        $this->assertStringContainsString('<figcaption class="es_sp_plan_caption">Kitchen &lt;i&gt;not&lt;/i&gt; shown</figcaption>', $this->week());
    }

    public function testTheAltTextDefaultsAndCanBeSet(): void
    {
        $this->withImage();
        $this->assertStringContainsString('<title id="es_sp_plan_title">Office floor plan</title>', $this->week());

        $this->setting(Spaces::PLAN_ALT, 'Second floor & annex');
        $this->assertStringContainsString('<title id="es_sp_plan_title">Second floor &amp; annex</title>', $this->week());
    }

    /** With desks only, the plan is one labelled image with no link and no tab stop. */
    public function testThePlanIsALabelledImageWithNoTabStop(): void
    {
        $this->withImage();

        $out = $this->week();

        $this->assertStringContainsString('<desc id="es_sp_plan_desc">' . date('l, F j', strtotime($this->monday())) . ': 3 of 3 desks free.', $out);
        $this->assertDoesNotMatchRegularExpression('/<svg.*?(tabindex|<a |<button).*?<\/svg>/s', $out, 'no tab stop on the plan');
        $this->assertStringNotContainsString('es_sp_plan_wildlife', $out);
        $this->assertStringNotContainsString('es_sp_plan_wall', $out);
        $this->assertStringNotContainsString('Hallway', $out);
    }

    public function testAPastDayIsDescribedAsPast(): void
    {
        $this->withImage();

        $this->assertStringContainsString(': a day that has passed.', $this->week(date: date('Y-m-d', strtotime('monday -3 weeks'))));
    }

    /* ------------------------------------------------------------ rooms */

    /**
     * A placed room is a link to its booking on the Rooms tab, labelled with
     * its name and drawn in its own style — not a desk, so it carries no
     * day's state and javascript.js's desk sync never repaints it. The link
     * is tabindex -1: the svg is one image to a screen reader, and the
     * Rooms tab is the keyboard's way to the same room.
     */
    public function testAPlacedRoomIsALinkToItsBookingWithNoTabStop(): void
    {
        $this->withImage();
        $room = $this->room('Board Room', ['plan_x' => 50, 'plan_y' => 40, 'plan_w' => 20, 'plan_h' => 10]);
        $id   = (int) $room['spaces_id'];

        $out = $this->week();

        $this->assertStringContainsString(
            '<a class="es_sp_plan_room" href="/apps/spaces/m~/rooms?space=' . $id . '" tabindex="-1" aria-label="Board Room"><g class="es_sp_plan_roombox" data-spaces-id="' . $id . '" data-kind="room" data-rank="3" data-x="50" data-y="40" data-w="20" data-h="10">',
            $out
        );
        $this->assertStringContainsString('<rect x="50" y="20" width="20" height="5" rx="0.8"/>', $out);
        $this->assertStringContainsString('<text x="60" y="22.5" class="es_sp_plan_long">Board Room</text>', $out);
        $this->assertDoesNotMatchRegularExpression('#<g class="es_sp_plan_desk[^"]*" data-spaces-id="' . $id . '"#', $out, 'a room is never drawn as a desk');
        $this->assertDoesNotMatchRegularExpression('/<svg.*?tabindex="(?!-1)[^"]*".*?<\/svg>/s', $out);
        $this->assertStringContainsString('3 of 3 desks free', $out, 'a room is not counted as a desk');
    }

    public function testTheTextVersionNamesTheRoomsAfterTheDesks(): void
    {
        $this->withImage();
        $this->room('Chesapeake Room', ['plan_x' => 60, 'plan_y' => 60, 'plan_w' => 20, 'plan_h' => 10]);
        $this->room('Board Room', ['plan_x' => 10, 'plan_y' => 60, 'plan_w' => 20, 'plan_h' => 10]);
        $this->room('Den');

        $out = $this->week();

        $this->assertStringContainsString('<summary>Desk and room locations as text</summary>', $out);
        $this->assertStringContainsString(
            '<p>Row 1, from left: 0101A, 0101B.<br />' . "\n" . 'Rooms: Board Room, Chesapeake Room.<br />' . "\n" . 'Not on the plan: 0102C, Den.</p>',
            $out
        );
    }

    /**
     * The plan's own description says "Desk AND ROOM locations" once a room
     * exists on it, so a screen reader is not sent to a text version that
     * never mentions what it just heard was there; desks only keeps the
     * older, shorter wording. javascript.js's planSync() rewrites this same
     * line from the table's own data-has-rooms, which week_table() also
     * carries either way (Task 10, carried from Task 8's review).
     */
    public function testTheDescriptionNamesRoomsOnlyWhenOneExists(): void
    {
        $this->withImage();

        $out = $this->week();
        $this->assertStringContainsString('Desk locations are listed below the plan.</desc>', $out);
        $this->assertStringNotContainsString('Desk and room locations', $out);
        $this->assertStringContainsString('data-has-rooms="0"', $out);

        $this->room('Board Room');
        $out = $this->week();
        $this->assertStringContainsString('Desk and room locations are listed below the plan.</desc>', $out);
        $this->assertStringContainsString('data-has-rooms="1"', $out);
    }

    /** The editor's two templates carry rooms too, marked data-kind="room", in rank order after the desks. */
    public function testAnAdminsTemplatesCarryRoomsMarkedAsRooms(): void
    {
        $this->withImage();
        $placed   = $this->room('Board Room', ['plan_x' => 50, 'plan_y' => 40, 'plan_w' => 20, 'plan_h' => 10]);
        $unplaced = $this->room('Den');

        $out = $this->week(admin: true);

        $this->assertMatchesRegularExpression(
            '#<template id="es_sp_plan_placed">\s*<li data-spaces-id="' . $this->id('0101A') . '"[^>]*></li>\s*<li data-spaces-id="' . $this->id('0101B') . '"[^>]*></li>\s*<li data-spaces-id="' . $placed['spaces_id'] . '" data-kind="room" data-rank="3" data-label="Board Room" data-long="1" data-x="50" data-y="40" data-w="20" data-h="10"></li>\s*</template>#',
            $out
        );
        $this->assertMatchesRegularExpression(
            '#<template id="es_sp_plan_unplaced">\s*<li data-spaces-id="' . $this->id('0102C') . '" data-rank="2" data-label="0102C">0102C</li>\s*<li data-spaces-id="' . $unplaced['spaces_id'] . '" data-kind="room" data-rank="4" data-label="Den">Den</li>\s*</template>#',
            $out
        );
    }

    public function testADeletedRoomIsNotOnThePlan(): void
    {
        $this->withImage();
        $room = $this->room('Old Room', ['plan_x' => 50, 'plan_y' => 40, 'plan_w' => 20, 'plan_h' => 10, 'deleted' => 28]);

        $out = $this->week(admin: true);

        $this->assertStringNotContainsString('Old Room', $out);
        $this->assertStringNotContainsString('data-spaces-id="' . $room['spaces_id'] . '"', $out);
    }

    /* ------------------------------------------------------------ arranging */

    public function testOnlyAnAdminCanArrange(): void
    {
        $this->withImage();

        $staff = $this->week(admin: false);
        $this->assertStringNotContainsString('data-can-arrange', $staff);
        $this->assertStringNotContainsString('data-plan-arrange', $staff);
        $this->assertStringNotContainsString('es_sp_plan_unplaced', $staff);
        $this->assertStringNotContainsString('data-caption', $staff);

        $admin = $this->week(admin: true);
        $this->assertMatchesRegularExpression('#<svg class="es_sp_plan" [^>]*data-ratio="0.5" data-can-arrange>#', $admin);
        $this->assertStringContainsString('<button type="button" class="btn btn-default es_sp_plan_arrange" data-plan-arrange>Arrange plan</button>', $admin);
    }

    public function testAnAdminGetsWhatTheEditorNeeds(): void
    {
        $this->withImage();
        $this->setting(Spaces::PLAN_CAPTION, 'A "caption"');
        $this->setting(Spaces::PLAN_TEXT, "Line <1>\nLine 2");

        $out = $this->week(admin: true);

        $this->assertStringContainsString('<figure id="map" class="es_sp_plan_fig" data-caption="A &quot;caption&quot;" data-text="Line &lt;1&gt;' . "\n" . 'Line 2" data-alt="">', $out);
        $this->assertMatchesRegularExpression('#<template id="es_sp_plan_unplaced">\s*<li data-spaces-id="' . $this->id('0102C') . '" data-rank="2" data-label="0102C">0102C</li>\s*</template>#', $out);
    }

    /** A word desk number over 5 characters takes the small type in the tray too (FloorPlan::label). */
    public function testATrayDeskSaysWhenItsLabelIsLong(): void
    {
        $this->withImage();
        $this->db->update("UPDATE spaces SET desk_number = 'Reception' WHERE spaces_id = :id", ['id' => $this->id('0102C')]);

        $out = $this->week(admin: true);

        $this->assertStringContainsString('<li data-spaces-id="' . $this->id('0102C') . '" data-rank="2" data-label="Reception" data-long="1">Reception</li>', $out);
    }

    /* --------------------------------------------- the key's link to it */

    /**
     * The key's "Floor plan is under the table" link points at #map, which
     * the week table draws only when there is a picture; with none, the link
     * would lead nowhere, so it is not drawn.
     */
    public function testTheKeyLinksToThePlanOnlyWhenThereIsOne(): void
    {
        $template = Paths::module('Spaces') . '/assets/templates/content-dashboard.twig';

        $with    = \estuaries\Templater::fill_template($template, null, ['has_plan' => true, 'has_desks' => true]);
        $without = \estuaries\Templater::fill_template($template, null, ['has_plan' => false, 'has_desks' => true]);

        $this->assertStringContainsString('href="#map"', $with);
        $this->assertStringContainsString('is under the table', $with);
        $this->assertStringNotContainsString('href="#map"', $without);
        $this->assertStringNotContainsString('is under the table', $without);
    }

    public function testThePageSaysWhetherThereIsAPlanFromThePictureSetting(): void
    {
        $source = SourceOf::method(Spaces::class, 'rout_index');

        $this->assertStringContainsString(
            "\$temp['has_plan'] = trim((string) (Settings::get(\$this->core, self::PLAN_IMAGE) ?? '')) !== '';",
            $source
        );
    }

    /* -------------------------------------------------------------- helpers */

    /** One plan desk's <g> opening tag, by spaces id. */
    private function planDesk(string $html, int $id): string
    {
        preg_match('#<g class="es_sp_plan_desk[^"]*" data-spaces-id="' . $id . '"[^>]*>#', $html, $m);
        $this->assertNotEmpty($m, "desk {$id} is on the plan");

        return $m[0];
    }

    private function week(bool $admin = false, ?string $date = null): string
    {
        $this->actAs(28, $admin ? [3, 900] : [3, 901]);
        $this->spaces->access_override = $this->spaces_access();

        return $this->spaces->week_table($this->spaces->week_days(strtotime($date ?? $this->monday())), ['user_id' => 28]);
    }
}
