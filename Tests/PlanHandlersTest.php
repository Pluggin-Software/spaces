<?php
declare(strict_types=1);

namespace estuaries_modules\Spaces\Tests;

use estuaries\Settings;
use estuaries\StartupCache;
use estuaries_modules\Spaces\Spaces;
use estuaries_modules\Spaces\Tests\Support\PlanUploads;
use estuaries_modules\Spaces\Tests\Support\SpacesHarness;
use PHPUnit\Framework\TestCase;

/**
 * The floor plan editor's three writes (moved from Desk Reservations'
 * PlanHandlersTest): ajax_plan_upload() stages the office picture,
 * ajax_plan_save() is where a staged picture actually becomes the plan along
 * with the desks' and rooms' positions and the plan's words, and
 * ajax_plan_discard() removes a staged picture nobody saved. Admins only,
 * each answering JSON even when it refuses.
 *
 * Over the harness's real SQLite rows: positions are read back off the
 * `spaces` table and the settings off `core_settings`, so a refusal is
 * proven by what is still there, not by which statements ran. Uploads go
 * through Tests\Support\PlanUploads (Spaces::$uploads_override), which
 * writes nothing; core->app_root is the harness's scratch folder, where
 * ajax_plan_save() reads a pending picture's real bytes back off disk to
 * work out its ratio.
 */
final class PlanHandlersTest extends TestCase
{
    use SpacesHarness;

    /** Where store() would have written an upload, for this test's fixtures. */
    private const UPLOAD_DIR = '/assets/uploads';

    private PlanUploads $uploads;

    /** @var array<string,mixed> the unplaced desk */
    private array $deskA = [];

    /** @var array<string,mixed> the placed desk */
    private array $deskB = [];

    protected function setUp(): void
    {
        $this->setUpSpaces(28, [3, 900]);
        $this->person(28, 'Kevin', 'Bruce');

        $this->deskA = $this->desk('0101', 'A');
        $this->deskB = $this->desk('0101', 'B', ['plan_x' => 10, 'plan_y' => 10, 'plan_w' => 8, 'plan_h' => 8]);

        $this->uploads = new PlanUploads($this->db);
        $this->spaces->uploads_override = $this->uploads;
    }

    protected function tearDown(): void
    {
        $this->tearDownSpaces();
    }

    /* ------------------------------------------------------------ admins only */

    public function testANonAdminIsRefusedByAllThreeWithNothingWritten(): void
    {
        $this->actAs(28, [3, 901]);
        $this->spaces->access_override = $this->spaces_access();
        $this->spaces->uploaded_file_override = $this->upload($this->png(20, 10), 'plan.png');
        $this->db->exec("INSERT INTO core_files (core_files_id, file_path, deleted) VALUES (1, '/assets/uploads/spaces-plan/x.png', 0)");
        $before = [$this->positions(), $this->settings()];

        $upload  = json_decode($this->spaces->ajax_plan_upload([], ['action' => 'ajax']), true);
        $save    = json_decode($this->spaces->ajax_plan_save([], [
            'action' => 'ajax', 'positions' => json_encode([(string) $this->deskA['spaces_id'] => ['x' => 1, 'y' => 1, 'w' => 5, 'h' => 5]]), 'caption' => 'x',
        ]), true);
        $discard = json_decode($this->spaces->ajax_plan_discard([], ['action' => 'ajax', 'plan_file_id' => '1']), true);

        $this->assertNotEmpty($upload['error']);
        $this->assertNotEmpty($save['error']);
        $this->assertNotEmpty($discard['error']);
        $this->assertSame($before, [$this->positions(), $this->settings()], 'no position and no setting changed');
        $this->assertSame([], $this->uploads->stored);
        $this->assertSame([], $this->uploads->deleted);
    }

    /** Signed in with the Spaces User role only is not enough; neither is a constructor-set flag. */
    public function testTheCheckIsTheSessionsRolesNotTheIsAdminFlag(): void
    {
        $this->actAs(28, [3, 901]);
        $this->spaces->access_override = $this->spaces_access();
        $this->spaces->is_admin = true;

        $out = json_decode($this->spaces->ajax_plan_save([], $this->savePost([])), true);

        $this->assertSame(['error' => 'Only Spaces admins can change the floor plan.'], $out);
    }

