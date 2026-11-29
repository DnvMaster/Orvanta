<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class TaskWorkflowService
{
    public function __construct(private readonly TaskVisibilityService $visibility, private readonly TaskActivityService $activities)
    {
        //
    }

    public function start(Task $task, User $actor): Task
    {
        return $this->transition(
            task: $task,
            actor: $actor,
            permission: 'tasks.update',
            actorField: 'assigned_to',
            expectedStatus: 'new',
            newStatus: 'in_progress',
            eventType: 'started',
        );
    }

    /**
     * Исполнитель отправляет задачу на проверку.
     */
    public function submitForReview(Task $task, User $actor): Task
    {
        return $this->transition(
            task: $task,
            actor: $actor,
            permission: 'tasks.update',
            actorField: 'assigned_to',
            expectedStatus: 'in_progress',
            newStatus: 'review',
            eventType: 'submitted_for_review',
        );
    }

    /**
     * Постановщик принимает выполненную задачу.
     */
    public function approve(Task $task, User $actor): Task
    {
        $reviewedAt = now();
        return $this->transition(
            task: $task,
            actor: $actor,
            permission: 'tasks.review',
            actorField: 'created_by',
            expectedStatus: 'review',
            newStatus: 'completed',
            eventType: 'approved',
            attributes: [
                'reviewed_by' => $actor->id,
                'reviewed_at' => $reviewedAt,
                'completed_at' => $reviewedAt,
            ],
            activityNewValues: [
                'reviewed_by' => $actor->id,
                'reviewed_at' => $reviewedAt->toISOString(),
                'completed_at' => $reviewedAt->toISOString(),
            ],
        );
    }

    public function requestChanges(Task $task, User $actor, string $reason): Task
    {
        $reason = trim($reason);
        abort_if($reason === '', 422, 'Необходимо указать причину возврата задачи.');
        return $this->transition(task: $task, actor: $actor, permission: 'tasks.review', actorField: 'created_by', expectedStatus: 'review', newStatus: 'in_progress', eventType: 'changes_requested', metadata: ['reason' => $reason]);
    }

    private function transition(Task $task, User $actor, string $permission, string $actorField, string $expectedStatus, string $newStatus, string $eventType, array $attributes = [], array $activityNewValues = [], ? array $metadata = null): Task
    {
        return DB::transaction(function () use ($task, $actor, $permission, $actorField, $expectedStatus, $newStatus, $eventType, $attributes, $activityNewValues, $metadata): Task {
            $lockedTask = Task::query()->lockForUpdate()->findOrFail($task->getKey());
            abort_unless($actor->isActive() && $actor->hasPermissionTo($permission), 403);
            abort_unless((int) $lockedTask->{$actorField} === (int) $actor->id, 403);
            abort_unless($this->visibility->canAccess($actor, $lockedTask, $permission), 403);
            abort_unless($lockedTask->status === $expectedStatus, 422, 'Недопустимый переход задачи из текущего статуса.',);
            $oldValues = ['status' => $lockedTask->status];
            $newValues = array_merge(['status' => $newStatus], $activityNewValues);
            $lockedTask->forceFill(array_merge($attributes, ['status' => $newStatus]));
            $lockedTask->save();
            $this->activities->record(task: $lockedTask, actor: $actor, eventType: $eventType, oldValues: $oldValues, newValues: $newValues, metadata: $metadata,);
            return $lockedTask->refresh();
        });
    }
}
