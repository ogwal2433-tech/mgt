<?php

use App\Enums\RequisitionStatus;
use App\Services\RequisitionWorkflowService;

it('records every approval decision permanently for accountability', function () {
    $staff = makeUser('technical_staff');
    $tl = makeUser('technical_lead');
    $hr = makeUser('hr');
    $md = makeUser('managing_director');

    $req = makeRequisition($staff, ['requested_amount' => '1000.00']);
    $service = app(RequisitionWorkflowService::class);

    // Full journey: submit → TL approves → HR returns for correction →
    // resubmit → TL approves → HR approves → MD approves a lower amount.
    $service->submit($req->fresh(), $staff);
    $service->approve($req->fresh(), $tl);
    $service->returnForCorrection($req->fresh(), $hr, 'Amount must be reconciled with the quote.');
    $service->submit($req->fresh(), $staff);
    $service->approve($req->fresh(), $tl);
    $service->approve($req->fresh(), $hr);
    $service->approve($req->fresh(), $md, '900.00');

    $approvals = $req->fresh()->approvals;

    // EVERY decision is in the permanent record, in order — nothing overwritten.
    expect($approvals)->toHaveCount(7)
        ->and($approvals->pluck('action')->all())->toBe([
            'submitted', 'approved', 'returned', 'submitted', 'approved', 'approved', 'approved',
        ])
        ->and($approvals->pluck('user_id')->all())->toBe([
            $staff->id, $tl->id, $hr->id, $staff->id, $tl->id, $hr->id, $md->id,
        ])
        ->and($approvals[2]->reason)->toBe('Amount must be reconciled with the quote.')
        ->and((string) $approvals[6]->decision_amount)->toBe('900.00')
        ->and($approvals[6]->new_status)->toBe(RequisitionStatus::ApprovedAwaitingDisbursement->value);

    foreach ($approvals as $approval) {
        expect($approval->stage)->not->toBeEmpty()
            ->and($approval->decided_at)->not->toBeNull()
            ->and($approval->previous_status)->not->toBeEmpty()
            ->and($approval->new_status)->not->toBeEmpty();
    }

    // The full history (not just the latest per stage) is shown on the record.
    $this->actingAs($staff)->get("/requisitions/{$req->id}")
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Requisitions/Show')
            ->has('requisition.approvals', 7)
            ->where('requisition.approvals.2.action', 'returned')
            ->where('requisition.approvals.6.action', 'approved')
        );
});

it('blocks changes to approval history records', function () {
    $staff = makeUser('technical_staff');
    $tl = makeUser('technical_lead');

    $req = makeRequisition($staff);
    $service = app(RequisitionWorkflowService::class);
    $service->submit($req->fresh(), $staff);
    $service->approve($req->fresh(), $tl);

    $approval = $req->fresh()->approvals()->first();
    $original = $approval->action;

    expect(fn () => $approval->update(['action' => 'approved', 'comments' => 'tampered']))
        ->toThrow(RuntimeException::class);

    expect(fn () => $approval->delete())
        ->toThrow(RuntimeException::class);

    expect($req->fresh()->approvals()->first()->action)->toBe($original)
        ->and($req->fresh()->approvals()->count())->toBe(2);
});