    /* ------------------------------------------------------------ upload */

    public function testAnSvgIsRefused(): void
    {
        $this->spaces->uploaded_file_override = $this->upload('<svg xmlns="http://www.w3.org/2000/svg"/>', 'plan.svg');

        $this->assertUploadRefused();
    }

    public function testATextFileNamedPngIsRefused(): void
    {
        $this->spaces->uploaded_file_override = $this->upload("just some words\n", 'plan.png');

        $this->assertUploadRefused();
    }

    public function testAnSvgNamedPngIsRefused(): void
    {
        $this->spaces->uploaded_file_override = $this->upload('<svg xmlns="http://www.w3.org/2000/svg" width="20" height="10"/>', 'plan.png');

        $this->assertUploadRefused();
    }

    public function testAFileOverFiveMegabytesIsRefused(): void
    {
        $png = $this->png(20, 10);
        $this->spaces->uploaded_file_override = $this->upload($png . str_repeat("\0", 5242880 + 1 - strlen($png)), 'plan.png');
        $this->assertSame(5242881, filesize($this->spaces->uploaded_file_override['tmp_name']));

        $out = $this->assertUploadRefused();
        $this->assertStringContainsString('5 MB', $out['error']);
    }

    public function testNoFileOrAFailedUploadIsRefused(): void
    {
        $this->spaces->uploaded_file_override = null;
        $this->assertUploadRefused();

        $this->spaces->uploaded_file_override = ['name' => 'plan.png', 'type' => 'image/png', 'tmp_name' => '', 'error' => UPLOAD_ERR_PARTIAL, 'size' => 0];
        $this->assertUploadRefused();
    }

    /**
     * The upload only stages the picture, in spaces-plan: it answers a file
     * id and the picture's own URL and ratio, and leaves Settings untouched
     * — Save layout is where it becomes the plan.
     */
    public function testARealPngIsStoredInSpacesPlanWithAFileIdAndNoSettingsWrite(): void
    {
        $this->spaces->uploaded_file_override = $this->upload($this->png(20, 10), 'Office Plan.PNG');

        $out = json_decode($this->spaces->ajax_plan_upload([], ['action' => 'ajax']), true);

        $this->assertSame(['file_id' => 7, 'image' => '/assets/uploads/spaces-plan/abc.png', 'ratio' => 0.5], $out);
        $this->assertCount(1, $this->uploads->stored);
        $this->assertSame(['floor-plan.png', 'spaces-plan', true], array_slice($this->uploads->stored[0], 1));
        $this->assertSame(file_get_contents($this->spaces->uploaded_file_override['tmp_name']), $this->uploads->stored[0][0]);
        $this->assertSame([], $this->settings(), 'the upload stages the picture; it does not become the plan');
    }

    public function testAJpegIsAccepted(): void
    {
        $this->spaces->uploaded_file_override = $this->upload($this->jpeg(30, 20), 'plan.jpg');

        $out = json_decode($this->spaces->ajax_plan_upload([], ['action' => 'ajax']), true);

        $this->assertSame(0.6667, $out['ratio']);
        $this->assertSame(7, $out['file_id']);
        $this->assertSame('floor-plan.jpg', $this->uploads->stored[0][1]);
    }

    public function testTheStoredExtensionComesFromTheBytesNotTheName(): void
    {
        $this->spaces->uploaded_file_override = $this->upload($this->png(20, 10), 'plan.jpg');
        $this->spaces->ajax_plan_upload([], ['action' => 'ajax']);

        $this->assertSame('floor-plan.png', $this->uploads->stored[0][1], 'a PNG named plan.jpg');

        $this->uploads->stored = [];
        $this->spaces->uploaded_file_override = $this->upload($this->jpeg(30, 20), 'plan.png');
        $this->spaces->ajax_plan_upload([], ['action' => 'ajax']);

        $this->assertSame('floor-plan.jpg', $this->uploads->stored[0][1], 'a JPEG named plan.png');
    }

    public function testAStoreThatFailsSaysSoAndWritesNoSetting(): void
    {
        $this->spaces->uploaded_file_override = $this->upload($this->png(20, 10), 'plan.png');
        $this->uploads->store_answer = null;

        $out = json_decode($this->spaces->ajax_plan_upload([], ['action' => 'ajax']), true);

        $this->assertSame(['error' => 'The picture could not be saved.'], $out);
        $this->assertSame([], $this->settings());
    }

