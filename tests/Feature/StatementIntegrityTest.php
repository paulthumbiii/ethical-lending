<?php

declare(strict_types=1);

use App\Enums\StatementReviewStatus;
use App\Models\Borrower;
use App\Models\MpesaC2bCallback;
use App\Models\MpesaStatementUpload;
use App\Services\Underwriting\StatementIntegrityService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    $this->withoutVite();
});

function stmBorrower(): Borrower
{
    return Borrower::create([
        'full_name'      => 'Amina Wanjiku',
        'id_number'      => '28999888',
        'phone_number'   => '254712345678',
        'credit_limit'   => '15000.00',
        'risk_band'      => \App\Enums\RiskBand::B,
        'is_blacklisted' => false,
    ]);
}

function stmUpload(Borrower $borrower): MpesaStatementUpload
{
    return MpesaStatementUpload::create([
        'borrower_id'            => $borrower->id,
        'file_path'              => 'statements/test.pdf',
        'original_name'          => 'statement.pdf',
        'file_size'              => 1024,
        'file_sha256'            => str_repeat('a', 64),
        'parsing_status'         => 'parsed',
        'total_inflows_detected' => '10000.00',
        'review_status'          => StatementReviewStatus::AwaitingReview,
    ]);
}

it('passes clean statement when borrower name, phone and math align', function () {
    $borrower = stmBorrower();
    $upload = stmUpload($borrower);
    $service = new StatementIntegrityService();

    $data = [
        'header' => [
            'name'       => 'Amina Wanjiku',
            'phone'      => '0712345678',
            'start_date' => '2026-06-01',
            'end_date'   => '2026-09-30',
        ],
        'transactions' => [
            ['receipt' => 'QHD1', 'type' => 'INFLOW', 'amount' => '1000.00', 'balance' => '1000.00'],
            ['receipt' => 'QHD2', 'type' => 'OUTFLOW', 'amount' => '200.00', 'balance' => '800.00'],
        ],
    ];

    $result = $service->evaluate($upload, $data);

    expect($result['passed'])->toBeTrue()
        ->and($result['flags'])->toBeEmpty();
});

it('flags statement with borrower phone or name mismatch', function () {
    $borrower = stmBorrower();
    $upload = stmUpload($borrower);
    $service = new StatementIntegrityService();

    $data = [
        'header' => [
            'name'  => 'John Doe',
            'phone' => '0799999999',
        ],
        'transactions' => [],
    ];

    $result = $service->evaluate($upload, $data);

    expect($result['passed'])->toBeFalse()
        ->and($result['flags'])->toContain('STATEMENT_PHONE_MISMATCH')
        ->and($result['flags'])->toContain('STATEMENT_NAME_MISMATCH');
});

it('detects and flags arithmetic running-balance tampering in statement', function () {
    $borrower = stmBorrower();
    $upload = stmUpload($borrower);
    $service = new StatementIntegrityService();

    $data = [
        'header' => [
            'name'  => 'Amina Wanjiku',
            'phone' => '254712345678',
        ],
        'transactions' => [
            ['receipt' => 'QHD1', 'type' => 'INFLOW', 'amount' => '1000.00', 'balance' => '1000.00'],
            // Tampered balance: 1000 - 200 should be 800, but statement reports 5000
            ['receipt' => 'QHD2', 'type' => 'OUTFLOW', 'amount' => '200.00', 'balance' => '5000.00'],
        ],
    ];

    $result = $service->evaluate($upload, $data);

    expect($result['passed'])->toBeFalse()
        ->and($result['flags'])->toContain('STATEMENT_ARITHMETIC_TAMPERED');
});

it('flags cross-borrower duplicate receipts when identical transaction is shared', function () {
    $borrower = stmBorrower();
    $upload = stmUpload($borrower);
    $service = new StatementIntegrityService();

    MpesaC2bCallback::create([
        'transaction_type'    => 'Pay Utility',
        'trans_id'            => 'DUP_RECEIPT_888',
        'trans_time'          => CarbonImmutable::now()->format('YmdHis'),
        'trans_amount'        => '5000.00',
        'business_short_code' => '174379',
        'bill_ref_number'     => 'LN-OTHER-01',
        'msisdn'              => '254700000000',
        'is_reconciled'       => true,
    ]);

    $data = [
        'header' => [
            'name'  => 'Amina Wanjiku',
            'phone' => '254712345678',
        ],
        'transactions' => [
            ['receipt' => 'DUP_RECEIPT_888', 'type' => 'INFLOW', 'amount' => '5000.00', 'balance' => '5000.00'],
        ],
    ];

    $result = $service->evaluate($upload, $data);

    expect($result['passed'])->toBeFalse()
        ->and($result['flags'])->toContain('CROSS_BORROWER_DUPLICATE_RECEIPT');
});

it('flags statements with insufficient coverage duration', function () {
    $borrower = stmBorrower();
    $upload = stmUpload($borrower);
    $service = new StatementIntegrityService();

    $data = [
        'header' => [
            'name'       => 'Amina Wanjiku',
            'phone'      => '254712345678',
            'start_date' => '2026-09-01',
            'end_date'   => '2026-09-20', // Only 19 days
        ],
        'transactions' => [],
    ];

    $result = $service->evaluate($upload, $data);

    expect($result['passed'])->toBeFalse()
        ->and($result['flags'])->toContain('STATEMENT_INSUFFICIENT_COVERAGE');
});