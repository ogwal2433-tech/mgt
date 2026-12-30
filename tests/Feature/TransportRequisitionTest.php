<?php

use App\Enums\RequisitionStatus;
use App\Models\EmailDelivery;
use App\Models\Notification;
use App\Models\Requisition;
use App\Models\RequisitionCategory;
use App\Models\RequisitionForward;
use App\Services\RequisitionWorkflowService;

function transportPayload(array $overrides = []): array
{
    $category = RequisitionCategory::where('code', 'TRANSPORT')->firstOrFail();

    return array_merge([
        'title' => 'Transport to Kampala',
        'category_id' => $category->id,
        'currency' => 'UGX',
        'requested_amount' => '50000',
        'priority' => 'normal',
        'destination' => 'Kampala — client site',
        'trip_start' => now()->addDay()->toDateString(),
        'transport_note' => 'Client site visit, meeting at 10:00',
        'recipient_phone' => '0772123456',
        'submit' => '1',
    ], $overrides);
}

it('lets staff request transport money with amount, destination, date, note and recipient — tracked on the record', function () {
    $staff = makeUser('technical_staff');
    $recipient = makeUser('hr');

    $this->actingAs($staff)->post('/requisitions', transportPayload([
        'submitted_to_user_id' => $recipient->id,
    ]))->assertRedirect();

    $req = Requisition::firstOrFail();

    // Everything the staff member entered is kept on the record.
    expect($req->category?->code)->toBe('TRANSPORT')
        ->and((string) $req->requested_amount)->toBe('50000.00')
        ->and($req->destination)->toBe('Kampala — client site')
        ->and($req->trip_start?->toDateString())->toBe(now()->addDay()->toDateString())
        ->and($req->transport_note)->toBe('Client site visit, meeting at 10:00')
        ->and($req->recipient_phone)->toBe('0772123456')
        ->and($req->submitted_to_user_id)->toBe($recipient->id)
        ->and($req->current_recipient_user_id)->toBe($recipient->id)
        ->and($req->status)->toBe(RequisitionStatus::PendingTechnicalLead);

    // One flat transport line for the full amount is recorded.
    expect($req->items)->toHaveCount(1)
        ->and($req->items[0]->description)->toContain('Kampala')
        ->and((string) $req->items[0]->total_cost)->toBe('50000.00');

    // The selected recipient was notified in the system AND by email.
    expect(Notification::where('user_id', $recipient->id)->where('type', 'requisition.submitted_to')->exists())->toBeTrue()
        ->and(EmailDelivery::where('user_id', $recipient->id)->where('to_email', $recipient->email)->where('status', 'sent')->exists())->toBeTrue()
        ->and(Notification::where('user_id', $recipient->id)->where('type', 'requisition.submitted_to')->first()?->message)->toContain('0772123456');
});

it('requires destination, travel date, phone number and a recipient for transport requests', function () {
    $staff = makeUser('technical_staff');
    makeUser('hr');

    $payload = transportPayload([
        'destination' => null,
        'trip_start' => null,
        'recipient_phone' => null,
        // no submitted_to_user_id at all
    ]);

    $this->actingAs($staff)->post('/requisitions', $payload)
        ->assertSessionHasErrors(['destination', 'trip_start', 'recipient_phone', 'submitted_to_user_id']);

    expect(Requisition::count())->toBe(0);
});

