<?php

namespace App\Http\Controllers;

use App\Enums\ApprovalStage;
use App\Enums\RequisitionStatus;
use App\Models\Requisition;
use App\Models\User;
use App\Services\RequisitionWorkflowService;
use App\Support\Money;
use App\Support\Permissions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;

/**
 * Approve / reject a requisition straight from email — no login.
 *
 * The email contains a signed link (valid 7 days, bound to this
 * requisition, this approver and this stage). Opening it only shows a
 * confirmation page; the decision is recorded only when the approver
 * submits the form there, through the same workflow service used in the
 * system — so the decision is validated and permanently tracked for
 * accountability, and the requester is notified in-app and by email.
 */
class EmailRequisitionActionController extends Controller
{
    public function __construct(private readonly RequisitionWorkflowService $workflow) {}

    public function confirm(Request $request, Requisition $requisition)
    {
        $actor = $this->actorFromRequest($request);
        $stage = ApprovalStage::tryFrom((string) $request->query('stage'));

        $requisition->loadMissing(['requesterEmployee', 'category']);

        if (! $this->canDecide($actor, $requisition, $stage)) {
            return view('email-actions.confirm', [
                'requisition' => $requisition,
                'actor' => $actor,
                'stageLabel' => $stage?->label() ?? 'Approval',
                'approveUrl' => null,
                'rejectUrl' => null,
                'stale' => true,
                'doneMessage' => null,
            ]);
        }

        $expiry = now()->addDays(7);

        return view('email-actions.confirm', [
            'requisition' => $requisition,
            'actor' => $actor,
            'stageLabel' => $stage->label(),
            'approveUrl' => URL::temporarySignedRoute('requisition.email.decide', $expiry, [
                'requisition' => $requisition->id,
                'action' => 'approve',
                'user' => $actor->id,
                'stage' => $stage->value,
            ]),
            'rejectUrl' => URL::temporarySignedRoute('requisition.email.decide', $expiry, [
                'requisition' => $requisition->id,
                'action' => 'reject',
                'user' => $actor->id,
                'stage' => $stage->value,
            ]),
            'stale' => false,
            'doneMessage' => null,
        ]);
    }

    public function decide(Request $request, Requisition $requisition, string $action)
    {
        abort_unless(in_array($action, ['approve', 'reject'], true), 404);

        $actor = $this->actorFromRequest($request);
        $stage = ApprovalStage::tryFrom((string) $request->query('stage'));

        // Re-validate at decision time: signed link integrity is enforced by
        // middleware; this checks the actor may still decide this stage now.
        abort_unless($this->canDecide($actor, $requisition, $stage), 403);

        if ($action === 'approve') {
            $data = $request->validate([
                'approved_amount' => ['nullable', 'numeric', 'min:0'],
                'comments' => ['nullable', 'string', 'max:2000'],
            ]);

            $this->workflow->approve(
                $requisition,
                $actor,
                ! empty($data['approved_amount']) ? Money::normalize($data['approved_amount']) : null,
                $data['comments'] ?? null
            );

            $message = "Thank you — requisition {$requisition->fresh()->requisition_number} has been approved by {$actor->displayName()}."
                . ' The decision is recorded permanently in the approval history, and the requester has been notified in the system and by email.';
        } else {
            $data = $request->validate([
                'reason' => ['required', 'string', 'max:2000'],
            ]);

            $this->workflow->reject($requisition, $actor, $data['reason']);

            $message = "Thank you — requisition {$requisition->fresh()->requisition_number} has been rejected by {$actor->displayName()}."
                . ' The reason is recorded permanently in the approval history, and the requester has been notified in the system and by email.';
        }

        return view('email-actions.confirm', [
            'requisition' => $requisition->fresh()->loadMissing(['requesterEmployee', 'category']),
            'actor' => $actor,
            'stageLabel' => $stage->label(),
            'approveUrl' => null,
            'rejectUrl' => null,
            'stale' => false,
            'doneMessage' => $message,
        ]);
    }

    private function actorFromRequest(Request $request): User
    {
        return User::with('roles.permissions')->findOrFail($request->query('user'));
    }

    private function expectedStage(Requisition $requisition): ?ApprovalStage
    {
        return match ($requisition->status) {
            RequisitionStatus::PendingTechnicalLead => ApprovalStage::TechnicalLead,
            RequisitionStatus::PendingHrReview => ApprovalStage::Hr,
            RequisitionStatus::PendingMdApproval => ApprovalStage::Md,
            default => null,
        };
    }

    private function canDecide(User $actor, Requisition $requisition, ?ApprovalStage $stage): bool
    {
        if ($stage === null || $stage !== $this->expectedStage($requisition)) {
            return false;
        }

        if (! $actor->is_active || (int) $requisition->requester_user_id === $actor->id) {
            return false;
        }

        $permission = match ($stage) {
            ApprovalStage::TechnicalLead => Permissions::REQUISITIONS_REVIEW_TECHNICAL,
            ApprovalStage::Hr => Permissions::REQUISITIONS_REVIEW_HR,
            ApprovalStage::Md => Permissions::REQUISITIONS_APPROVE_MD,
            default => null,
        };

        return $permission !== null && $actor->hasPermission($permission);
    }
}
