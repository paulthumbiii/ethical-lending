<?php

declare(strict_types=1);

namespace App\Http\Controllers\Lender;

use App\Http\Controllers\Controller;
use App\Models\AuditTrail;
use App\Models\MpesaB2cDisbursement;
use App\Services\Financial\Mpesa\B2cDisbursementService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Throwable;

final class StuckPayoutResolutionController extends Controller
{
    public function __construct(private readonly B2cDisbursementService $b2c)
    {
    }

    /**
     * Marks a stuck disbursement as failed, releasing the loan's double-send lock
     * so finance officers can safely re-attempt payout.
     */
    public function markFailed(Request $request, MpesaB2cDisbursement $disbursement): RedirectResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);

        if ($disbursement->status !== 'initiated') {
            return back()->withErrors(['resolution' => 'Only initiated disbursements can be marked as failed.']);
        }

        $disbursement->update([
            'status'               => 'failed',
            'response_description' => 'Manually marked failed by finance: ' . $validated['reason'],
        ]);

        AuditTrail::create([
            'user_id'        => auth()->id(),
            'action'         => 'PAYOUT_MARKED_FAILED',
            'auditable_type' => MpesaB2cDisbursement::class,
            'auditable_id'   => $disbursement->id,
            'old_values'     => ['status' => 'initiated'],
            'new_values'     => ['status' => 'failed', 'reason' => $validated['reason']],
            'ip_address'     => request()->ip() ?? '127.0.0.1',
            'user_agent'     => request()->userAgent() ?? 'System/CLI',
        ]);

        return back()->with('status', "Disbursement #{$disbursement->id} marked as failed. The payout lock for Loan {$disbursement->loan?->loan_number} has been released.");
    }

    /**
     * Manually reconciles a stuck disbursement using the verified Safaricom M-Pesa receipt code.
     * Completes the full disbursement callback flow (ledger debit, GL posting, fee charges, schedule).
     */
    public function reconcile(Request $request, MpesaB2cDisbursement $disbursement): RedirectResponse
    {
        $validated = $request->validate([
            'transaction_id' => ['required', 'string', 'min:6', 'max:30', 'regex:/^[A-Za-z0-9]+$/'],
            'reason'         => ['required', 'string', 'min:5', 'max:500'],
        ]);

        if ($disbursement->status !== 'initiated') {
            return back()->withErrors(['resolution' => 'Only initiated disbursements can be reconciled.']);
        }

        $receipt = strtoupper($validated['transaction_id']);

        try {
            $this->b2c->processCallback([
                'Result' => [
                    'ResultCode'               => 0,
                    'ResultDesc'               => 'Manually reconciled: ' . $validated['reason'],
                    'OriginatorConversationID' => (string) $disbursement->originator_conversation_id,
                    'ConversationID'           => (string) ($disbursement->conversation_id ?? ''),
                    'TransactionID'            => $receipt,
                ],
            ]);
        } catch (Throwable $e) {
            return back()->withErrors(['resolution' => 'Reconciliation failed: ' . $e->getMessage()]);
        }

        AuditTrail::create([
            'user_id'        => auth()->id(),
            'action'         => 'PAYOUT_MANUALLY_RECONCILED',
            'auditable_type' => MpesaB2cDisbursement::class,
            'auditable_id'   => $disbursement->id,
            'old_values'     => ['status' => 'initiated'],
            'new_values'     => [
                'status'         => 'successful',
                'transaction_id' => $receipt,
                'reason'         => $validated['reason'],
            ],
            'ip_address'     => request()->ip() ?? '127.0.0.1',
            'user_agent'     => request()->userAgent() ?? 'System/CLI',
        ]);

        return back()->with('status', "Disbursement #{$disbursement->id} reconciled with M-Pesa Receipt {$receipt}. Loan {$disbursement->loan?->loan_number} is now marked Disbursed.");
    }
}