it('lets the recipient forward the requisition to another person with notifications and history', function () {
    $staff = makeUser('technical_staff');
    $recipient = makeUser('hr');
    $next = makeUser('managing_director');

    $this->actingAs($staff)->post('/requisitions', transportPayload([
        'submitted_to_user_id' => $recipient->id,
    ]))->assertRedirect();

    $req = Requisition::firstOrFail();
    $statusBefore = $req->status;

    $this->actingAs($recipient)->post("/requisitions/{$req->id}/forward", [
        'forward_to_user_id' => $next->id,
        'forward_note' => 'Please review — travel is tomorrow.',
    ])->assertRedirect();

    $fresh = $req->fresh();

    // Custody moved and is recorded; forwarding is not an approval.
    expect($fresh->current_recipient_user_id)->toBe($next->id)
        ->and($fresh->status)->toBe($statusBefore)
        ->and(RequisitionForward::count())->toBe(1);

    $forward = RequisitionForward::first();
    expect($forward->from_user_id)->toBe($recipient->id)
        ->and($forward->to_user_id)->toBe($next->id)
        ->and($forward->note)->toBe('Please review — travel is tomorrow.');

    // The new holder learned about it in the system and by email.
    expect(Notification::where('user_id', $next->id)->where('type', 'requisition.forwarded')->exists())->toBeTrue()
        ->and(EmailDelivery::where('user_id', $next->id)->where('to_email', $next->email)->where('status', 'sent')->exists())->toBeTrue();
});

it('does not let the requester or a bystander forward a requisition they do not hold', function () {
    $staff = makeUser('technical_staff');
    $recipient = makeUser('hr');
    $bystander = makeUser('technical_staff');

    $this->actingAs($staff)->post('/requisitions', transportPayload([
        'submitted_to_user_id' => $recipient->id,
    ]))->assertRedirect();

    $req = Requisition::firstOrFail();

    // Plain staff requester (not the holder, no approver permission): rejected.
    $this->actingAs($staff)->post("/requisitions/{$req->id}/forward", [
        'forward_to_user_id' => $bystander->id,
    ])->assertRedirect();

    // Random other staff member: also rejected.
    $this->actingAs($bystander)->post("/requisitions/{$req->id}/forward", [
        'forward_to_user_id' => $recipient->id,
    ])->assertRedirect();

    expect($req->fresh()->current_recipient_user_id)->toBe($recipient->id)
        ->and(RequisitionForward::count())->toBe(0);
});

it('rejects forwarding a requisition to yourself', function () {
    $staff = makeUser('technical_staff');
    $recipient = makeUser('hr');

    $this->actingAs($staff)->post('/requisitions', transportPayload([
        'submitted_to_user_id' => $recipient->id,
    ]))->assertRedirect();

    $req = Requisition::firstOrFail();

    $this->actingAs($recipient)->post("/requisitions/{$req->id}/forward", [
        'forward_to_user_id' => $recipient->id,
    ])->assertSessionHasErrors(['forward_to_user_id']);

    expect(RequisitionForward::count())->toBe(0);
});

it('notifies HR (finance) to remit the transport money to the phone number after final approval', function () {
    $staff = makeUser('technical_staff');
    $recipient = makeUser('hr');
    $finance = makeUser('hr_finance');
    $tl = makeUser('technical_lead');
    $md = makeUser('managing_director');

    $this->actingAs($staff)->post('/requisitions', transportPayload([
        'submitted_to_user_id' => $recipient->id,
    ]))->assertRedirect();

    $req = Requisition::firstOrFail();
    $service = app(RequisitionWorkflowService::class);

    $service->approve($req->fresh(), $tl);
    $service->approve($req->fresh(), $recipient); // HR review stage
    $service->approve($req->fresh(), $md, '50000.00');

    expect($req->fresh()->status)->toBe(RequisitionStatus::ApprovedAwaitingDisbursement);

    // HR Finance was told to remit the money — with the phone number to send it to.
    $notification = Notification::where('user_id', $finance->id)
        ->where('type', 'requisition.ready_to_remit')
        ->first();

    expect($notification)->not->toBeNull()
        ->and($notification->message)->toContain('0772123456')
        ->and($notification->message)->toContain('Kampala');

    expect(EmailDelivery::where('user_id', $finance->id)
        ->where('to_email', $finance->email)
        ->where('status', 'sent')
        ->exists())->toBeTrue();
});