    /* ------------------------------------------------------------ save: positions and words */

    public function testALiveDeskIsClampedAndWritten(): void
    {
        $out = json_decode($this->spaces->ajax_plan_save([], $this->savePost([
            (string) $this->deskA['spaces_id'] => ['x' => 98, 'y' => -5, 'w' => 8, 'h' => 70],
        ])), true);

        $this->assertSame(['x' => 92.0, 'y' => 0.0, 'w' => 8.0, 'h' => 50.0], $this->positions()[(int) $this->deskA['spaces_id']]);
        $this->assertSame(['x' => 10.0, 'y' => 10.0, 'w' => 8.0, 'h' => 8.0], $this->positions()[(int) $this->deskB['spaces_id']], 'a desk not posted is left alone');

        $this->assertSame(['text' => 'Floor plan saved', 'type' => 'success'], $out['message']);
        $this->assertStringContainsString('es_sp_week', $out['table']);
        $this->assertArrayHasKey('strip', $out);
    }

    /** Rooms are placed exactly as desks are: the same positions, the same clamping. */
    public function testALiveRoomIsPlacedAndClamped(): void
    {
        $room = $this->room('Board Room');

        $this->spaces->ajax_plan_save([], $this->savePost([
            (string) $room['spaces_id'] => ['x' => 90, 'y' => 20, 'w' => 30, 'h' => 20],
        ]));

        $this->assertSame(['x' => 70.0, 'y' => 20.0, 'w' => 30.0, 'h' => 20.0], $this->positions()[(int) $room['spaces_id']]);
    }

    public function testADeletedRoomIsNotWritten(): void
    {
        $room = $this->room('Old Room', ['deleted' => 28]);

        $this->spaces->ajax_plan_save([], $this->savePost([
            (string) $room['spaces_id'] => ['x' => 1, 'y' => 1, 'w' => 5, 'h' => 5],
        ]));

        $this->assertSame(['x' => null, 'y' => null, 'w' => null, 'h' => null], $this->positions(true)[(int) $room['spaces_id']]);
    }

    public function testTheWeekOnScreenIsRedrawn(): void
    {
        $monday = strtotime('monday next week');

        $out = json_decode($this->spaces->ajax_plan_save([], ['week_start' => (string) $monday] + $this->savePost([])), true);

        $this->assertStringContainsString(date('F j', $monday), $out['table']);
    }

    public function testNullUnplacesADesk(): void
    {
        $this->spaces->ajax_plan_save([], $this->savePost([(string) $this->deskB['spaces_id'] => null]));

        $this->assertSame(['x' => null, 'y' => null, 'w' => null, 'h' => null], $this->positions()[(int) $this->deskB['spaces_id']]);
    }

    public function testAnUnknownSpaceIsNotWritten(): void
    {
        $before = $this->positions();

        $this->spaces->ajax_plan_save([], $this->savePost(['99' => ['x' => 1, 'y' => 1, 'w' => 5, 'h' => 5]]));

        $this->assertSame($before, $this->positions());
    }

    public function testABodyThatIsNotJsonIsRefused(): void
    {
        $before = $this->positions();

        $out = json_decode($this->spaces->ajax_plan_save([], ['action' => 'ajax', 'positions' => 'not json', 'caption' => 'x']), true);

        $this->assertNotEmpty($out['error']);
        $this->assertSame($before, $this->positions());
        $this->assertSame([], $this->settings());
    }

    /** The words are trimmed and length-capped, not stripped: the templates escape them. */
    public function testTheWordsAreSavedAsPlainText(): void
    {
        Settings::set($this->core, Spaces::PLAN_ALT, 'Old alt', 28);

        $this->spaces->ajax_plan_save([], $this->savePost([], [
            'caption' => '  Kitchen <b>not</b> shown ',
            'text'    => "Front <i>row</i>\nBack row",
            'alt'     => '   ',
        ]));

        $settings = $this->settings();
        $this->assertSame('Kitchen <b>not</b> shown', $settings[Spaces::PLAN_CAPTION]);
        $this->assertSame("Front <i>row</i>\nBack row", $settings[Spaces::PLAN_TEXT]);
        $this->assertArrayHasKey(Spaces::PLAN_ALT, $settings);
        $this->assertNull($settings[Spaces::PLAN_ALT], 'a blank alt clears it, so the default is used');
    }

