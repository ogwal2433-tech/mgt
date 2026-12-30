<?php

namespace App\Services;

use App\Models\Task;
use Illuminate\Support\Collection;

/**
 * Automatic deadline-based efficiency flagging for team members.
 *
 * A person is flagged from their task deadlines alone — no manual marking:
 *   AT RISK  3+ open overdue tasks, OR any task 7+ days past deadline,
 *            OR under 50% on-time completion (4+ dated completions)
 *   WATCH    1+ open overdue tasks, OR under 75% on-time completion
 *            (4+ dated completions)
 * Everyone else is on track and is not returned. Top management
 * (MD, HR, Technical Lead) sees these flags on Projects & Technical pages.
 */
class TaskEfficiencyService
{
    /**
     * @return array<int, array<string, mixed>> flagged people, worst first
     */
    public function flags(): array
    {
        $today = now()->startOfDay();

        $tasks = Task::query()
            ->whereNotNull('assigned_to_employee_id')
            ->with('assignee:id,first_name,last_name,employee_code')
            ->get(['id', 'task_code', 'title', 'assigned_to_employee_id', 'due_date', 'status', 'completed_at']);

        $grouped = $tasks->groupBy('assigned_to_employee_id');

        $flags = [];

        foreach ($grouped as $employeeId => $employeeTasks) {
            $assignee = $employeeTasks->first()?->assignee;
            if (! $assignee) {
                continue;
            }

            $open = $employeeTasks->whereNotIn('status', ['completed', 'cancelled']);
            $completed = $employeeTasks->where('status', 'completed');

            $overdueOpen = $open->filter(
                fn (Task $t) => $t->due_date !== null && $t->due_date->startOfDay()->lt($today)
            );

            $mostOverdueDays = 0;
            foreach ($overdueOpen as $task) {
                $mostOverdueDays = max($mostOverdueDays, (int) $task->due_date->startOfDay()->diffInDays($today));
            }

            // On-time rate over completions that have both deadline and completion dates.
            $datedCompletions = $completed->filter(
                fn (Task $t) => $t->due_date !== null && $t->completed_at !== null
            );
            $onTime = $datedCompletions->filter(
                fn (Task $t) => $t->completed_at->startOfDay()->lte($t->due_date->startOfDay())
            )->count();
            $onTimeRate = $datedCompletions->count() > 0
                ? (int) round($onTime / $datedCompletions->count() * 100)
                : null;

            $reasons = [];
            if ($overdueOpen->count() > 0) {
                $reasons[] = $overdueOpen->count() . ' overdue task(s)';
            }
            if ($mostOverdueDays >= 7) {
                $reasons[] = "Most overdue: {$mostOverdueDays} day(s) past deadline";
            }
            if ($onTimeRate !== null && $datedCompletions->count() >= 4 && $onTimeRate < 75) {
                $reasons[] = "On-time completion {$onTimeRate}%";
            }

            $level = match (true) {
                $overdueOpen->count() >= 3,
                $mostOverdueDays >= 7,
                $onTimeRate !== null && $datedCompletions->count() >= 4 && $onTimeRate < 50 => 'at_risk',
                $overdueOpen->count() >= 1,
                $onTimeRate !== null && $datedCompletions->count() >= 4 && $onTimeRate < 75 => 'watch',
                default => null,
            };

            if ($level === null) {
                continue;
            }

            $flags[] = [
                'employee_id' => (int) $employeeId,
                'employee_code' => $assignee->employee_code,
                'name' => $assignee->full_name,
                'level' => $level,
                'level_label' => $level === 'at_risk' ? 'At risk' : 'Watch',
                'open_tasks' => $open->count(),
                'overdue_tasks' => $overdueOpen->count(),
                'most_overdue_days' => $mostOverdueDays,
                'completed_tasks' => $completed->count(),
                'on_time_rate' => $onTimeRate,
                'reasons' => $reasons,
                'overdue_task_titles' => $overdueOpen->take(5)->pluck('title')->values()->all(),
            ];
        }

        usort($flags, function (array $a, array $b) {
            $weight = fn (array $f) => $f['level'] === 'at_risk' ? 0 : 1;

            return [$weight($a), -$a['overdue_tasks'], -$a['most_overdue_days'], $a['on_time_rate'] ?? 100]
                <=> [$weight($b), -$b['overdue_tasks'], -$b['most_overdue_days'], $b['on_time_rate'] ?? 100];
        });

        return $flags;
    }

    public function flaggedCount(): int
    {
        return count($this->flags());
    }

    /**
     * Stamp each task with due_state/due_days for display:
     * overdue (days past deadline), due_soon (due within 3 days),
     * upcoming, completed, cancelled, or no_due_date.
     */
    public function enrichTasks(iterable $tasks): void
    {
        foreach ($tasks as $task) {
            if (! $task instanceof Task) {
                continue;
            }
            $info = $this->dueInfo($task);
            $task->setAttribute('due_state', $info['state']);
            $task->setAttribute('due_days', $info['days']);
        }
    }

    /** @return array{state: string, days: int|null} */
    public function dueInfo(Task $task): array
    {
        if ($task->status === 'completed') {
            return ['state' => 'completed', 'days' => null];
        }
        if ($task->status === 'cancelled') {
            return ['state' => 'cancelled', 'days' => null];
        }
        if ($task->due_date === null) {
            return ['state' => 'no_due_date', 'days' => null];
        }

        $today = now()->startOfDay();
        $due = $task->due_date->startOfDay();

        if ($due->lt($today)) {
            return ['state' => 'overdue', 'days' => (int) $due->diffInDays($today)];
        }
        if ($due->lte($today->copy()->addDays(3))) {
            return ['state' => 'due_soon', 'days' => (int) $today->diffInDays($due)];
        }

        return ['state' => 'upcoming', 'days' => (int) $today->diffInDays($due)];
    }
}
