<?php

namespace App\Http\Controllers;

use App\Enums\RequisitionStatus;
use App\Models\AccountabilitySubmission;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeContract;
use App\Models\Payment;
use App\Models\PaymentReceipt;
use App\Models\Project;
use App\Models\Requisition;
use App\Models\SupportTicket;
use App\Models\Task;
use App\Support\Money;
use Illuminate\Http\Request;
use Inertia\Inertia;

class DashboardController extends Controller
{
    public function __construct(private readonly \App\Services\TaskEfficiencyService $efficiency) {}

    public function index(Request $request)
    {
        $user = $request->user();

        return Inertia::render('Dashboard', [
            'stats' => $this->statsFor($user),
            'recent' => $this->recentFor($user),
        ]);
    }

    private function statsFor($user): array
    {
        if ($user->isManagingDirector()) {
            return $this->mdStats();
        }
        if ($user->isHr()) {
            return $this->hrStats();
        }
        if ($user->isTechnicalLead() || $user->hasPermission(\App\Support\Permissions::DASHBOARD_TECHNICAL)) {
            return $this->technicalStats();
        }

        return $this->staffStats($user);
    }

    /**
     * Counts for several requisition statuses in ONE grouped query
     * (instead of one COUNT(*) per status). Missing statuses count as 0.
     *
     * @param  list<RequisitionStatus>  $statuses
     * @return array<string, int> status value => count
     */
    private function requisitionCountsByStatus(array $statuses): array
    {
        $values = array_map(fn (RequisitionStatus $s) => $s->value, $statuses);

        $rows = Requisition::query()
            ->whereIn('status', $values)
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $counts = [];
        foreach ($values as $value) {
            $counts[$value] = (int) ($rows[$value] ?? 0);
        }

        return $counts;
    }

    private function mdStats(): array
    {
        // One grouped query for all four status counts (was four COUNT(*)s).
        $statusCounts = $this->requisitionCountsByStatus([
            RequisitionStatus::PendingTechnicalLead,
            RequisitionStatus::PendingHrReview,
            RequisitionStatus::PendingMdApproval,
            RequisitionStatus::ApprovedAwaitingDisbursement,
        ]);

        // Conditional sums: both totals in one scan (was two SUM queries).
        $reqSums = Requisition::query()
            ->selectRaw(
                "COALESCE(SUM(CASE WHEN status <> ? THEN requested_amount ELSE 0 END), 0) as requested_total, "
                . 'COALESCE(SUM(CASE WHEN approved_amount IS NOT NULL THEN approved_amount ELSE 0 END), 0) as approved_total',
                [RequisitionStatus::Draft->value]
            )
            ->first();

        // Same for payments: all-time total + this month in one scan.
        $paymentSums = Payment::where('status', 'completed')
            ->selectRaw(
                'COALESCE(SUM(amount), 0) as total, '
                . 'COALESCE(SUM(CASE WHEN payment_date BETWEEN ? AND ? THEN amount ELSE 0 END), 0) as monthly',
                [now()->startOfMonth()->toDateString(), now()->endOfMonth()->toDateString()]
            )
            ->first();

        return [
            'active_employees' => Employee::active()->count(),
            'employees_by_department' => Department::withCount(['employees as total' => fn ($q) => $q->where('is_active', true)])
                ->get(['id', 'code', 'name', 'total']),
            'active_projects' => Project::whereIn('status', ['active', 'planning', 'on_hold'])->count(),
            'completed_tasks' => Task::where('status', 'completed')->count(),
            'overdue_tasks' => Task::overdue()->count(),
            'pending_technical_lead' => $statusCounts[RequisitionStatus::PendingTechnicalLead->value],
            'pending_hr' => $statusCounts[RequisitionStatus::PendingHrReview->value],
            'pending_md' => $statusCounts[RequisitionStatus::PendingMdApproval->value],
            'awaiting_disbursement' => $statusCounts[RequisitionStatus::ApprovedAwaitingDisbursement->value],
            'total_requested' => $reqSums->requested_total ?? '0.00',
            'total_approved' => $reqSums->approved_total ?? '0.00',
            'total_disbursed' => $paymentSums->total ?? '0.00',
            'outstanding_advances' => Requisition::where('accountability_required', true)
                ->whereNotIn('status', [RequisitionStatus::Closed, RequisitionStatus::Cancelled])
                ->selectRaw('COALESCE(SUM(amount_paid - amount_accounted), 0) as outstanding')
                ->value('outstanding'),
            'accountability_pending' => AccountabilitySubmission::where('status', 'pending')->count(),
            'contracts_expiring' => EmployeeContract::expiringSoon(90)->count(),
            'flagged_team_members' => $this->efficiency->flaggedCount(),
            'monthly_expenditure' => $paymentSums->monthly ?? '0.00',
            'currency' => \App\Support\Settings::get('finance.currency', 'UGX'),
        ];
    }