    public function testTheWordsAreCutToLength(): void
    {
        $this->spaces->ajax_plan_save([], $this->savePost([], [
            'caption' => str_repeat('é', 300),
            'text'    => str_repeat('a', 4100),
            'alt'     => str_repeat('b', 300),
        ]));

        $settings = $this->settings();
        $this->assertSame(255, mb_strlen($settings[Spaces::PLAN_CAPTION]));
        $this->assertSame(4000, mb_strlen($settings[Spaces::PLAN_TEXT]));
        $this->assertSame(255, mb_strlen($settings[Spaces::PLAN_ALT]));
    }

    /**
     * A posted `caption[]=` arrives as an array: anything that is not a
     * plain string is treated as blank, with no warning along the way —
     * asserted directly, since a warning would otherwise land in the JSON
     * reply on a debug host.
     */
    public function testAnArrayCaptionRaisesNoWarningAndSavesBlank(): void
    {
        $warnings = [];
        set_error_handler(static function (int $errno, string $errstr) use (&$warnings): bool {
            $warnings[] = $errstr;

            return true;
        });
        try {
            $out = json_decode($this->spaces->ajax_plan_save([], $this->savePost([], ['caption' => ['x', 'y']])), true);
        } finally {
            restore_error_handler();
        }

        $this->assertSame([], $warnings);
        $this->assertSame(['text' => 'Floor plan saved', 'type' => 'success'], $out['message']);
        $this->assertArrayHasKey(Spaces::PLAN_CAPTION, $this->settings());
        $this->assertNull($this->settings()[Spaces::PLAN_CAPTION]);
    }

    /* ------------------------------------------------------------ save: plan_file_id */

    /**
     * The one path that actually makes an uploaded picture the plan: a valid
     * pending file id becomes PLAN_IMAGE/PLAN_RATIO (the ratio read back off
     * the real file, never the post), and the spaces-plan picture it
     * replaces is removed through CoreUploads::delete() by its own core_files
     * id.
     */
    public function testAValidPendingPictureMakesItCurrentAndDeletesTheOld(): void
    {
        $oldPath = self::UPLOAD_DIR . '/spaces-plan/old.png';
        $this->db->exec("INSERT INTO core_files (core_files_id, file_path, deleted) VALUES (44, '{$oldPath}', 0)");
        Settings::set($this->core, Spaces::PLAN_IMAGE, $oldPath, 28);
        Settings::set($this->core, Spaces::PLAN_RATIO, '0.75', 28);
        $newPath = $this->pendingPicture(55, 'new.png');

        $out = json_decode($this->spaces->ajax_plan_save([], $this->savePost(
            [(string) $this->deskA['spaces_id'] => ['x' => 1, 'y' => 1, 'w' => 5, 'h' => 5]],
            [],
            55
        )), true);

        $settings = $this->settings();
        $this->assertSame($newPath, $settings[Spaces::PLAN_IMAGE]);
        $this->assertSame('0.6667', $settings[Spaces::PLAN_RATIO], 'read back off the file, never the post');
        $this->assertSame([44], $this->uploads->deleted, 'the old picture, by its own core_files row');
        $this->assertSame(['x' => 1.0, 'y' => 1.0, 'w' => 5.0, 'h' => 5.0], $this->positions()[(int) $this->deskA['spaces_id']], 'the positions still save alongside the new picture');
        $this->assertSame(['text' => 'Floor plan saved', 'type' => 'success'], $out['message']);
    }

