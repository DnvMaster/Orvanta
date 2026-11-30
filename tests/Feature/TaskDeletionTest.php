<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\Role;
use App\Models\Task;
use App\Models\TaskParticipant;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TaskDeletionTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_with_delete_permission_can_soft_delete_accessible_task(): void
    {
        $user = $this->createUserWithPermission('tasks.delete');
        $task = $this->createTask($user, $user);
        $response = $this->actingAs($user)->delete(route('tasks.destroy', $task));
        $response->assertRedirect(route('tasks.index'));
        $this->assertSoftDeleted('tasks', ['id' => $task->id]);
        $this->assertDatabaseHas('task_activities', [
            'task_id' => $task->id,
            'user_id' => $user->id,
            'event_type' => 'deleted',
        ]);
    }

    public function test_user_without_delete_permission_cannot_delete_task(): void
    {
        $user = $this->createUserWithPermission('tasks.view');
        $task = $this->createTask($user, $user);
        $this->actingAs($user)->delete(route('tasks.destroy', $task))->assertForbidden();
        $this->assertDatabaseHas('tasks', ['id' => $task->id, 'deleted_at' => null]);
    }

    public function test_participant_cannot_delete_task_based_on_membership_alone(): void
    {
        $user = $this->createUserWithPermission('tasks.view');
        $this->grantPermission($user, 'tasks.delete');
        $anotherEmployee = User::factory()->create(['status' => 'active']);
        $task = $this->createTask($anotherEmployee, $anotherEmployee);
        TaskParticipant::query()->create([
            'task_id' => $task->id,
            'user_id' => $user->id,
            'added_by' => $anotherEmployee->id,
            'added_at' => now(),
        ]);
        $this->actingAs($user)->delete(route('tasks.destroy', $task))->assertForbidden();
        $this->assertDatabaseHas('tasks', ['id' => $task->id, 'deleted_at' => null]);
        $this->assertDatabaseMissing('task_activities', ['task_id' => $task->id, 'event_type' => 'deleted']);
    }

    public function test_user_with_view_deleted_permission_can_open_trash(): void
    {
        $user = $this->createUserWithPermission('tasks.view_deleted');
        $response = $this->actingAs($user)->get(route('tasks.trash'));
        $response->assertOk();
    }

    public function test_user_without_view_deleted_permission_cannot_open_trash(): void
    {
        $user = $this->createUserWithPermission('tasks.view');
        $this->actingAs($user)->get(route('tasks.trash'))->assertForbidden();
    }

    public function test_user_with_all_restore_scope_can_restore_deleted_task(): void
    {
        $user = User::factory()->create(['status' => 'active']);
        $this->grantPermission($user, 'tasks.restore', 'all');
        $anotherEmployee = User::factory()->create();
        $task = $this->createTask($anotherEmployee, $anotherEmployee);
        $task->delete();
        $response = $this->actingAs($user)->post(route('tasks.restore', $task->id));
        $response->assertRedirect(route('tasks.trash'));
        $this->assertDatabaseHas('tasks', [
            'id' => $task->id,
            'deleted_at' => null,
        ]);
        $this->assertDatabaseHas('task_activities', [
            'task_id' => $task->id,
            'user_id' => $user->id,
            'event_type' => 'restored',
        ]);
    }

    public function test_user_with_own_restore_scope_cannot_restore_another_employees_task(): void
    {
        $user = $this->createUserWithPermission('tasks.restore');
        $anotherEmployee = User::factory()->create();
        $task = $this->createTask($anotherEmployee, $anotherEmployee);
        $task->delete();
        $this->actingAs($user)->post(route('tasks.restore', $task->id))->assertForbidden();
        $this->assertSoftDeleted('tasks', ['id' => $task->id]);
    }

    public function test_user_without_restore_permission_cannot_restore_deleted_task(): void
    {
        $user = $this->createUserWithPermission('tasks.view_deleted');
        $task = $this->createTask($user, $user);
        $task->delete();
        $this->actingAs($user)->post(route('tasks.restore', $task->id))->assertForbidden();
        $this->assertSoftDeleted('tasks', ['id' => $task->id]);
    }

    public function test_user_cannot_restore_task_that_is_not_deleted(): void
    {
        $user = User::factory()->create(['status' => 'active']);
        $this->grantPermission($user, 'tasks.restore', 'all');
        $task = $this->createTask($user, $user);
        $this->actingAs($user)->post(route('tasks.restore', $task->id))->assertNotFound();
        $this->assertDatabaseHas('tasks', ['id' => $task->id, 'deleted_at' => null]);
    }

    public function test_task_with_activity_cannot_be_physically_deleted(): void
    {
        $user = User::factory()->create(['status' => 'active']);
        $task = $this->createTask($user, $user);
        $task->activities()->create([
            'event_type' => 'test_event',
        ]);
        try {
            $task->forceDelete();
            $this->fail('Задачу с историей активности нельзя физически удалить.');
        } catch (QueryException) {
            // Внешний ключ должен запретить физическое удаление задачи.
        }
        $this->assertDatabaseHas('tasks', [
            'id' => $task->id,
        ]);
        $this->assertDatabaseHas('task_activities', [
            'task_id' => $task->id,
            'event_type' => 'test_event',
        ]);
    }

    private function createUserWithPermission(string $permissionSlug): User
    {
        $user = User::factory()->create(['status' => 'active']);
        $this->grantPermission($user, $permissionSlug);

        return $user;
    }

    private function grantPermission(User $user, string $permissionSlug, string $scope = 'own'): void
    {
        $role = Role::query()->forceCreate([
            'name' => 'Tasks Deletion Test Role',
            'slug' => 'tasks-deletion-test-'.$user->id.'-'.str_replace('.', '-', $permissionSlug),
        ]);
        $permission = Permission::query()->firstOrCreate(
            ['slug' => $permissionSlug],
            [
                'name' => 'Tasks Deletion Test Permission',
                'group' => 'tasks',
            ]
        );
        $role->permissions()->attach($permission->id, ['scope' => $scope]);
        $user->roles()->attach($role->id);
    }

    private function createTask(User $creator, User $assignee): Task
    {
        return Task::query()->forceCreate([
            'created_by' => $creator->id,
            'assigned_to' => $assignee->id,
            'title' => 'Deletion test task',
            'status' => 'new',
            'priority' => 'normal',
        ]);
    }
}
