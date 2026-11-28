<?php

declare(strict_types=1);

namespace App\Http\Controllers\Lender;

use App\Http\Controllers\Controller;
use App\Models\AuditTrail;
use App\Models\MpesaB2cDisbursement;
use App\Services\Financial\Mpesa\B2cDisbursementService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

final class StuckPayoutResolutionController extends Controller
{
    public function __construct(private readonly B2cDisbursementService $b2c)
    {
    }

    /**
     * Marks an initiated disbursement as failed when confirmed that money was not sent.
     * This releases the double-send guard and allows finance to retry.
     */
    public function markFailed(Request $request, MpesaB2cDisbursement $disbursement): RedirectResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);

        return DB::transaction(function () use ($disbursement, $validated): RedirectResponse {
            /** @var MpesaB2cDisbursement $locked */
            $locked = MpesaB2cDisbursement::query()
                ->where('id', $disbursement->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status !== 'initiated') {
                return back()->withErrors(['payout' => "Disbursement #{$locked->id} is already {$locked->status} and cannot be marked failed."]);
            }

            $locked->update([
                'status'               => 'failed',
                'response_description' => 'Marked failed by finance: ' . $validated['reason'],
            ]);

            AuditTrail::create([
                'user_id'        => auth()->id(),
                'action'         => 'PAYOUT_MARKED_FAILED',
                'auditable_type' => MpesaB2cDisbursement::class,
                'auditable_id'   => $locked->id,
                'old_values'     => ['status' => 'initiated'],
                'new_values'     => ['status' => 'failed', 'reason' => $validated['reason']],
                'ip_address'     => request()->ip() ?? '127.0.0.1',
                'user_agent'     => request()->userAgent() ?? 'System/CLI',
            ]);

            $loanNumber = $locked->loan?->loan_number ?? "Loan #{$locked->loan_id}";

            return back()->with('status', "Disbursement #{$locked->id} marked as failed. The double-send hold for {$loanNumber} has been released.");
        });
    }

    /**
     * Manually reconciles an initiated disbursement when the borrower received the funds
     * but the asynchronous Safaricom callback was lost or timed out.
     */
    public function reconcile(Request $request, MpesaB2cDisbursement $disbursement): RedirectResponse
    {
        $validated = $request->validate([
            'transaction_id' => ['required', 'string', 'min:6', 'max:30', 'regex:/^[A-Za-z0-9]+$/'],
            'reason'         => ['required', 'string', 'min:5', 'max:500'],
        ]);

        $transactionId = strtoupper(trim((string) $validated['transaction_id']));

        if ($disbursement->status !== 'initiated') {
            return back()->withErrors(['payout' => "Disbursement #{$disbursement->id} is already {$disbursement->status}."]);
        }

        try {
            $this->b2c->processCallback([
                'Result' => [
                    'ResultCode'               => 0,
                    'ResultDesc'               => 'Manually reconciled by finance: ' . $validated['reason'],
                    'OriginatorConversationID' => (string) $disbursement->originator_conversation_id,
                    'ConversationID'           => (string) ($disbursement->conversation_id ?? ''),
                    'TransactionID'            => $transactionId,
                ],
            ]);

            AuditTrail::create([
                'user_id'        => auth()->id(),
                'action'         => 'PAYOUT_MANUALLY_RECONCILED',
                'auditable_type' => MpesaB2cDisbursement::class,
                'auditable_id'   => $disbursement->id,
                'old_values'     => ['status' => 'initiated'],
                'new_values'     => [
                    'status'         => 'successful',
                    'transaction_id' => $transactionId,
                    'reason'         => $validated['reason'],
                ],
                'ip_address'     => request()->ip() ?? '127.0.0.1',
                'user_agent'     => request()->userAgent() ?? 'System/CLI',
            ]);
        } catch (Throwable $e) {
            return back()->withErrors(['payout' => 'Reconciliation failed: ' . $e->getMessage()]);
        }

        $loanNumber = $disbursement->loan?->loan_number ?? "Loan #{$disbursement->loan_id}";

        return back()->with('status', "Disbursement #{$disbursement->id} successfully reconciled with receipt {$transactionId}. {$loanNumber} is now marked Disbursed.");
    }
}