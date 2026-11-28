<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\MpesaB2cDisbursement;
use App\Models\MpesaC2bCallback;
use App\Services\Financial\Mpesa\MpesaWebhookService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

final class ReconcileMpesaTransactionsCommand extends Command
{
    protected $signature = 'mpesa:reconcile';

    protected $description = 'Reconciles unreconciled Paybill C2B callbacks and identifies stuck B2C disbursements';

    public function handle(MpesaWebhookService $webhookService): int
    {
        $this->info('Running M-Pesa transaction reconciliation audit...');

        // 1. Reconcile pending C2B callbacks
        $unreconciledC2b = MpesaC2bCallback::query()->where('is_reconciled', false)->get();
        $c2bReconciledCount = 0;
        $c2bSkippedCount = 0;

        foreach ($unreconciledC2b as $c2b) {
            try {
                $webhookService->processRepayment('C2B', $c2b->id);
                if ($c2b->fresh()->is_reconciled) {
                    $c2bReconciledCount++;
                } else {
                    $c2bSkippedCount++;
                }
            } catch (\Throwable $e) {
                $c2bSkippedCount++;
                Log::channel('fintech')->error("C2B Reconciliation Error [TransID: {$c2b->trans_id}]: " . $e->getMessage());
            }
        }

        // 2. Identify stuck B2C payouts older than 30 minutes
        $cutoff = CarbonImmutable::now()->subMinutes(30);
        $stuckB2c = MpesaB2cDisbursement::query()
            ->where('status', 'initiated')
            ->where('created_at', '<=', $cutoff)
            ->get();

        $this->table(
            ['Audit Check', 'Count', 'Status'],
            [
                ['Unreconciled C2B Processed', $c2bReconciledCount, 'Reconciled to Loan Accounts'],
                ['Unmatched C2B Payments', $c2bSkippedCount, $c2bSkippedCount > 0 ? 'Requires Investigation' : 'Clean'],
                ['Stuck B2C Disbursements (>30m)', $stuckB2c->count(), $stuckB2c->count() > 0 ? 'Action Required in Finance' : 'Clean'],
            ]
        );

        Log::channel('fintech')->info(sprintf(
            'M-Pesa Reconciliation Complete: Reconciled %d C2B, %d Unmatched, %d Stuck B2C',
            $c2bReconciledCount,
            $c2bSkippedCount,
            $stuckB2c->count()
        ));

        return self::SUCCESS;
    }
}