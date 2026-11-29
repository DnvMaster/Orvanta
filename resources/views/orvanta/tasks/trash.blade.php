@extends('orvanta.layouts.app')
@section('content')
    <div class="container-fluid">
        <div class="d-flex justify-content-between align-items-center mb-4">
            <div>
                <h1 class="h3 mb-1">{{ __('Корзина задач') }}</h1>
                <p class="text-muted mb-0">{{ __('Удалённые задачи, доступные для просмотра и восстановления') }}</p>
            </div>
            <a href="{{ route('tasks.index') }}" class="btn btn-outline-secondary">
                <i class="bi bi-arrow-left me-1"></i>{{ __('Вернуться к задачам') }}
            </a>
        </div>
        <div class="card">
            <div class="card-body">
                @if ($tasks->isEmpty())
                    <div class="text-center text-muted py-5">
                        <i class="bi bi-trash fs-1 d-block mb-3"></i>
                        <p class="mb-0">{{ __('Корзина пуста') }}</p>
                    </div>
                @else
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0">
                            <thead>
                                <tr>
                                    <th>{{ __('Задача') }}</th>
                                    <th>{{ __('Постановщик') }}</th>
                                    <th>{{ __('Исполнитель') }}</th>
                                    <th>{{ __('Приоритет') }}</th>
                                    <th>{{ __('Статус') }}</th>
                                    <th>{{ __('Дата удаления') }}</th>
                                    <th>{{ __('Действия') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                            @foreach ($tasks as $task)
                                <tr>
                                    <td><span class="fw-semibold">{{ $task->title }}</span></td>
                                    <td>{{ $task->creator?->name ?? '—' }}</td>
                                    <td>{{ $task->assignee?->name ?? '—' }}</td>
                                    <td>
                                        @switch($task->priority)
                                            @case('low')
                                                {{ __('Низкий') }}
                                                @break
                                            @case('normal')
                                                {{ __('Обычный') }}
                                                @break
                                            @case('high')
                                                {{ __('Высокий') }}
                                                @break
                                            @case('urgent')
                                                {{ __('Срочный') }}
                                                @break
                                            @default
                                                —
                                        @endswitch
                                    </td>
                                    <td>
                                        @switch($task->status)
                                            @case('new')
                                                {{ __('Новая') }}
                                                @break
                                            @case('in_progress')
                                                {{ __('В работе') }}
                                                @break
                                            @case('review')
                                                {{ __('На проверке') }}
                                                @break
                                            @case('completed')
                                                {{ __('Завершена') }}
                                                @break
                                            @case('cancelled')
                                                {{ __('Отменена') }}
                                                @break
                                            @default
                                                —
                                        @endswitch
                                    </td>
                                    <td>{{ $task->deleted_at?->format('d.m.Y H:i') ?? '—' }}</td>
                                    <td>
                                        @can('restore', $task)
                                            <form action="{{ route('tasks.restore', $task->id) }}" method="POST" class="d-inline">
                                                @csrf
                                                <button type="submit" class="btn btn-sm btn-outline-success"><i class="bi bi-arrow-counterclockwise me-1"></i>{{ __('Восстановить') }}</button>
                                            </form>
                                        @endcan
                                    </td>
                                </tr>
                              @endforeach
                            </tbody>
                        </table>
                    </div>
                    <div class="mt-3">{{ $tasks->links() }}</div>
                @endif
            </div>
        </div>
    </div>
@endsection