    /**
     * Desk Reservations' own picture, re-recorded by the importer (Task 14),
     * is never deleted by a save that replaces it: Desk Reservations still
     * points at it until the site is switched and cleaned up, which keeps
     * rollback safe.
     */
    public function testSavingANewPictureNeverDeletesTheImportedDeskPlanFile(): void
    {
        $this->setUpSpaces(28, [3, 900]);
        \estuaries\Settings::set($this->core, Spaces::PLAN_IMAGE, '/assets/uploads/desk-plan/floor.png', 28);
        $this->db->exec("INSERT INTO core_files (core_files_id, file_path, deleted) VALUES (7, '/assets/uploads/desk-plan/floor.png', 0)");
        $uploads = $this->planUploadsStub(newFileId: 8, newPath: '/assets/uploads/spaces-plan/new.png');
        $this->spaces->ajax_plan_save([], ['positions' => '{}', 'plan_file_id' => '8', 'week_start' => '0']);
        self::assertSame([], $uploads->deleted, 'the desk-plan file belongs to Desk Reservations until cleanup');
        // and the new picture really did take its place, so the refusal to delete is the rule, not a failed save
        self::assertSame('/assets/uploads/spaces-plan/new.png', $this->settings()[Spaces::PLAN_IMAGE]);
    }

    public function testARoomIsPlacedAndDrawnAsALinkToItsBooking(): void
    {
        $room = $this->room('Board Room', ['plan_x' => 10, 'plan_y' => 10, 'plan_w' => 20, 'plan_h' => 10]);
        \estuaries\Settings::set($this->core, Spaces::PLAN_IMAGE, '/assets/uploads/spaces-plan/p.png', 28);
        $out = $this->spaces->week_table($this->spaces->week_days(strtotime($this->workday(5))), ['user_id' => 28]);
        self::assertStringContainsString('href="/apps/spaces/m~/rooms?space=' . $room['spaces_id'] . '"', $out);
    }

    /**
     * The old picture is removed only once the new one has actually taken
     * its place in Settings. If the PLAN_IMAGE write fails, the plan is
     * still pointing at the old file — deleting it there would leave
     * Settings naming a file that no longer exists.
     */
    public function testAFailedImageSettingsWriteLeavesTheOldFileAloneAndReportsFailure(): void
    {
        $oldPath = self::UPLOAD_DIR . '/spaces-plan/old.png';
        $this->db->exec("INSERT INTO core_files (core_files_id, file_path, deleted) VALUES (44, '{$oldPath}', 0)");
        Settings::set($this->core, Spaces::PLAN_IMAGE, $oldPath, 28);
        Settings::set($this->core, Spaces::PLAN_RATIO, '0.75', 28);
        $this->pendingPicture(55, 'new.png');
        //the PLAN_IMAGE write fails, as a database refusing it would
        $this->db->exec("CREATE TRIGGER refuse_plan_image BEFORE UPDATE ON core_settings WHEN NEW.setting_key = '" . Spaces::PLAN_IMAGE . "' BEGIN SELECT RAISE(ABORT, 'refused'); END");

        $out = json_decode($this->spaces->ajax_plan_save([], $this->savePost(
            [(string) $this->deskA['spaces_id'] => ['x' => 1, 'y' => 1, 'w' => 5, 'h' => 5]],
            [],
            55
        )), true);

        $this->assertSame([], $this->uploads->deleted, 'the old picture is kept; the new one never actually took its place');
        $this->assertSame($oldPath, $this->settings()[Spaces::PLAN_IMAGE]);
        $this->assertSame(['text' => 'Some of the floor plan did not save. Try again in a minute.', 'type' => 'error'], $out['message']);

        //the refusal is what DB recorded; expects_db_errors tells
        //tearDownSpaces() this test provoked it on purpose, so it is not
        //asserted empty before being cleared (Fix round 2, finding N5).
        $this->assertStringContainsString('refused', (string) json_encode($this->db->error_array));
        $this->expects_db_errors = true;
    }

    /** The posted ratio, if any, is ignored; it is always read back off the file. */
    public function testAPostedRatioIsIgnored(): void
    {
        $this->pendingPicture(55, 'new.png');

        $post = $this->savePost([], [], 55);
        $post['ratio'] = '99';
        $this->spaces->ajax_plan_save([], $post);

        $this->assertSame('0.6667', $this->settings()[Spaces::PLAN_RATIO]);
    }

    public function testSaveRefusesAForeignFileIdAndChangesNothing(): void
    {
        $this->assertSaveRefusedWithNothingChanged(999);
    }

    public function testSaveRefusesADeletedFileIdAndChangesNothing(): void
    {
        $this->pendingPicture(7, 'gone.png');
        $this->db->exec('UPDATE core_files SET deleted = 28 WHERE core_files_id = 7');

        $this->assertSaveRefusedWithNothingChanged(7);
    }

