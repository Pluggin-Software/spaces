<?php
declare(strict_types=0);

namespace estuaries_modules\Spaces\Concerns;

use estuaries\CoreUploads;
use estuaries\Settings;
use estuaries_modules\Spaces\FloorPlan;

/**
 * The floor plan, moved from Desk Reservations 1.16.1 (ajax_plan_upload(),
 * ajax_plan_save(), ajax_plan_discard(), desk_plan_folder_prefix(),
 * is_desk_plan_file(), delete_desk_plan_file_by_path(), uploaded_file(),
 * uploads(), floor_plan()), with desks AND rooms on the one plan.
 *
 * What changed on the way over:
 *  - Uploads go to Spaces::PLAN_FOLDER ('spaces-plan'), and ajax_plan_save()
 *    takes a `plan_file_id` only from there. A replaced picture is deleted
 *    only when it, too, is in spaces-plan — never one in Desk Reservations'
 *    'desk-plan' folder (Spaces::OLD_PLAN_FOLDER): the importer re-records
 *    Desk Reservations' own picture, which Desk Reservations still points at
 *    until the site is switched and cleaned up, so leaving it keeps rollback
 *    safe.
 *  - The folder checks take the folder (plan_folder_prefix(),
 *    is_plan_file()), so the importer can ask about desk-plan with the same
 *    rule.
 *  - Positions are every live space's, desks and rooms (FloorPlan::clean()
 *    against Inventory::all()). floor_plan() draws a room as a link to its
 *    booking on the Rooms tab; a desk stays the bookable desk it was.
 *  - The admin check is access()->is_admin(), read from the session, so a
 *    handler never depends on what the constructor happened to set.
 *
 * Part of the Spaces class, split out by topic; runs as Spaces, with db,
 * core, session, links, $answer_week, access(), inventory(),
 * booking_answer() (Concerns\Desks), default_to_me() and json() belonging to
 * the host class.
 */
trait Plan
{
    /**
     * The floor plan editor's Upload: the office picture the desks and
     * rooms are placed on. Admins only. PNG or JPEG, 5 MB at most, checked
     * by name, by its bytes (finfo) and by being a picture getimagesize()
     * can read, so an SVG — which can carry script — never reaches the
     * uploads folder, by any name.
     *
     * Stored under a random name in uploads/spaces-plan, with the extension
     * its bytes say (a PNG named plan.jpg is stored as a .png). It does not
     * touch PLAN_IMAGE or PLAN_RATIO: the picture waits on disk until
     * ajax_plan_save() posts its file id back as `plan_file_id`, which is
     * where it actually becomes the plan. Cancel in the editor therefore
     * needs nothing undone here; an upload nobody saves is cleaned up by
     * ajax_plan_discard() instead.
     *
     * Answers JSON: {"file_id": int, "image": url, "ratio": n}, or
     * {"error": "…"}. ratio is height over width AFTER EXIF orientation
     * (FloorPlan::image_ratio()), so a phone photo taken sideways is not
     * drawn sideways.
     */
    public function ajax_plan_upload($get = [], $post = []): string
    {
        if (!$this->access()->is_admin()) {
            return $this->json(['error' => 'Only Spaces admins can change the floor plan.']);
        }

        $not_a_picture = 'The floor plan must be a PNG or JPEG picture.';

        $file = $this->uploaded_file();
        if (!is_array($file) || is_array($file['name'] ?? null) || (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            return $this->json(['error' => 'Choose a picture of your office to upload.']);
        }

        $error = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
            return $this->json(['error' => 'The picture is over 5 MB. Save it smaller and try again.']);
        }

        $tmp = (string) ($file['tmp_name'] ?? '');
        if ($error !== UPLOAD_ERR_OK || $tmp === '' || !is_file($tmp)) {
            return $this->json(['error' => "The picture didn't arrive. Try again."]);
        }

        if (max((int) @filesize($tmp), (int) ($file['size'] ?? 0)) > self::PLAN_MAX_BYTES) {
            return $this->json(['error' => 'The picture is over 5 MB. Save it smaller and try again.']);
        }

        $ext = strtolower(pathinfo((string) $file['name'], PATHINFO_EXTENSION));
        if (!in_array($ext, self::PLAN_EXTENSIONS, true)) {
            return $this->json(['error' => $not_a_picture]);
        }

        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($tmp);
        if (!in_array($mime, self::PLAN_MIME_TYPES, true)) {
            return $this->json(['error' => $not_a_picture]);
        }

        $size = @getimagesize($tmp);
        if ($size === false || (int) $size[0] <= 0 || (int) $size[1] <= 0) {
            return $this->json(['error' => $not_a_picture]);
        }

        $bytes  = (string) file_get_contents($tmp);
        $stored = $this->uploads()->store($bytes, 'floor-plan.' . self::PLAN_MIME_EXTENSIONS[$mime], self::PLAN_FOLDER, true);
        if (!is_array($stored) || empty($stored['url']) || empty($stored['id'])) {
            return $this->json(['error' => 'The picture could not be saved.']);
        }

        $ratio = FloorPlan::image_ratio($bytes, (int) $size[0], (int) $size[1]);

        return $this->json(['file_id' => (int) $stored['id'], 'image' => (string) $stored['url'], 'ratio' => $ratio]);
    }

