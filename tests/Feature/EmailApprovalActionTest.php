<?php

use App\Enums\RequisitionStatus;
use App\Mail\RequisitionApprovalMail;
use App\Models\EmailDelivery;
use App\Models\Notification;
use App\Models\Requisition;
use App\Services\RequisitionWorkflowService;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;

/**
 * Journey helper: staff submits a transport requisition, the Technical
 * Lead approves in the system, and the requisition now awaits HR review.
 *
 * @return array{0: \App\Models\User, 1: \App\Models\User, 2: \App\Models\User, 3: Requisition}
 */
function emailJourney(): array
{
    $staff = makeUser('technical_staff');
    $tl = makeUser('technical_lead');
    $hr = makeUser('hr');

    $req = makeRequisition($staff, [
        'requested_amount' => '80000.00',
        'destination' => 'Jinja — field site',
        'trip_start' => now()->addDays(2)->toDateString(),
        'recipient_phone' => '0772123456',
    ]);

    $service = app(RequisitionWorkflowService::class);
    $service->submit($req->fresh(), $staff);
    $service->approve($req->fresh(), $tl);

    return [$staff, $tl, $hr, $req->fresh()];
}

function signedConfirmUrl(Requisition $req, int $userId, string $stage): string
{
    return URL::temporarySignedRoute('requisition.email.confirm', now()->addDays(7), [
        'requisition' => $req->id,
        'user' => $userId,
        'stage' => $stage,
    ]);
}

function signedDecideUrl(Requisition $req, int $userId, string $stage, string $action): string
{
    return URL::temporarySignedRoute('requisition.email.decide', now()->addDays(7), [
        'requisition' => $req->id,
        'action' => $action,
        'user' => $userId,
        'stage' => $stage,
    ]);
}

it('lets HR approve from the email link without logging in and notifies the requester in-app and by email', function () {
    [$staff, $tl, $hr, $req] = emailJourney();
    expect($req->status)->toBe(RequisitionStatus::PendingHrReview);

    // Opening the email link (no login) only shows the confirmation page.
    $this->get(signedConfirmUrl($req, $hr->id, 'hr'))
        ->assertOk()
        ->assertSee($req->requisition_number)
        ->assertSee('0772123456')
        ->assertSee('Approve requisition');

    expect($req->fresh()->status)->toBe(RequisitionStatus::PendingHrReview);

    // Submitting the approve form on that page decides it — still no login.
    $this->post(signedDecideUrl($req, $hr->id, 'hr', 'approve'), [
        'approved_amount' => '80000.00',
        'comments' => 'Approved by HR via email.',
    ])->assertOk()->assertSee('has been approved');

    $fresh = $req->fresh();
    expect($fresh->status)->toBe(RequisitionStatus::PendingMdApproval);

    $approval = $fresh->approvals()->where('action', 'approved')->where('user_id', $hr->id)->first();
    expect($approval)->not->toBeNull()
        ->and($approval->comments)->toBe('Approved by HR via email.');

    // The requester heard about it in the system AND by email.
    expect(Notification::where('user_id', $staff->id)->where('type', 'requisition.approved')->exists())->toBeTrue()
        ->and(EmailDelivery::where('user_id', $staff->id)->where('to_email', $staff->email)->where('status', 'sent')->exists())->toBeTrue();
});

it('lets HR reject from the email link with a reason and notifies the requester', function () {
    [$staff, $tl, $hr, $req] = emailJourney();

    $this->post(signedDecideUrl($req, $hr->id, 'hr', 'reject'), [
        'reason' => 'Destination needs written client confirmation first.',
    ])->assertOk()->assertSee('has been rejected');

    $fresh = $req->fresh();
    expect($fresh->status)->toBe(RequisitionStatus::RejectedByHr);

    $approval = $fresh->approvals()->where('action', 'rejected')->first();
    expect($approval?->reason)->toBe('Destination needs written client confirmation first.')
        ->and($approval?->user_id)->toBe($hr->id);

    expect(Notification::where('user_id', $staff->id)->where('type', 'requisition.rejected')->exists())->toBeTrue()
        ->and(EmailDelivery::where('user_id', $staff->id)->where('to_email', $staff->email)->where('status', 'sent')->exists())->toBeTrue();
});

it('blocks tampered email links', function () {
    [$staff, $tl, $hr, $req] = emailJourney();
    $other = makeUser('technical_staff');

    //forge: swap the user id in HR's signed link for someone else's
    $tampered = str_replace("user={$hr->id}", "user={$other->id}", signedConfirmUrl($req, $hr->id, 'hr'));
    $this->get($tampered)->assertForbidden();

    $tamperedPost = str_replace("user={$hr->id}", "user={$other->id}", signedDecideUrl($req, $hr->id, 'hr', 'approve'));
    $this->post($tamperedPost, ['approved_amount' => '80000'])->assertForbidden();

    expect($req->fresh()->status)->toBe(RequisitionStatus::PendingHrReview);
});

it('shows a stale message when an old email link is opened after the decision was taken in the system', function () {
    [$staff, $tl, $hr, $req] = emailJourney();

    $url = signedConfirmUrl($req, $hr->id, 'hr');

    // HR decides in the system instead.
    app(RequisitionWorkflowService::class)->approve($req->fresh(), $hr);

    $this->get($url)
        ->assertOk()
        ->assertSee('no longer applies');

    expect($req->fresh()->status)->toBe(RequisitionStatus::PendingMdApproval);
});

it('emails the stage approver a signed approve/reject link', function () {
    Mail::fake();

    $staff = makeUser('technical_staff');
    $tl = makeUser('technical_lead');

    $req = makeRequisition($staff, ['requested_amount' => '5000.00']);
    app(RequisitionWorkflowService::class)->submit($req->fresh(), $staff);

    Mail::assertSent(RequisitionApprovalMail::class, function ($mail) use ($tl, $req) {
        return $mail->hasTo($tl->email)
            && str_contains($mail->confirmUrl, "/email-actions/requisitions/{$req->id}/confirm");
    });

    // In-system notification exists too, and the delivery was tracked.
    expect(Notification::where('user_id', $tl->id)->where('type', 'requisition.technical_lead')->exists())->toBeTrue()
        ->and(EmailDelivery::where('user_id', $tl->id)->where('status', 'sent')->exists())->toBeTrue();
});