    public function testSaveRefusesAFileOutsideSpacesPlanAndChangesNothing(): void
    {
        $this->db->exec("INSERT INTO core_files (core_files_id, file_path, deleted) VALUES (7, '/assets/uploads/avatars/x.png', 0)");

        $this->assertSaveRefusedWithNothingChanged(7);
    }

    /** Desk Reservations' folder is not Spaces' upload folder: a desk-plan file id is refused like any other. */
    public function testSaveRefusesADeskPlanFileIdAndChangesNothing(): void
    {
        $this->db->exec("INSERT INTO core_files (core_files_id, file_path, deleted) VALUES (7, '/assets/uploads/desk-plan/x.png', 0)");

        $this->assertSaveRefusedWithNothingChanged(7);
    }

    public function testSaveRefusesAFileInASubfolderOfSpacesPlanAndChangesNothing(): void
    {
        $this->db->exec("INSERT INTO core_files (core_files_id, file_path, deleted) VALUES (7, '/assets/uploads/spaces-plan/inner/x.png', 0)");

        $this->assertSaveRefusedWithNothingChanged(7);
    }

    public function testSaveRefusesAPathTraversalFileIdAndChangesNothing(): void
    {
        $this->db->exec("INSERT INTO core_files (core_files_id, file_path, deleted) VALUES (7, '/assets/uploads/spaces-plan/../../../../etc/passwd', 0)");

        $this->assertSaveRefusedWithNothingChanged(7);
    }

    /**
     * plan_folder_prefix() rtrims the configured site_upload_directory, but
     * CoreUploads::store() does not — a server configured with a trailing
     * slash ('/assets/uploads/') therefore really writes (and records) a
     * doubled slash right before 'spaces-plan'. Both sides are normalized
     * before comparing, so a legitimate upload is still accepted.
     */
    public function testATrailingSlashUploadDirStillAcceptsALegitUpload(): void
    {
        $this->core->config['site_upload_directory'] = self::UPLOAD_DIR . '/';
        $relative = self::UPLOAD_DIR . '//spaces-plan/new.png'; // the doubled slash store() would really write
        $this->writeFile($relative, $this->png(30, 20));
        $this->db->exec("INSERT INTO core_files (core_files_id, file_path, deleted) VALUES (55, '{$relative}', 0)");

        $out = json_decode($this->spaces->ajax_plan_save([], $this->savePost(
            [(string) $this->deskA['spaces_id'] => ['x' => 1, 'y' => 1, 'w' => 5, 'h' => 5]],
            [],
            55
        )), true);

        $this->assertSame(['text' => 'Floor plan saved', 'type' => 'success'], $out['message'], (string) json_encode($out));
        $this->assertSame($relative, $this->settings()[Spaces::PLAN_IMAGE]);
    }

    /** The '..' refusal still holds with a trailing-slash upload directory. */
    public function testSaveRefusesAPathTraversalFileIdWithATrailingSlashUploadDir(): void
    {
        $this->core->config['site_upload_directory'] = self::UPLOAD_DIR . '/';
        $this->db->exec("INSERT INTO core_files (core_files_id, file_path, deleted) VALUES (7, '/assets/uploads//spaces-plan/../../../../etc/passwd', 0)");

        $this->assertSaveRefusedWithNothingChanged(7);
    }

    /* ------------------------------------------------------------ discard */

    public function testDiscardDeletesAnUnusedUpload(): void
    {
        $this->db->exec("INSERT INTO core_files (core_files_id, file_path, deleted) VALUES (9, '/assets/uploads/spaces-plan/new.png', 0)");
        Settings::set($this->core, Spaces::PLAN_IMAGE, self::UPLOAD_DIR . '/spaces-plan/current.png', 28);

        $out = json_decode($this->spaces->ajax_plan_discard([], ['action' => 'ajax', 'plan_file_id' => '9']), true);

        $this->assertSame(['ok' => true], $out);
        $this->assertSame([9], $this->uploads->deleted);
    }