    /**
     * The editor's Save layout: where each desk and room sits on the plan,
     * in percent of the picture, and the plan's caption, text version and
     * alt text. Admins only.
     *
     * Posts `positions`, JSON of spaces id => {x, y, w, h} or null (taken
     * off the plan), for the spaces that changed; FloorPlan::clean() drops
     * any id that is not a live space and clamps the rest onto the picture.
     * The words are kept as plain text (trimmed and length capped; the
     * templates that print them are autoescaped); a blank one is cleared, so
     * the alt text falls back to its default.
     *
     * `plan_file_id` is the picture ajax_plan_upload() stored, waiting to
     * become the plan — this is where an upload actually takes effect.
     * Checked, and refused with nothing saved at all (not even the positions
     * or the words) BEFORE anything else is written, unless it names a
     * not-deleted `core_files` row store() itself wrote into spaces-plan:
     * is_plan_file() builds that folder's prefix the same way
     * CoreUploads::store() does and requires an exact match with no `..`,
     * never a loose substring check. The ratio is never taken from the post —
     * it is read back off the file on disk, after EXIF orientation
     * (FloorPlan::image_ratio()), so a crafted ratio can never distort the
     * plan. Once the new picture is set (both settings written), the picture
     * it replaces is removed through CoreUploads::delete(), but only when
     * that old picture is itself a non-deleted spaces-plan upload — Desk
     * Reservations' own desk-plan picture, which the importer re-records, is
     * never deleted here, and a picture with no core_files row of its own is
     * simply left in place.
     *
     * Answers as a booking does — {"message", "date", "table", "strip"}, the
     * week on screen (`week_start`) redrawn — or {"error": "…"}.
     */
    public function ajax_plan_save($get = [], $post = []): string
    {
        if (!$this->access()->is_admin()) {
            return $this->json(['error' => 'Only Spaces admins can change the floor plan.']);
        }

        $positions = json_decode((string) (is_string($post['positions'] ?? null) ? $post['positions'] : ''), true);
        if (!is_array($positions)) {
            return $this->json(['error' => 'The layout could not be read. Reload the page and try again.']);
        }

        $current_image = trim((string) (Settings::get($this->core, self::PLAN_IMAGE) ?? ''));
        $new_image = null;
        $new_ratio = null;
        $old_image_to_delete = null;

        $plan_file_id = isset($post['plan_file_id']) && is_scalar($post['plan_file_id']) && $post['plan_file_id'] !== '' ? (int) $post['plan_file_id'] : 0;
        if ($plan_file_id > 0) {
            $file = $this->uploads()->get_entry($plan_file_id);
            $path = is_array($file) ? (string) ($file['file_path'] ?? '') : '';
            if (!is_array($file) || $file === [] || (int) ($file['deleted'] ?? 0) !== 0 || !$this->is_plan_file($path, self::PLAN_FOLDER)) {
                return $this->json(['error' => 'That picture is no longer available. Upload it again.']);
            }

            if ($path !== $current_image) {
                $full  = $this->core->app_root . $path;
                $size  = @getimagesize($full);
                $bytes = $size !== false ? (string) @file_get_contents($full) : '';
                if ($size === false || (int) $size[0] <= 0 || (int) $size[1] <= 0 || $bytes === '') {
                    return $this->json(['error' => 'That picture could not be read. Upload it again.']);
                }

                $new_image = $path;
                $new_ratio = FloorPlan::image_ratio($bytes, (int) $size[0], (int) $size[1]);
                $old_image_to_delete = $current_image !== '' ? $current_image : null;
            }
        }

        $live = array_map('intval', array_column($this->inventory()->all(), 'spaces_id'));

        $failed = false;
        foreach (FloorPlan::clean($positions, $live) as $id => $at) {
            $saved = $this->db->update(
                'UPDATE spaces SET plan_x = :x, plan_y = :y, plan_w = :w, plan_h = :h WHERE spaces_id = :id',
                [
                    'x'  => $at['x'] ?? null,
                    'y'  => $at['y'] ?? null,
                    'w'  => $at['w'] ?? null,
                    'h'  => $at['h'] ?? null,
                    'id' => (int) $id,
                ]
            );
            $failed = $failed || !$saved;
        }

        $user_id = $this->access()->me() ?: null;

        //Tracked apart from $failed: the old picture is only ever removed
        //once the new one has actually taken its place in Settings. If
        //either write fails, PLAN_IMAGE may still be pointing at the old
        //path (or, worse, now be out of step with PLAN_RATIO) — deleting the
        //old file in that case would leave the plan pointing at a file that
        //no longer exists.
        $image_ok = true;
        if ($new_image !== null) {
            $image_ok = Settings::set($this->core, self::PLAN_IMAGE, $new_image, $user_id)
                && Settings::set($this->core, self::PLAN_RATIO, (string) $new_ratio, $user_id);
            $failed = !$image_ok || $failed;
        }

        foreach ([self::PLAN_CAPTION => ['caption', 255], self::PLAN_TEXT => ['text', 4000], self::PLAN_ALT => ['alt', 255]] as $key => [$field, $max]) {
            if (!array_key_exists($field, $post)) {
                continue;
            }
            //is_string(), not a (string) cast: a posted caption[]=... arrives
            //as an array, and casting it would raise "Array to string
            //conversion" into the JSON reply. Anything not a plain string is
            //treated the same as blank.
            $value = is_string($post[$field]) ? mb_substr(trim($post[$field]), 0, $max) : '';
            $failed = !Settings::set($this->core, $key, $value === '' ? null : $value, $user_id) || $failed;
        }

        if ($old_image_to_delete !== null && $image_ok) {
            $this->delete_plan_file_by_path($old_image_to_delete);
        }

        $this->answer_week = max(0, (int) (is_scalar($post['week_start'] ?? null) ? $post['week_start'] : 0));
        $message = $failed
            ? ['text' => 'Some of the floor plan did not save. Try again in a minute.', 'type' => 'error']
            : ['text' => 'Floor plan saved', 'type' => 'success'];

        return $this->booking_answer($message, $this->default_to_me($post), null);
    }

