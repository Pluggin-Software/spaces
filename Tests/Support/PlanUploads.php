<?php
declare(strict_types=1);

namespace estuaries_modules\Spaces\Tests\Support;

use estuaries\CoreUploads;
use estuaries\DB;

/**
 * A CoreUploads for the floor plan tests (Spaces::$uploads_override): store()
 * writes nothing and answers what the test says, recording what it was
 * given; get_entry() reads the harness's real core_files rows; delete()
 * records the id and marks the row deleted, as the real one does, without
 * touching any file.
 */
final class PlanUploads extends CoreUploads
{
    /** @var list<array{0: string, 1: string, 2: ?string, 3: bool}> store()'s arguments, call by call */
    public array $stored = [];

    /** @var list<int> core_files ids delete() was called with */
    public array $deleted = [];

    /** What store() answers. */
    public ?array $store_answer = ['id' => 7, 'path' => '/assets/uploads/spaces-plan/abc.png', 'url' => '/assets/uploads/spaces-plan/abc.png'];

    /** Never the parent's constructor: it would read site config this fake has no use for. */
    public function __construct(private readonly DB $files_db)
    {
    }

    public function store(string $bytes, string $file_name, ?string $folder = null, bool $random = false): ?array
    {
        $this->stored[] = [$bytes, $file_name, $folder, $random];

        return $this->store_answer;
    }

    public function get_entry($core_files_id)
    {
        return $this->files_db->select('SELECT * FROM core_files WHERE core_files_id = :id', ['id' => (int) $core_files_id], 1);
    }

    public function delete($id)
    {
        $this->deleted[] = (int) $id;
        $file = $this->get_entry($id);
        $this->files_db->update('UPDATE core_files SET deleted = 28 WHERE core_files_id = :id', ['id' => (int) $id]);

        return $file;
    }
}