    public function testDiscardRefusesTheCurrentPicture(): void
    {
        $current = self::UPLOAD_DIR . '/spaces-plan/current.png';
        $this->db->exec("INSERT INTO core_files (core_files_id, file_path, deleted) VALUES (9, '{$current}', 0)");
        Settings::set($this->core, Spaces::PLAN_IMAGE, $current, 28);

        $out = json_decode($this->spaces->ajax_plan_discard([], ['action' => 'ajax', 'plan_file_id' => '9']), true);

        $this->assertNotEmpty($out['error']);
        $this->assertSame([], $this->uploads->deleted);
    }

    public function testDiscardRefusesAFileOutsideSpacesPlan(): void
    {
        $this->db->exec("INSERT INTO core_files (core_files_id, file_path, deleted) VALUES (9, '/assets/uploads/avatars/x.png', 0)");

        $out = json_decode($this->spaces->ajax_plan_discard([], ['action' => 'ajax', 'plan_file_id' => '9']), true);

        $this->assertNotEmpty($out['error']);
        $this->assertSame([], $this->uploads->deleted);
    }

    /** Desk Reservations' picture (the importer's re-recorded file) can never be discarded from here. */
    public function testDiscardRefusesTheDeskPlanFile(): void
    {
        $this->db->exec("INSERT INTO core_files (core_files_id, file_path, deleted) VALUES (9, '/assets/uploads/desk-plan/floor.png', 0)");

        $out = json_decode($this->spaces->ajax_plan_discard([], ['action' => 'ajax', 'plan_file_id' => '9']), true);

        $this->assertNotEmpty($out['error']);
        $this->assertSame([], $this->uploads->deleted);
    }

    public function testDiscardRefusesAPathTraversal(): void
    {
        $this->db->exec("INSERT INTO core_files (core_files_id, file_path, deleted) VALUES (9, '/assets/uploads/spaces-plan/../avatars/x.png', 0)");

        $out = json_decode($this->spaces->ajax_plan_discard([], ['action' => 'ajax', 'plan_file_id' => '9']), true);

        $this->assertNotEmpty($out['error']);
        $this->assertSame([], $this->uploads->deleted);
    }

    public function testDiscardRefusesAForeignId(): void
    {
        $out = json_decode($this->spaces->ajax_plan_discard([], ['action' => 'ajax', 'plan_file_id' => '404']), true);

        $this->assertNotEmpty($out['error']);
        $this->assertSame([], $this->uploads->deleted);
    }

    /* ------------------------------------------------------------ the harness */

    /** Settings::set() runs on the harness's SQLite (SqliteDB bridges ON DUPLICATE KEY UPDATE): a second write updates the one row. */
    public function testASettingIsWrittenOnceAndUpdatedInPlace(): void
    {
        self::assertTrue(Settings::set($this->core, Spaces::PLAN_CAPTION, 'one', 28));
        self::assertTrue(Settings::set($this->core, Spaces::PLAN_CAPTION, 'two', 28));

        self::assertSame([Spaces::PLAN_CAPTION => 'two'], $this->settings());
        self::assertSame(1, (int) $this->db->select('SELECT COUNT(*) AS n FROM core_settings WHERE setting_key = :k', ['k' => Spaces::PLAN_CAPTION], 1)['n']);
        self::assertNull($this->db->error_array ?? null);
    }

    /* -------------------------------------------------------------- helpers */

    private function assertUploadRefused(): array
    {
        $this->uploads->stored = [];

        $out = json_decode($this->spaces->ajax_plan_upload([], ['action' => 'ajax']), true);

        $this->assertIsArray($out);
        $this->assertNotEmpty($out['error'] ?? null);
        $this->assertArrayNotHasKey('image', $out);
        $this->assertSame([], $this->uploads->stored, 'store() is never reached');
        $this->assertSame([], $this->settings());

        return $out;
    }

    /** A save naming $file_id is refused, and not even the positions or the words are saved. */
    private function assertSaveRefusedWithNothingChanged(int $file_id): void
    {
        $before = [$this->positions(), $this->settings()];

        $out = json_decode($this->spaces->ajax_plan_save([], $this->savePost(
            [(string) $this->deskA['spaces_id'] => ['x' => 1, 'y' => 1, 'w' => 5, 'h' => 5]],
            ['caption' => 'x'],
            $file_id
        )), true);

        $this->assertNotEmpty($out['error']);
        $this->assertSame($before, [$this->positions(), $this->settings()], 'nothing saved at all, not even the positions or the words');
        $this->assertSame([], $this->uploads->deleted);
    }