    /**
     * Discards a floor plan picture ajax_plan_upload() stored but Save
     * layout never used: the editor's Cancel, and a second upload replacing
     * a first one not yet saved. Admins only. Refuses the current PLAN_IMAGE
     * and anything not a not-deleted spaces-plan upload, the same check
     * ajax_plan_save() makes before it will act on a `plan_file_id`.
     *
     * Answers JSON: {"ok": true}, or {"error": "…"}.
     */
    public function ajax_plan_discard($get = [], $post = []): string
    {
        if (!$this->access()->is_admin()) {
            return $this->json(['error' => 'Only Spaces admins can change the floor plan.']);
        }

        $plan_file_id = isset($post['plan_file_id']) && is_scalar($post['plan_file_id']) && $post['plan_file_id'] !== '' ? (int) $post['plan_file_id'] : 0;
        if ($plan_file_id <= 0) {
            return $this->json(['error' => 'Nothing to discard.']);
        }

        $file = $this->uploads()->get_entry($plan_file_id);
        $path = is_array($file) ? (string) ($file['file_path'] ?? '') : '';
        if (!is_array($file) || $file === [] || (int) ($file['deleted'] ?? 0) !== 0 || !$this->is_plan_file($path, self::PLAN_FOLDER)) {
            return $this->json(['error' => 'That picture is no longer available.']);
        }

        $current_image = trim((string) (Settings::get($this->core, self::PLAN_IMAGE) ?? ''));
        if ($current_image !== '' && $current_image === $path) {
            return $this->json(['error' => 'That picture is the current floor plan and cannot be discarded.']);
        }

        $this->uploads()->delete($plan_file_id);

        return $this->json(['ok' => true]);
    }

    /**
     * The relative-path prefix CoreUploads::store() writes an upload in
     * $folder under, built the same way store() builds it: the site's own
     * upload folder, then the folder segment as safe_folder() would
     * normalize it, with a trailing slash.
     */
    private function plan_folder_prefix(string $folder): string
    {
        $base = rtrim((string) ($this->core->config['site_upload_directory'] ?? '/assets/uploads'), '/');
        $safe = CoreUploads::safe_folder($folder) ?? '/' . trim($folder, '/');

        return $base . $safe . '/';
    }

