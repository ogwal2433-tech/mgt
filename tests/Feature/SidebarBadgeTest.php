<?php

use App\Models\DocumentSubmission;
use App\Models\ExternalRequisition;
use App\Models\Notification;
use App\Models\User;
use App\Support\Sequence;

function navBadge($response, string $href): ?int
{
    $navigation = $response->viewData('page')['props']['navigation'] ?? [];
    $item = collect($navigation)->firstWhere('href', $href);

    return isset($item['badge']) ? (int) $item['badge'] : null;
}

it('shows sidebar badge counts for pages with something waiting (HR view)', function () {
    $hr = makeUser('hr');
    $staff = makeUser('technical_staff');

    // Unread notification for HR.
    Notification::create([
        'user_id' => $hr->id,
        'type' => 'test.badge',
        'title' => 'Badge test',
        'message' => 'Something waiting',
        'channel' => 'in_app',
    ]);

    // External requisition awaiting an internal decision.
    ExternalRequisition::create([
        'requisition_number' => Sequence::next('external_requisition', 'EXT'),
        'date' => now()->toDateString(),
        'external_party_name' => 'Badge Test Ltd',
        'external_contact' => 'Jane',
        'prepared_by_user_id' => $hr->id,
        'purpose' => 'Badge test equipment',
        'currency' => 'UGX',
        'total_amount' => '1000.00',
        'status' => 'awaiting_hr',
    ]);

    // Document submission awaiting review (submitted by staff).
    DocumentSubmission::create([
        'reference_number' => 'DOC-BADGE-1',
        'user_id' => $staff->id,
        'employee_id' => $staff->employee_id,
        'title' => 'Badge test document',
        'status' => 'submitted',
    ]);

    $response = $this->actingAs($hr)->get('/dashboard')->assertOk();

    expect(navBadge($response, '/notifications'))->toBeGreaterThanOrEqual(1)
        ->and(navBadge($response, '/external-requisitions'))->toBeGreaterThanOrEqual(1)
        // HR holds docs.review, so the badge counts all submissions awaiting review.
        ->and(navBadge($response, '/documents-submissions'))->toBe(1);
});

it('shows the system admin inactive-accounts badge on Users & Permissions', function () {
    $admin = makeUser('system_admin');
    makeUser('technical_staff', ['is_active' => false]);

    $response = $this->actingAs($admin)->get('/dashboard')->assertOk();

    expect(navBadge($response, '/users'))->toBeGreaterThanOrEqual(1);
});

it('counts only own pending document submissions for a plain submitter', function () {
    $staff = makeUser('technical_staff');
    $other = makeUser('hr');

    DocumentSubmission::create([
        'reference_number' => 'DOC-BADGE-2',
        'user_id' => $staff->id,
        'employee_id' => $staff->employee_id,
        'title' => 'My document',
        'status' => 'submitted',
    ]);
    DocumentSubmission::create([
        'reference_number' => 'DOC-BADGE-3',
        'user_id' => $other->id,
        'employee_id' => $other->employee_id,
        'title' => 'Someone else document',
        'status' => 'submitted',
    ]);

    $response = $this->actingAs($staff)->get('/dashboard')->assertOk();

    // Plain staff (docs.submit only) see a badge for their own pending items.
    expect(navBadge($response, '/documents-submissions'))->toBe(1);

    expect(User::count())->toBeGreaterThan(0);
});