    private function savePost(array $positions, array $words = [], ?int $plan_file_id = null): array
    {
        $post = $words + [
            'action'     => 'ajax',
            'positions'  => json_encode((object) $positions),
            'caption'    => '',
            'text'       => '',
            'alt'        => '',
            'week_start' => (string) strtotime('monday next week'),
        ];
        if ($plan_file_id !== null) {
            $post['plan_file_id'] = (string) $plan_file_id;
        }

        return $post;
    }

    /**
     * The brief's name for a staged upload: a real 30×20 PNG at $newPath
     * under the scratch app_root, its core_files row as id $newFileId, and
     * a fresh PlanUploads on the module. Returns the fake, to read what it
     * deleted.
     */
    private function planUploadsStub(int $newFileId, string $newPath): PlanUploads
    {
        $this->writeFile($newPath, $this->png(30, 20));
        $this->db->insert(
            'INSERT INTO core_files (core_files_id, file_path, deleted) VALUES (:id, :path, 0)',
            ['id' => $newFileId, 'path' => $newPath]
        );

        $this->uploads = new PlanUploads($this->db);
        $this->spaces->uploads_override = $this->uploads;

        return $this->uploads;
    }

    /** A pending upload in spaces-plan, real bytes on disk and its core_files row. Returns its path. */
    private function pendingPicture(int $id, string $name): string
    {
        $path = self::UPLOAD_DIR . '/spaces-plan/' . $name;
        $this->writeFile($path, $this->png(30, 20));
        $this->db->insert(
            'INSERT INTO core_files (core_files_id, file_path, deleted) VALUES (:id, :path, 0)',
            ['id' => $id, 'path' => $path]
        );

        return $path;
    }

    /** $bytes at $relative under the scratch app_root, where ajax_plan_save() reads a pending picture. */
    private function writeFile(string $relative, string $bytes): void
    {
        $full = $this->scratch . $relative;
        if (!is_dir(dirname($full))) {
            mkdir(dirname($full), 0775, true);
        }
        file_put_contents($full, $bytes);
    }

    /** A $_FILES entry for $bytes written to the scratch folder. */
    private function upload(string $bytes, string $name): array
    {
        $path = $this->scratch . '/' . bin2hex(random_bytes(4));
        file_put_contents($path, $bytes);

        return ['name' => $name, 'type' => 'image/png', 'tmp_name' => $path, 'error' => UPLOAD_ERR_OK, 'size' => strlen($bytes)];
    }

    private function png(int $w, int $h): string
    {
        $im = imagecreatetruecolor($w, $h);
        ob_start();
        imagepng($im);

        return (string) ob_get_clean();
    }

    private function jpeg(int $w, int $h): string
    {
        $im = imagecreatetruecolor($w, $h);
        ob_start();
        imagejpeg($im);

        return (string) ob_get_clean();
    }

    /** core_settings, key => value, StartupCache's stamp left out. */
    private function settings(): array
    {
        Settings::forget();
        $out = [];
        foreach ($this->rows('SELECT setting_key, setting_value FROM core_settings ORDER BY setting_key') as $row) {
            if ($row['setting_key'] === StartupCache::STAMP_KEY) {
                continue;
            }
            $out[$row['setting_key']] = $row['setting_value'];
        }

        return $out;
    }

    /**
     * Every live space's position, spaces_id => {x, y, w, h} as floats (or
     * nulls); $with_deleted takes in deleted rows too.
     *
     * @return array<int, array{x: ?float, y: ?float, w: ?float, h: ?float}>
     */
    private function positions(bool $with_deleted = false): array
    {
        $out = [];
        foreach ($this->rows('SELECT spaces_id, plan_x, plan_y, plan_w, plan_h FROM spaces' . ($with_deleted ? '' : ' WHERE deleted = 0') . ' ORDER BY spaces_id') as $row) {
            $out[(int) $row['spaces_id']] = [
                'x' => $row['plan_x'] === null ? null : (float) $row['plan_x'],
                'y' => $row['plan_y'] === null ? null : (float) $row['plan_y'],
                'w' => $row['plan_w'] === null ? null : (float) $row['plan_w'],
                'h' => $row['plan_h'] === null ? null : (float) $row['plan_h'],
            ];
        }

        return $out;
    }
}
