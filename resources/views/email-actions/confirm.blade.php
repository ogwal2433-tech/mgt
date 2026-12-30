<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light">
    <title>Biiteek — Requisition decision</title>
    <style>
        body { margin:0; padding:32px 16px; background-color:#f4f6f7; font-family:'Plus Jakarta Sans','Inter','Segoe UI',Arial,sans-serif; color:#232b32; }
        .card { max-width:640px; margin:0 auto; background:#fff; border-radius:16px; overflow:hidden; box-shadow:0 1px 2px rgba(16,24,40,.05), 0 16px 40px -20px rgba(16,24,40,.18); }
        .head { background-color:#0b1014; padding:24px 32px; color:#fff; }
        .head .brand { font-size:17px; font-weight:800; letter-spacing:-0.02em; }
        .head .sub { font-size:10px; font-weight:600; letter-spacing:.14em; text-transform:uppercase; color:#86efac; margin-top:2px; }
        .body { padding:28px 32px 36px; }
        h1 { font-size:22px; letter-spacing:-0.02em; margin:0 0 6px; color:#141a1f; }
        .muted { font-size:13px; line-height:1.7; color:#5b6b76; margin:0 0 18px; }
        table.details { width:100%; border-collapse:collapse; background:#f7f8f8; border:1px solid #eef0f1; border-radius:12px; overflow:hidden; margin-bottom:22px; }
        table.details td { padding:10px 16px; font-size:13px; border-bottom:1px solid #eef0f1; }
        table.details td.k { font-size:11px; font-weight:700; letter-spacing:.08em; text-transform:uppercase; color:#8b98a1; width:42%; }
        table.details tr:last-child td { border-bottom:none; }
        .box { border:1px solid #eef0f1; border-radius:12px; padding:18px 20px; margin-bottom:16px; }
        .box h2 { font-size:15px; margin:0 0 4px; }
        .box p { font-size:12.5px; color:#5b6b76; line-height:1.65; margin:0 0 12px; }
        label { display:block; font-size:11px; font-weight:700; letter-spacing:.06em; text-transform:uppercase; color:#8b98a1; margin:10px 0 6px; }
        input[type=text], input[type=number], textarea { width:100%; box-sizing:border-box; padding:10px 12px; border:1px solid #d7dee3; border-radius:8px; font-size:14px; font-family:inherit; }
        button { display:inline-block; padding:12px 26px; font-size:14px; font-weight:700; border:none; border-radius:10px; cursor:pointer; margin-top:14px; }
        .btn-approve { background-color:#16a34a; color:#fff; }
        .btn-reject { background-color:#dc2626; color:#fff; }
        .errors { background:#fef2f2; border:1px solid #fecaca; color:#b91c1c; border-radius:10px; padding:12px 16px; font-size:13px; margin-bottom:18px; }
        .done { background:#f0fdf4; border:1px solid #bbf7d0; color:#166534; border-radius:12px; padding:18px 20px; font-size:14px; line-height:1.7; }
        .stale { background:#fffbeb; border:1px solid #fde68a; color:#92400e; border-radius:12px; padding:18px 20px; font-size:14px; line-height:1.7; }
        .foot { font-size:11.5px; color:#8b98a1; line-height:1.7; margin-top:20px; }
    </style>
</head>
<body>
<div class="card">
    <div class="head">
        <div class="brand">Biiteek Global</div>
        <div class="sub">Management System — Email approval</div>
    </div>
    <div class="body">
        @if($errors->any())
            <div class="errors">
                <strong>Please check:</strong>
                <ul style="margin:6px 0 0; padding-left:18px;">
                    @foreach($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        @if($doneMessage)
            <div class="done">{{ $doneMessage }}</div>
            <p class="foot">You can close this page. If you are staff, sign in to the system to see the full record.</p>
        @elseif($stale)
            <h1>This link no longer applies</h1>
            <div class="stale">
                Requisition <strong>{{ $requisition->requisition_number ?? '—' }}</strong> has already moved past your stage,
                or the decision was already taken. Nothing was changed by opening this link.
            </div>
            <p class="foot">If you still need to act, please sign in to the system and open the requisition.</p>
        @else
            <h1>{{ $stageLabel }} — decision needed</h1>
            <p class="muted">
                You are acting as <strong>{{ $actor->displayName() }}</strong>. Review the request below, then approve or reject.
                No sign-in is needed — this secure link is only for you. Your decision is recorded permanently, and the
                requester will be notified in the system and by email.
            </p>

            <table class="details">
                <tr><td class="k">Requisition</td><td><strong>{{ $requisition->requisition_number ?? '—' }}</strong> — {{ $requisition->title }}</td></tr>
                <tr><td class="k">Requested by</td><td>{{ $requisition->requesterEmployee?->full_name ?? $requisition->requester?->username ?? '—' }}</td></tr>
                <tr><td class="k">Amount requested</td><td>{{ $requisition->requested_amount }} {{ $requisition->currency }}</td></tr>
                @if($requisition->approved_amount)
                    <tr><td class="k">Approved amount so far</td><td>{{ $requisition->approved_amount }} {{ $requisition->currency }}</td></tr>
                @endif
                @if($requisition->category)
                    <tr><td class="k">Category</td><td>{{ $requisition->category->name }}</td></tr>
                @endif
                @if($requisition->destination)
                    <tr><td class="k">Destination</td><td>{{ $requisition->destination }}@if($requisition->trip_start) — {{ $requisition->trip_start->format('d M Y') }}@endif</td></tr>
                @endif
                @if($requisition->recipient_phone)
                    <tr><td class="k">Send money to phone</td><td>{{ $requisition->recipient_phone }}</td></tr>
                @endif
                @if($requisition->purpose)
                    <tr><td class="k">Purpose</td><td>{{ $requisition->purpose }}</td></tr>
                @endif
                @if($requisition->transport_note)
                    <tr><td class="k">Note</td><td>{{ $requisition->transport_note }}</td></tr>
                @endif
                <tr><td class="k">Your stage</td><td>{{ $stageLabel }}</td></tr>
            </table>

            <div class="box">
                <h2>Approve</h2>
                <p>Approving moves this requisition to the next stage (HR remit after the final approval). You may approve a lower amount if needed.</p>
                <form method="POST" action="{{ $approveUrl }}">
                    @csrf
                    <label for="approved_amount">Amount to approve</label>
                    <input type="number" id="approved_amount" name="approved_amount" step="0.01" min="0" value="{{ old('approved_amount', $requisition->approved_amount ?? $requisition->requested_amount) }}">
                    <label for="comments">Comments (optional)</label>
                    <textarea id="comments" name="comments" rows="2">{{ old('comments') }}</textarea>
                    <button type="submit" class="btn-approve">Approve requisition</button>
                </form>
            </div>

            <div class="box">
                <h2>Reject</h2>
                <p>A rejection reason is required — the requester will receive it and the requisition cannot proceed.</p>
                <form method="POST" action="{{ $rejectUrl }}">
                    @csrf
                    <label for="reason">Reason for rejection *</label>
                    <textarea id="reason" name="reason" rows="3" required>{{ old('reason') }}</textarea>
                    <button type="submit" class="btn-reject">Reject requisition</button>
                </form>
            </div>

            <p class="foot">
                Every decision is recorded permanently in the approval history for accountability.
                This secure link expires in 7 days and becomes useless once the requisition moves past your stage.
            </p>
        @endif
    </div>
</div>
</body>
</html>
