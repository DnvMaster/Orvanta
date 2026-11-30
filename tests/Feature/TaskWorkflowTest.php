<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\Role;
use App\Models\Task;
use App\Models\TaskParticipant;
use App\Models\User;
use App\Services\TaskWorkflowService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

class TaskWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private function assertHttpExceptionStatus(callable $callback, int $expectedStatus): void
    {
        try {
            $callback();

            $this->fail("Ожидалось HTTP-исключение со статусом {$expectedStatus}.");
        } catch (HttpExceptionInterface $exception) {
            $this->assertSame($expectedStatus, $exception->getStatusCode());
        }
    }

    public function test_task_can_pass_full_workflow_and_be_approved_by_creator(): void
    {
        $creator = $this->createUserWithPermissions('tasks.review');
        $assignee = $this->createUserWithPermissions('tasks.update');
        $task = $this->createTask($creator, $assignee);
        $workflow = app(TaskWorkflowService::class);
        $workflow->start($task, $assignee);
        $task->refresh();
        $this->assertSame('in_progress', $task->status);
        $activity = $task->activities()->where('event_type', 'started')->first();
        $this->assertNotNull($activity);
        $this->assertSame($assignee->id, $activity->user_id);
        $this->assertSame(['status' => 'new'], $activity->old_values);
        $this->assertSame(['status' => 'in_progress'], $activity->new_values);
        $workflow->submitForReview($task, $assignee);
        $task->refresh();
        $this->assertSame('review', $task->status);
        $activity = $task->activities()->where('event_type', 'submitted_for_review')->first();
        $this->assertNotNull($activity);
        $this->assertSame($assignee->id, $activity->user_id);
        $this->assertSame(['status' => 'in_progress'], $activity->old_values);
        $this->assertSame(['status' => 'review'], $activity->new_values);
        $workflow->approve($task, $creator);
        $task->refresh();
        $this->assertSame('completed', $task->status);
        $this->assertSame($creator->id, $task->reviewed_by);
        $this->assertNotNull($task->reviewed_at);
        $this->assertNotNull($task->completed_at);
        $activity = $task->activities()->where('event_type', 'approved')->first();
        $this->assertNotNull($activity);
        $this->assertSame($creator->id, $activity->user_id);
        $this->assertSame(['status' => 'review'], $activity->old_values);
        $this->assertSame('completed', $activity->new_values['status']);
        $this->assertSame($creator->id, $activity->new_values['reviewed_by']);
        $this->assertSame(3, $task->activities()->count());
    }

    public function test_creator_can_return_task_for_changes_with_reason(): void
    {
        $creator = $this->createUserWithPermissions('tasks.review');
        $assignee = $this->createUserWithPermissions('tasks.update');
        $task = $this->createTask($creator, $assignee, 'review');
        $workflow = app(TaskWorkflowService::class);
        $workflow->requestChanges($task, $creator, 'Необходимо исправить результат.');
        $task->refresh();
        $this->assertSame('in_progress', $task->status);
        $activity = $task->activities()->where('event_type', 'changes_requested')->first();
        $this->assertNotNull($activity);
        $this->assertSame($creator->id, $activity->user_id);
        $this->assertSame('Необходимо исправить результат.', $activity->metadata['reason']);
        $this->assertSame(['status' => 'review'], $activity->old_values);
        $this->assertSame(['status' => 'in_progress'], $activity->new_values);
    }

    public function test_assignee_cannot_approve_task_even_with_review_permission(): void
    {
        $creator = $this->createUserWithPermissions();
        $assignee = $this->createUserWithPermissions('tasks.update', 'tasks.review');
        $task = $this->createTask($creator, $assignee, 'review');
        $this->assertHttpExceptionStatus(
            fn () => app(TaskWorkflowService::class)->approve($task, $assignee),
            403
        );
    }

    public function test_unrelated_user_cannot_approve_task(): void
    {
        $creator = $this->createUserWithPermissions();
        $assignee = $this->createUserWithPermissions('tasks.update');
        $outsider = $this->createUserWithPermissions('tasks.review');
        $task = $this->createTask($creator, $assignee, 'review');
        $this->assertHttpExceptionStatus(
            fn () => app(TaskWorkflowService::class)->approve($task, $outsider),
            403
        );
    }

    public function test_participant_cannot_approve_task_based_on_membership_alone(): void
    {
        $creator = $this->createUserWithPermissions('tasks.review');
        $assignee = $this->createUserWithPermissions('tasks.update');
        $participant = $this->createUserWithPermissions('tasks.review', 'tasks.view');
        $task = $this->createTask($creator, $assignee, 'review');
        TaskParticipant::query()->create([
            'task_id' => $task->id,
            'user_id' => $participant->id,
            'added_by' => $creator->id,
            'added_at' => now(),
        ]);
        $this->assertHttpExceptionStatus(
            fn () => app(TaskWorkflowService::class)->approve($task, $participant),
            403
        );
        $this->assertDatabaseHas('tasks', [
            'id' => $task->id,
            'status' => 'review',
            'reviewed_by' => null,
            'completed_at' => null,
        ]);
        $this->assertSame(0, $task->activities()->count());
    }

    public function test_participant_cannot_request_changes_based_on_membership_alone(): void
    {
        $creator = $this->createUserWithPermissions('tasks.review');
        $assignee = $this->createUserWithPermissions('tasks.update');
        $participant = $this->createUserWithPermissions('tasks.review', 'tasks.view');
        $task = $this->createTask($creator, $assignee, 'review');
        TaskParticipant::query()->create([
            'task_id' => $task->id,
            'user_id' => $participant->id,
            'added_by' => $creator->id,
            'added_at' => now(),
        ]);
        $this->assertHttpExceptionStatus(
            fn () => app(TaskWorkflowService::class)->requestChanges(
                $task, $participant, 'Необходимо исправить результат.'), 403
        );
        $this->assertDatabaseHas('tasks', ['id' => $task->id, 'status' => 'review']);
        $this->assertSame(0, $task->activities()->count());
    }

    public function test_task_cannot_be_started_twice(): void
    {
        $creator = $this->createUserWithPermissions();
        $assignee = $this->createUserWithPermissions('tasks.update');
        $task = $this->createTask($creator, $assignee, 'in_progress');
        $this->assertHttpExceptionStatus(
            fn () => app(TaskWorkflowService::class)->start($task, $assignee),
            422
        );
    }

    public function test_creator_cannot_return_task_without_reason(): void
    {
        $creator = $this->createUserWithPermissions('tasks.review');
        $assignee = $this->createUserWithPermissions('tasks.update');
        $task = $this->createTask($creator, $assignee, 'review');
        $this->assertHttpExceptionStatus(
            fn () => app(TaskWorkflowService::class)->requestChanges($task, $creator, '   '),
            422
        );
    }

    public function test_task_can_complete_full_workflow_through_http_routes(): void
    {
        $creator = $this->createUserWithPermissions('tasks.review');
        $assignee = $this->createUserWithPermissions('tasks.update');
        $task = $this->createTask($creator, $assignee);
        $this->actingAs($assignee)->post(route('tasks.start', $task))->assertRedirect(route('tasks.index'));
        $this->assertDatabaseHas('tasks', ['id' => $task->id, 'status' => 'in_progress']);
        $this->actingAs($assignee)->post(route('tasks.submit-for-review', $task))->assertRedirect(route('tasks.index'));
        $this->assertDatabaseHas('tasks', ['id' => $task->id, 'status' => 'review']);
        $this->actingAs($creator)->post(route('tasks.approve', $task))->assertRedirect(route('tasks.index'));
        $this->assertDatabaseHas('tasks', [
            'id' => $task->id,
            'status' => 'completed',
            'reviewed_by' => $creator->id,
        ]);
        $this->assertNotNull($task->fresh()->completed_at);
        $this->assertSame(3, $task->activities()->count());
    }

    public function test_outsider_cannot_approve_task_through_http_route(): void
    {
        $creator = $this->createUserWithPermissions('tasks.review');
        $assignee = $this->createUserWithPermissions('tasks.update');
        $outsider = $this->createUserWithPermissions('tasks.review');
        $task = $this->createTask($creator, $assignee, 'review');
        $this->actingAs($outsider)->post(route('tasks.approve', $task))->assertForbidden();
        $this->assertDatabaseHas('tasks', [
            'id' => $task->id,
            'status' => 'review',
        ]);
        $this->assertSame(0, $task->activities()->count());
    }

    public function test_creator_can_return_task_for_changes_through_http_route(): void
    {
        $creator = $this->createUserWithPermissions('tasks.review');
        $assignee = $this->createUserWithPermissions('tasks.update');
        $task = $this->createTask($creator, $assignee, 'review');
        $this->actingAs($creator)->post(route('tasks.request-changes', $task), [
            'reason' => 'Необходимо исправить результат.',
        ])->assertRedirect(route('tasks.index'));
        $this->assertDatabaseHas('tasks', [
            'id' => $task->id,
            'status' => 'in_progress',
        ]);
        $this->assertDatabaseHas('task_activities', [
            'task_id' => $task->id,
            'user_id' => $creator->id,
            'event_type' => 'changes_requested',
        ]);
    }

    public function test_participant_cannot_request_changes_through_http_route(): void
    {
        $creator = $this->createUserWithPermissions('tasks.review');
        $assignee = $this->createUserWithPermissions('tasks.update');
        $participant = $this->createUserWithPermissions('tasks.review', 'tasks.view');
        $task = $this->createTask($creator, $assignee, 'review');
        TaskParticipant::query()->create([
            'task_id' => $task->id,
            'user_id' => $participant->id,
            'added_by' => $creator->id,
            'added_at' => now(),
        ]);
        $this->actingAs($participant)->post(route('tasks.request-changes', $task), ['reason' => 'Необходимо исправить результат.'])->assertForbidden();
        $this->assertDatabaseHas('tasks', ['id' => $task->id, 'status' => 'review']);
        $this->assertSame(0, $task->activities()->count());
    }

    public function test_assignee_cannot_approve_task_through_http_route(): void
    {
        $creator = $this->createUserWithPermissions('tasks.review');
        $assignee = $this->createUserWithPermissions('tasks.update', 'tasks.review');
        $task = $this->createTask($creator, $assignee, 'review');
        $this->actingAs($assignee)->post(route('tasks.approve', $task))->assertForbidden();
        $this->assertDatabaseHas('tasks', [
            'id' => $task->id,
            'status' => 'review',
        ]);
        $this->assertSame(0, $task->activities()->count());
    }

    public function test_outsider_cannot_start_task_through_http_route(): void
    {
        $creator = $this->createUserWithPermissions('tasks.review');
        $assignee = $this->createUserWithPermissions('tasks.update');
        $outsider = $this->createUserWithPermissions('tasks.update');
        $task = $this->createTask($creator, $assignee);
        $this->actingAs($outsider)->post(route('tasks.start', $task))->assertForbidden();
        $this->assertDatabaseHas('tasks', [
            'id' => $task->id,
            'status' => 'new',
        ]);
        $this->assertSame(0, $task->activities()->count());
    }

    public function test_outsider_cannot_submit_task_for_review_through_http_route(): void
    {
        $creator = $this->createUserWithPermissions('tasks.review');
        $assignee = $this->createUserWithPermissions('tasks.update');
        $outsider = $this->createUserWithPermissions('tasks.update');
        $task = $this->createTask($creator, $assignee, 'in_progress');
        $this->actingAs($outsider)->post(route('tasks.submit-for-review', $task))->assertForbidden();
        $this->assertDatabaseHas('tasks', [
            'id' => $task->id,
            'status' => 'in_progress',
        ]);
        $this->assertSame(0, $task->activities()->count());
    }

    private function createUserWithPermissions(string ...$slugs): User
    {
        $user = User::factory()->create(['status' => 'active']);
        $role = Role::query()->forceCreate(['name' => 'Task Workflow Test Role', 'slug' => 'task-workflow-test-'.$user->id]);
        foreach ($slugs as $slug) {
            $permission = Permission::query()->where('slug', $slug)->firstOrFail();
            $role->permissions()->attach($permission->id, ['scope' => 'own']);
        }
        $user->roles()->attach($role->id);

        return $user;
    }

    private function createTask(User $creator, User $assignee, string $status = 'new'): Task
    {
        return Task::query()->forceCreate([
            'created_by' => $creator->id,
            'assigned_to' => $assignee->id,
            'assigned_department_id' => $assignee->department_id,
            'title' => 'Workflow test '.uniqid(),
            'status' => $status,
            'priority' => 'normal',
        ]);
    }
}
