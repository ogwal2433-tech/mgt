<?php

use App\Models\Task;
use App\Models\User;
use App\Services\TaskEfficiencyService;

function makeTaskFor(User $user, array $overrides = []): Task
{
    return Task::create(array_merge([
        'task_code' => 'TSK-' . strtoupper(substr(md5(uniqid((string) random_int(0, PHP_INT_MAX), true)), 0, 10)),
        'title' => 'Efficiency test task',
        'assigned_to_employee_id' => $user->employee_id,
        'due_date' => now()->addDays(5)->toDateString(),
        'status' => 'in_progress',
    ], $overrides));
}

function flagFor(array $flags, int $employeeId): ?array
{
    return collect($flags)->firstWhere('employee_id', $employeeId);
}

it('automatically flags inefficient people based on deadlines', function () {
    $atRisk = makeUser('technical_staff');
    $watch = makeUser('technical_staff');
    $onTrack = makeUser('technical_staff');
    $lateCompleter = makeUser('technical_staff');

    // At risk: 3 overdue open tasks, worst 9 days past deadline.
    makeTaskFor($atRisk, ['due_date' => now()->subDays(9)->toDateString()]);
    makeTaskFor($atRisk, ['due_date' => now()->subDays(3)->toDateString()]);
    makeTaskFor($atRisk, ['due_date' => now()->subDay()->toDateString()]);

    // Watch: a single task 2 days overdue.
    makeTaskFor($watch, ['due_date' => now()->subDays(2)->toDateString()]);
    makeTaskFor($watch, ['due_date' => now()->addDays(4)->toDateString()]);

    // On track: completed on time + one future open task — never flagged.
    makeTaskFor($onTrack, [
        'status' => 'completed',
        'due_date' => now()->subDays(2)->toDateString(),
        'completed_at' => now()->subDays(3),
    ]);
    makeTaskFor($onTrack, ['due_date' => now()->addDays(6)->toDateString()]);

    // At risk by completion record: 4 dated completions, all late (0% on-time).
    for ($i = 0; $i < 4; $i++) {
        makeTaskFor($lateCompleter, [
            'status' => 'completed',
            'due_date' => now()->subDays(10)->toDateString(),
            'completed_at' => now()->subDays(5),
        ]);
    }

    $flags = app(TaskEfficiencyService::class)->flags();
    $byEmployee = [];
    foreach ($flags as $flag) {
        $byEmployee[$flag['employee_id']] = $flag;
    }

    expect($byEmployee[$atRisk->employee_id]['level'])->toBe('at_risk')
        ->and($byEmployee[$atRisk->employee_id]['overdue_tasks'])->toBe(3)
        ->and($byEmployee[$atRisk->employee_id]['most_overdue_days'])->toBe(9)
        ->and($byEmployee[$watch->employee_id]['level'])->toBe('watch')
        ->and($byEmployee[$watch->employee_id]['overdue_tasks'])->toBe(1)
        ->and($byEmployee[$lateCompleter->employee_id]['level'])->toBe('at_risk')
        ->and($byEmployee[$lateCompleter->employee_id]['on_time_rate'])->toBe(0)
        ->and(array_key_exists($onTrack->employee_id, $byEmployee))->toBeFalse();

    // Worst first: at-risk people sort above watch.
    expect($flags[0]['level'])->toBe('at_risk');
});

it('shows flags and available tasks to MD and other top users on Projects, but not to regular staff', function () {
    $md = makeUser('managing_director');
    $staff = makeUser('technical_staff');
    $busy = makeUser('technical_staff');

    makeTaskFor($busy, ['title' => 'Overdue deliverable', 'due_date' => now()->subDays(4)->toDateString()]);
    makeTaskFor($busy, ['title' => 'Future deliverable', 'due_date' => now()->addDays(10)->toDateString()]);

    // MD: flags + the available (open) tasks are visible, tasks carry due states.
    $mdResponse = $this->actingAs($md)->get('/projects')->assertOk();
    $props = $mdResponse->viewData('page')['props'];
    $flaggedIds = collect($props['taskFlags'] ?? [])->pluck('employee_id')->all();

    expect($props['isTopUser'])->toBeTrue()
        ->and($flaggedIds)->toContain($busy->employee_id);

    $taskProps = collect($props['tasks'] ?? []);
    $overdueTask = $taskProps->firstWhere('title', 'Overdue deliverable');
    expect($overdueTask['due_state'])->toBe('overdue')
        ->and((int) $overdueTask['due_days'])->toBe(4);

    // Regular staff: no flags section data at all.
    $staffResponse = $this->actingAs($staff)->get('/projects')->assertOk();
    $staffProps = $staffResponse->viewData('page')['props'];

    expect($staffProps['isTopUser'])->toBeFalse()
        ->and($staffProps['taskFlags'])->toBeNull();
});

it('shows the flagged count on the MD dashboard', function () {
    $md = makeUser('managing_director');
    $busy = makeUser('technical_staff');

    makeTaskFor($busy, ['due_date' => now()->subDays(8)->toDateString()]); // 8 days overdue -> at risk

    $response = $this->actingAs($md)->get('/dashboard')->assertOk();
    $stats = $response->viewData('page')['props']['stats'];

    expect((int) $stats['flagged_team_members'])->toBe(1);
});