    /**
     * Whether $file_path is a file store() wrote into $folder: an exact
     * match against the prefix store() builds, no `..` anywhere, and nothing
     * after the prefix but a bare file name — never a loose substring match,
     * which a crafted path elsewhere on the site would also satisfy.
     *
     * Repeated slashes are collapsed on both sides before comparing.
     * plan_folder_prefix() rtrims the configured site_upload_directory, but
     * CoreUploads::store() does not, so a server configured with a trailing
     * slash ('/assets/uploads/') has store() write
     * '/assets/uploads//spaces-plan/x.png' — a literal doubled slash the
     * un-normalized prefix never matched, refusing every save. Collapsing
     * '//' to '/' on both strings only removes empty path segments; it can
     * never turn one path segment into two, so it does not weaken the
     * no-subfolder rule below.
     */
    private function is_plan_file(string $file_path, string $folder): bool
    {
        if ($file_path === '' || str_contains($file_path, '..')) {
            return false;
        }

        $prefix = preg_replace('~/+~', '/', $this->plan_folder_prefix($folder));
        $path   = preg_replace('~/+~', '/', $file_path);
        if (!str_starts_with($path, $prefix)) {
            return false;
        }

        $name = substr($path, strlen($prefix));

        return $name !== '' && !str_contains($name, '/');
    }

    /**
     * The picture PLAN_IMAGE used to point at, removed through
     * CoreUploads::delete() — but only when it is still a non-deleted
     * spaces-plan upload of its own. Desk Reservations' desk-plan picture
     * (re-recorded by the importer, still Desk Reservations' own plan until
     * cleanup) and a picture with no core_files row are left on disk.
     */
    private function delete_plan_file_by_path(string $file_path): void
    {
        if (!$this->is_plan_file($file_path, self::PLAN_FOLDER)) {
            return;
        }

        $old_file = $this->db->select(
            'SELECT core_files_id FROM core_files WHERE file_path = :path AND deleted = 0',
            ['path' => $file_path],
            1
        );
        if (is_array($old_file) && isset($old_file['core_files_id'])) {
            $this->uploads()->delete((int) $old_file['core_files_id']);
        }
    }

