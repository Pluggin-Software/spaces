<?php
declare(strict_types=1);

namespace estuaries_modules\Spaces\Tests\Support;

use Tests\Support\RecordingProgrammaticTasks;

/**
 * The harness's default CoreTasks double (Task 10, Concerns\Rooms::tasks()):
 * records add_task_programatical()/delete_programmatic_tasks_by_token()/
 * mark_programmatic_task_as_done()/fire_task_done_hook() like its parent,
 * and answers "no task on file" to get_programmatic_task() rather than
 * reaching the real CoreTasks' database query — core_tasks is not a table
 * the harness carries, the same reason RecordingCalendar stands in for
 * GoogleCalendar. A test that cares about the close/fire behavior itself
 * (ApprovalsTest's own SpacesApproverTasks) replaces $spaces->tasks_override
 * with its own instance and sets ->task.
 *
 * No real Core is built to construct this (root CLAUDE.md,
 * "No test constructs a real Core") — it needs none of CoreTasks'
 * constructor-set properties.
 */
final class NoOpTasks extends RecordingProgrammaticTasks
{
    public function __construct()
    {
        $this->set_tokenprefix('es_spaces');
    }

    public function get_programmatic_task(string $token, mixed $user_id): array|false
    {
        return false;
    }
}