    private function hrStats(): array
    {
        // One grouped query for the three status counts (was three COUNT(*)s).
        $statusCounts = $this->requisitionCountsByStatus([
            RequisitionStatus::PendingHrReview,
            RequisitionStatus::ApprovedAwaitingDisbursement,
            RequisitionStatus::PartiallyDisbursed,
        ]);

        return [
            'active_employees' => Employee::active()->count(),
            'accounts_pending_activation' => \App\Models\User::where('is_active', false)->count(),
            'contracts_expiring' => EmployeeContract::expiringSoon(90)->count(),
            'contracts_active' => EmployeeContract::where('status', 'active')->count(),
            'pending_leave' => \App\Models\LeaveRequest::where('status', 'pending')->count(),
            'flagged_team_members' => $this->efficiency->flaggedCount(),
            'pending_hr_review' => $statusCounts[RequisitionStatus::PendingHrReview->value],
            'awaiting_disbursement' => $statusCounts[RequisitionStatus::ApprovedAwaitingDisbursement->value]
                + $statusCounts[RequisitionStatus::PartiallyDisbursed->value],
            'payments_made' => Payment::where('status', 'completed')->count(),
            'receipts_generated' => PaymentReceipt::count(),
            'accountability_outstanding' => AccountabilitySubmission::where('status', 'pending')->count(),
            'approved_expenses' => Requisition::whereNotNull('approved_amount')->sum('approved_amount'),
            'total_disbursed' => Payment::where('status', 'completed')->sum('amount'),
            'outstanding_advances' => Requisition::where('accountability_required', true)
                ->whereNotIn('status', [RequisitionStatus::Closed, RequisitionStatus::Cancelled])
                ->selectRaw('COALESCE(SUM(amount_paid - amount_accounted), 0) as outstanding')
                ->value('outstanding'),
            'currency' => \App\Support\Settings::get('finance.currency', 'UGX'),
        ];
    }

    private function technicalStats(): array
    {
        // One grouped query for all five status counts (was five COUNT(*)s).
        $statusCounts = $this->requisitionCountsByStatus([
            RequisitionStatus::PendingTechnicalLead,
            RequisitionStatus::PendingHrReview,
            RequisitionStatus::RejectedByTechnicalLead,
            RequisitionStatus::RejectedByHr,
            RequisitionStatus::RejectedByMd,
        ]);

        return [
            'technical_employees' => Employee::active()->whereHas('department', fn ($q) => $q->where('code', 'TECH'))->count(),
            'active_projects' => Project::whereIn('status', ['active', 'planning', 'on_hold'])->count(),
            'tasks_assigned' => Task::whereNotIn('status', ['completed', 'cancelled'])->count(),
            'completed_tasks' => Task::where('status', 'completed')->count(),
            'overdue_tasks' => Task::overdue()->count(),
            'flagged_team_members' => $this->efficiency->flaggedCount(),
            'pending_lead_action' => $statusCounts[RequisitionStatus::PendingTechnicalLead->value],
            'awaiting_hr' => $statusCounts[RequisitionStatus::PendingHrReview->value],
            'rejected' => $statusCounts[RequisitionStatus::RejectedByTechnicalLead->value]
                + $statusCounts[RequisitionStatus::RejectedByHr->value]
                + $statusCounts[RequisitionStatus::RejectedByMd->value],
            'external_forms' => \App\Models\ExternalRequisition::count(),
            'support_tickets' => SupportTicket::whereNotIn('status', ['closed', 'resolved'])->count(),
            'currency' => \App\Support\Settings::get('finance.currency', 'UGX'),
        ];
    }

    private function staffStats($user): array
    {
        // One grouped query over my requisitions instead of four COUNT(*)s
        // with LIKE patterns — statuses are a fixed enum, so the same
        // buckets are summed in PHP.
        $byStatus = Requisition::where('requester_user_id', $user->id)
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $myRequisitions = 0;
        $myPending = 0;
        $myApproved = 0;
        $myRejected = 0;
        foreach ($byStatus as $status => $total) {
            $status = (string) $status;
            $myRequisitions += (int) $total;
            if (str_starts_with($status, 'PENDING')) {
                $myPending += (int) $total;
            }
            if (str_contains($status, 'DISBURSED')) {
                $myApproved += (int) $total;
            }
            if (str_starts_with($status, 'REJECTED')) {
                $myRejected += (int) $total;
            }
        }

        return [
            'my_requisitions' => $myRequisitions,
            'my_pending' => $myPending,
            'my_approved' => $myApproved,
            'my_rejected' => $myRejected,
            'my_receipts' => PaymentReceipt::where('requester_user_id', $user->id)->count(),
            'my_tasks' => Task::where('assigned_to_employee_id', $user->employee_id)->whereNotIn('status', ['completed', 'cancelled'])->count(),
            'currency' => \App\Support\Settings::get('finance.currency', 'UGX'),
        ];
    }

    private function recentFor($user): array
    {
        $requisitions = Requisition::with(['requester:id,username', 'requesterEmployee:id,first_name,last_name,employee_code'])
            ->visibleTo($user)
            ->orderByDesc('id')
            ->limit(8)
            ->get()
            ->map(fn ($r) => [
                'id' => $r->id,
                'requisition_number' => $r->requisition_number,
                'title' => $r->title,
                'status' => $r->status->value,
                'status_label' => $r->status->label(),
                'requested_amount' => (string) $r->requested_amount,
                'currency' => $r->currency,
                'requester' => $r->requesterEmployee?->full_name ?? $r->requester?->username,
                'created_at' => $r->created_at->toIso8601String(),
            ]);

        $payments = Payment::with(['requisition:id,requisition_number', 'recordedBy:id,username'])
            ->where('status', 'completed')
            ->orderByDesc('id')
            ->limit(6)
            ->get()
            ->map(fn ($p) => [
                'id' => $p->id,
                'payment_number' => $p->payment_number,
                'requisition_number' => $p->requisition?->requisition_number,
                'amount' => (string) $p->amount,
                'currency' => $p->currency,
                'payment_date' => $p->payment_date->toDateString(),
                'payee_name' => $p->payee_name,
            ]);

        return [
            'requisitions' => $requisitions,
            'payments' => $payments,
        ];
    }
}
