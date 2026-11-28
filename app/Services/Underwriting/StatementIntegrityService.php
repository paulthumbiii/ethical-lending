<?php

declare(strict_types=1);

namespace App\Services\Underwriting;

use App\Models\AuditTrail;
use App\Models\Borrower;
use App\Models\MpesaStatementUpload;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class StatementIntegrityService
{
    /**
     * Evaluates statement integrity across identity matching, running-balance math,
     * cross-borrower duplicate receipt detection, and date coverage.
     *
     * @param array{
     *     header?: array{name?: string, phone?: string, start_date?: string, end_date?: string},
     *     transactions?: list<array{receipt: string, type: string, amount: string, balance: string, date?: string}>
     * } $parsedData
     * @return array{passed: bool, flags: list<string>, details: array<string, mixed>}
     */
    public function evaluate(MpesaStatementUpload $upload, array $parsedData): array
    {
        $flags = [];
        $details = [];
        $borrower = $upload->borrower;

        $header = $parsedData['header'] ?? [];
        $transactions = $parsedData['transactions'] ?? [];

        // 1. Borrower Identity Alignment (Name & Phone matching)
        if ($borrower !== null) {
            $phoneMatches = $this->matchPhone((string) $borrower->phone_number, (string) ($header['phone'] ?? ''));
            $nameMatches = $this->matchName((string) $borrower->full_name, (string) ($header['name'] ?? ''));

            if (! $phoneMatches) {
                $flags[] = 'STATEMENT_PHONE_MISMATCH';
                $details['phone_mismatch'] = [
                    'registered' => $borrower->phone_number,
                    'statement'  => $header['phone'] ?? 'Missing',
                ];
            }

            if (! $nameMatches) {
                $flags[] = 'STATEMENT_NAME_MISMATCH';
                $details['name_mismatch'] = [
                    'registered' => $borrower->full_name,
                    'statement'  => $header['name'] ?? 'Missing',
                ];
            }
        }

        // 2. Running-Balance Arithmetic Tampering Check
        $arithmeticTampered = false;
        $prevBalance = null;

        foreach ($transactions as $tx) {
            $currentBal = (string) ($tx['balance'] ?? '0.00');
            $amount = (string) ($tx['amount'] ?? '0.00');
            $type = strtoupper((string) ($tx['type'] ?? ''));

            if ($prevBalance !== null) {
                // If money was received, balance should increase; if paid, balance should decrease
                $expectedBal = in_array($type, ['INFLOW', 'DEPOSIT', 'RECEIVED'], true)
                    ? bcadd($prevBalance, $amount, 2)
                    : bcsub($prevBalance, $amount, 2);

                if (bccomp($expectedBal, $currentBal, 2) !== 0) {
                    $arithmeticTampered = true;
                    $details['arithmetic_tamper'] = [
                        'receipt'  => $tx['receipt'] ?? 'Unknown',
                        'expected' => $expectedBal,
                        'found'    => $currentBal,
                    ];
                    break;
                }
            }

            $prevBalance = $currentBal;
        }

        if ($arithmeticTampered) {
            $flags[] = 'STATEMENT_ARITHMETIC_TAMPERED';
        }

        // 3. Cross-Borrower Duplicate Receipt Check
        $receipts = array_filter(array_column($transactions, 'receipt'));
        if (! empty($receipts)) {
            // Check if any receipt was ever recorded in C2B payments by a different phone number
            $duplicateReceipts = DB::table('mpesa_c2b_callbacks')
                ->whereIn('trans_id', $receipts)
                ->where('msisdn', '!=', $borrower?->phone_number ?? '')
                ->pluck('trans_id')
                ->all();

            if (! empty($duplicateReceipts)) {
                $flags[] = 'CROSS_BORROWER_DUPLICATE_RECEIPT';
                $details['duplicate_receipts'] = array_values(array_unique($duplicateReceipts));
            }
        }

        // 4. Date Coverage Check (At least 90 days required)
        if (! empty($header['start_date']) && ! empty($header['end_date'])) {
            $start = CarbonImmutable::parse($header['start_date']);
            $end = CarbonImmutable::parse($header['end_date']);
            $days = (int) $start->diffInDays($end);

            if ($days < 85) { // 5-day grace threshold
                $flags[] = 'STATEMENT_INSUFFICIENT_COVERAGE';
                $details['coverage_days'] = $days;
            }
        }

        // Persist detected flags to MpesaStatementUpload
        $upload->update([
            'flags' => array_values(array_unique(array_merge($upload->flags ?? [], $flags))),
        ]);

        AuditTrail::create([
            'user_id'        => auth()->id(),
            'action'         => 'STATEMENT_INTEGRITY_EVALUATED',
            'auditable_type' => MpesaStatementUpload::class,
            'auditable_id'   => $upload->id,
            'old_values'     => null,
            'new_values'     => [
                'flags'   => $flags,
                'details' => $details,
            ],
            'ip_address'     => request()->ip() ?? '127.0.0.1',
            'user_agent'     => request()->userAgent() ?? 'System/CLI',
        ]);

        return [
            'passed'  => empty($flags),
            'flags'   => $flags,
            'details' => $details,
        ];
    }

    private function matchPhone(string $phone1, string $phone2): bool
    {
        $d1 = substr(preg_replace('/\D+/', '', $phone1) ?? '', -9);
        $d2 = substr(preg_replace('/\D+/', '', $phone2) ?? '', -9);

        return $d1 !== '' && $d1 === $d2;
    }

    private function matchName(string $name1, string $name2): bool
    {
        $parts1 = array_filter(explode(' ', strtolower(trim($name1))));
        $parts2 = array_filter(explode(' ', strtolower(trim($name2))));

        if (empty($parts1) || empty($parts2)) {
            return false;
        }

        // Must share at least one primary name (e.g. surname or first name)
        return ! empty(array_intersect($parts1, $parts2));
    }
}