    /**
     * The picture posted to ajax_plan_upload(), as $_FILES holds it, or null.
     * Only a file PHP itself received counts. A test hands one in through
     * $uploaded_file_override.
     */
    protected function uploaded_file(): ?array
    {
        if ($this->uploaded_file_override !== null) {
            return $this->uploaded_file_override;
        }

        $file = $_FILES['plan'] ?? null;
        if (!is_array($file)) {
            return null;
        }
        if ((int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK
            && !is_uploaded_file((string) ($file['tmp_name'] ?? ''))) {
            return null;
        }

        return $file;
    }

    /** Where the plan's pictures are stored and looked up. A test hands in a fake through $uploads_override. */
    protected function uploads(): CoreUploads
    {
        return $this->uploads_override ?? new CoreUploads($this->core);
    }

    /**
     * The floor plan: the site's own picture from Settings, and each desk
     * and room drawn where it was placed on it. Positions are stored in
     * percent of the picture's width (x, w) and height (y, h); the svg's
     * viewBox is 100 wide and 100 x ratio tall, so y and h are scaled by the
     * ratio here, and the unscaled percents go to the editor as data-x …
     * data-h. A space with no position is not drawn and is named in the text
     * version.
     *
     * Each desk carries its state for every column of the week (data-s1 …
     * data-s5), so javascript.js can show any day without asking the
     * server. A room carries the link to its booking on the Rooms tab
     * ({links.rooms}?space={id}) instead: rooms are booked by the hour,
     * there, not from this week.
     *
     * $spaces is every live space (Inventory::all(): desks first, then
     * rooms), and its order is each space's rank — the editor's tray order.
     * With no picture, 'image' is '' and the template draws no plan.
     *
     * @param list<array<string,mixed>> $spaces
     */
    private function floor_plan(array $spaces, array $rows, array $columns): array
    {
        $image   = (string) (Settings::get($this->core, self::PLAN_IMAGE) ?? '');
        $ratio   = (float) (Settings::get($this->core, self::PLAN_RATIO) ?? 0);
        $ratio   = $ratio > 0 ? $ratio : 0.75;
        $alt     = (string) (Settings::get($this->core, self::PLAN_ALT) ?? '');
        $caption = (string) (Settings::get($this->core, self::PLAN_CAPTION) ?? '');
        $text    = (string) (Settings::get($this->core, self::PLAN_TEXT) ?? '');

        $rows_by_id = [];
        foreach ($rows as $row) {
            $rows_by_id[(int) $row['id']] = $row;
        }

        $rooms_link = (string) ($this->links['rooms'] ?? '');

        $desks = $rooms = $placed = $unplaced = $room_labels = $on_plan = [];
        //a space's position in Inventory::all()'s order (desks by
        //room_number and desk_number, then rooms by name), placed or not —
        //the editor uses it to insert a space unplaced during a session
        //where it belongs, not at the end.
        $rank = 0;
        foreach ($spaces as $space) {
            $id      = (int) $space['spaces_id'];
            $is_room = ($space['kind'] ?? '') === 'room';
            $label   = $is_room
                ? FloorPlan::room_label((string) ($space['name'] ?? ''))
                : FloorPlan::label((string) ($space['room_number'] ?? ''), (string) ($space['desk_number'] ?? ''));
            $kind    = $is_room ? 'room' : 'desk';

            $pos = [];
            foreach (['x', 'y', 'w', 'h'] as $k) {
                $v = $space['plan_' . $k] ?? null;
                $pos[$k] = is_numeric($v) ? (float) $v : null;
            }
            if (in_array(null, $pos, true)) {
                $unplaced[] = ['id' => $id, 'kind' => $kind, 'label' => $label['text'], 'long' => $label['long'], 'rank' => $rank];
                $rank++;
                continue;
            }

            $item = [
                'id'    => $id,
                'kind'  => $kind,
                'label' => $label['text'],
                'long'  => $label['long'],
                'rank'  => $rank,
                //viewBox units: x and w as stored, y and h times the ratio
                'x' => $pos['x'], 'y' => round($pos['y'] * $ratio, 3),
                'w' => $pos['w'], 'h' => round($pos['h'] * $ratio, 3),
                //percent of the picture, for the editor
                'px' => $pos['x'], 'py' => $pos['y'], 'pw' => $pos['w'], 'ph' => $pos['h'],
            ];
            $rank++;
            $on_plan[] = $item;

            if ($is_room) {
                $item['href'] = $rooms_link . '?space=' . $id;
                $rooms[] = $item;
                $room_labels[] = $label['text'];
                continue;
            }

            $placed[] = ['id' => $id, 'label' => $label['text']] + $pos;

            $row = $rows_by_id[$id] ?? null;
            $states = [];
            foreach ($columns as $i => $col) {
                $cell = $row['cells'][$i] ?? null;
                $states[$col['col']] = !empty($cell['holiday']) ? 'closed' : ($cell['state'] ?? 'free');
            }
            $item['states'] = $states;
            $desks[] = $item;
        }

        $unplaced_labels = array_column($unplaced, 'label');
        $unplaced_line   = FloorPlan::unplaced_line($unplaced_labels);

        //An admin's own written text still gets the generated "Not on the
        //plan" line for whichever spaces are not placed right now, worked
        //out fresh here, so a space added later is never silently missing
        //from it — unless their text already ends with that identical line,
        //which would otherwise double it. Nothing is appended when every
        //space is placed.
        if ($text !== '') {
            $display_text = ($unplaced_line !== '' && !str_ends_with($text, $unplaced_line))
                ? rtrim($text) . "\n" . $unplaced_line
                : $text;
        } else {
            $display_text = FloorPlan::text($placed, $unplaced_labels, $room_labels);
        }

        return [
            'image'       => $image,
            'ratio'       => $ratio,
            'height'      => round(100 * $ratio, 3),
            'alt'         => $alt,
            'caption'     => $caption,
            'text'        => $display_text,
            //what is stored, for the editor: '' when the text is written for you
            'text_set'    => $text,
            'desks'       => $desks,
            'rooms'       => $rooms,
            //desks and rooms with a position, in rank order: the editor's
            //es_sp_plan_placed, which still holds them with no picture yet
            'placed'      => $on_plan,
            'unplaced'    => $unplaced,
            //whether the text version speaks of rooms as well as desks
            'has_rooms'   => in_array('room', array_column(array_merge($on_plan, $unplaced), 'kind'), true),
            'can_arrange' => $this->access()->is_admin(),
        ];
    }
}
