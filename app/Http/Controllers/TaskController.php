<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Task;
use App\Models\User;
use App\Services\TaskActivityService;
use App\Services\TaskVisibilityService;
use App\Services\TaskWorkflowService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class TaskController extends Controller
{
    public function __construct(private readonly TaskVisibilityService $visibility, private readonly TaskWorkflowService $workflow, private readonly TaskActivityService $activity)
    {
        //
    }

    public function index(Request $request): View
    {
        Gate::authorize('viewAny', Task::class);
        $validated = $request->validate([
            'filter' => ['sometimes', 'string', Rule::in(['my', 'created', 'participating', 'review', 'all'])],
        ]);
        $user = $request->user();
        $activeFilter = $validated['filter'] ?? 'all';
        $tasks = $this->visibility->queryForList($user, $activeFilter)->with(['creator', 'assignee'])->latest()->paginate(25)->withQueryString();

        return view('orvanta.tasks.index', compact('tasks', 'activeFilter'));
    }

    public function trash(Request $request): View
    {
        Gate::authorize('viewDeleted', Task::class);
        $tasks = $this->visibility->queryForDeleted($request->user(), 'tasks.view_deleted')->with(['creator', 'assignee'])->latest('deleted_at')->paginate(25);

        return view('orvanta.tasks.trash', compact('tasks'));
    }

    public function destroy(Request $request, Task $task): RedirectResponse
    {
        Gate::authorize('delete', $task);
        DB::transaction(function () use ($request, $task): void {
            $task->delete();
            $this->activity->record($task, $request->user(), 'deleted',
                ['status' => $task->status],
                ['deleted_at' => $task->deleted_at?->toISOString()]
            );
        });

        return redirect()->route('tasks.index')->with('success', __('Задача перемещена в корзину.'));
    }

    public function restore(Request $request, int $task): RedirectResponse
    {
        $deletedTask = Task::onlyTrashed()->findOrFail($task);
        Gate::authorize('restore', $deletedTask);
        DB::transaction(function () use ($request, $deletedTask): void {
            $deletedAt = $deletedTask->deleted_at?->toISOString();
            $deletedTask->restore();
            $this->activity->record($deletedTask, $request->user(), 'restored',
                ['deleted_at' => $deletedAt],
                ['deleted_at' => null]
            );
        });

        return redirect()->route('tasks.trash')->with('success', __('Задача успешно восстановлена.'));
    }

    public function create(Request $request): View
    {
        Gate::authorize('create', Task::class);
        $employees = $this->availableAssignees($request->user());

        return view('orvanta.tasks.create', compact('employees'));
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('create', Task::class);
        $validated = $request->validate($this->taskRules());
        $user = $request->user();
        $assignee = $this->resolveAssignee($user, (int) $validated['assigned_to']);
        DB::transaction(function () use ($validated, $user, $assignee): void {
            $task = new Task;
            $task->fill($this->taskAttributes($validated));
            $task->forceFill([
                'created_by' => $user->id,
                'assigned_to' => $assignee->id,
                'assigned_department_id' => $assignee->department_id,
                'status' => 'new',
            ]);
            $task->save();
            $this->activity->record($task, $user, 'created', null,
                [
                    'title' => $task->title,
                    'description' => $task->description,
                    'priority' => $task->priority,
                    'starts_at' => $task->starts_at?->toISOString(),
                    'due_at' => $task->due_at?->toISOString(),
                    'assigned_to' => $task->assigned_to,
                    'assigned_department_id' => $task->assigned_department_id,
                ]
            );
        });

        return redirect()->route('tasks.index')->with('success', __('Задача успешно создана.'));
    }

    public function edit(Task $task): View
    {
        Gate::authorize('update', $task);
        $employees = $this->availableAssignees(request()->user(), $task);

        return view('orvanta.tasks.edit', compact('task', 'employees'));
    }

    public function update(Request $request, Task $task): RedirectResponse
    {
        Gate::authorize('update', $task);
        $rules = $this->taskRules();
        unset($rules['assigned_to']);
        $rules['assigned_to'] = ['sometimes', 'required', 'integer', Rule::exists('users', 'id')->where('status', 'active')];
        $validated = $request->validate($rules);
        $user = $request->user();
        DB::transaction(function () use ($validated, $task, $user): void {
            $task = Task::query()->lockForUpdate()->findOrFail($task->id);
            $oldValues = [];
            $newValues = [];
            $attributes = $this->taskAttributes($validated);
            foreach ($attributes as $field => $value) {
                $oldValue = $task->getAttribute($field);
                if ($field === 'starts_at' || $field === 'due_at') {
                    $oldValue = $oldValue?->toISOString();
                    $newValue = $value !== null ? Carbon::parse($value)->toISOString() : null;
                } else {
                    $newValue = $value;
                }
                if ($oldValue !== $newValue) {
                    $oldValues[$field] = $oldValue;
                    $newValues[$field] = $newValue;
                }
            }
            $task->fill($attributes);
            if ($oldValues !== []) {
                $task->save();
                $this->activity->record($task, $user, 'updated', $oldValues, $newValues);
            }
            if (array_key_exists('assigned_to', $validated)) {
                $assigneeId = (int) $validated['assigned_to'];
                if ($assigneeId !== $task->assigned_to) {
                    $assignee = $this->resolveAssignee($user, $assigneeId);
                    $oldAssigneeValues = [
                        'assigned_to' => $task->assigned_to,
                        'assigned_department_id' => $task->assigned_department_id,
                    ];
                    $newAssigneeValues = [
                        'assigned_to' => $assignee->id,
                        'assigned_department_id' => $assignee->department_id,
                    ];
                    $task->forceFill($newAssigneeValues);
                    $task->save();
                    $changedOldValues = [];
                    $changedNewValues = [];
                    foreach ($newAssigneeValues as $field => $value) {
                        if ($oldAssigneeValues[$field] !== $value) {
                            $changedOldValues[$field] = $oldAssigneeValues[$field];
                            $changedNewValues[$field] = $value;
                        }
                    }
                    $this->activity->record($task, $user, 'assignee_changed', $changedOldValues, $changedNewValues);
                }
            }
        });

        return redirect()->route('tasks.index')->with('success', __('Задача успешно обновлена.'));
    }

    public function start(Task $task): RedirectResponse
    {
        $this->workflow->start($task, request()->user());

        return redirect()->route('tasks.index')->with('success', __('Работа над задачей начата.'));
    }

    public function submitForReview(Task $task): RedirectResponse
    {
        $this->workflow->submitForReview($task, request()->user());

        return redirect()->route('tasks.index')->with('success', __('Задача отправлена на проверку.'));
    }

    public function approve(Task $task): RedirectResponse
    {
        $this->workflow->approve($task, request()->user());

        return redirect()->route('tasks.index')->with('success', __('Задача успешно принята.'));
    }

    public function requestChanges(Request $request, Task $task): RedirectResponse
    {
        $validated = $request->validate(['reason' => ['required', 'string', 'max:2000']]);
        $this->workflow->requestChanges($task, $request->user(), $validated['reason']);

        return redirect()->route('tasks.index')->with('success', __('Задача возвращена на доработку.'));
    }

    private function taskRules(): array
    {
        return [
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:10000'],
            'priority' => ['required', 'string', Rule::in([
                'low', 'normal', 'high', 'urgent',
            ])],
            'starts_at' => ['nullable', 'date'],
            'due_at' => ['nullable', 'date', 'after_or_equal:starts_at'],
            'assigned_to' => [
                'required',
                'integer',
                Rule::exists('users', 'id')->where('status', 'active'),
            ],
        ];
    }

    private function taskAttributes(array $validated): array
    {
        return [
            'title' => $validated['title'],
            'description' => $validated['description'] ?? null,
            'priority' => $validated['priority'],
            'starts_at' => $validated['starts_at'] ?? null,
            'due_at' => $validated['due_at'] ?? null,
        ];
    }

    private function resolveAssignee(User $user, int $assigneeId): User
    {
        if ($assigneeId !== $user->id && ! $user->hasPermissionTo('tasks.assign')) {
            abort(403);
        }

        return User::query()->where('status', 'active')->findOrFail($assigneeId);
    }

    private function availableAssignees(User $user)
    {
        $query = User::query()->where('status', 'active')->orderBy('name');
        if (! $user->hasPermissionTo('tasks.assign')) {
            $query->whereKey($user->id);
        }

        return $query->get(['id', 'name', 'department_id']);
    }
}
