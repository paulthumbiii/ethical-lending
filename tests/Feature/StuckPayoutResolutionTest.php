<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\LoanStatus;
use App\Enums\RiskBand;
use App\Enums\UserRole;
use App\Models\AuditTrail;
use App\Models\Borrower;
use App\Models\ChartOfAccount;
use App\Models\Loan;
use App\Models\LoanApplication;
use App\Models\LoanLedgerEntry;
use App\Models\LoanProduct;
use App\Models\MpesaB2cDisbursement;
use App\Models\ProductInterestRule;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    $this->withoutVite();
    $this->seed(RolesSeeder::class);
    $this->travelTo(CarbonImmutable::parse('2026-10-26 12:00:00', 'Africa/Nairobi'));

    ChartOfAccount::firstOrCreate(['account_code' => '1010'], ['account_name' => 'M-Pesa Settlement Account', 'account_type' => 'ASSET', 'currency' => 'KES', 'is_active' => true]);
    ChartOfAccount::firstOrCreate(['account_code' => '1200'], ['account_name' => 'Loans Receivable', 'account_type' => 'ASSET', 'currency' => 'KES', 'is_active' => true]);
});

function spoUser(UserRole $role, string $phone): User
{
    Role::findOrCreate($role->value, 'web');

    $user = User::create([
        'name'         => 'Test ' . $role->value,
        'email'        => $role->value . '.' . $phone . '@ethical-lending.test',
        'password'     => bcrypt('Demo@12345'),
        'phone_number' => $phone,
        'is_active'    => true,
    ]);
    $user->assignRole($role->value);

    return $user;
}

function spoDisbursement(string $status = 'initiated'): MpesaB2cDisbursement
{
    static $i = 0;
    $i++;

    $borrower = Borrower::create([
        'full_name'      => 'Borrower Spo ' . $i,
        'id_number'      => '6000000' . $i,
        'phone_number'   => '25471199900' . $i,
        'credit_limit'   => '20000.00',
        'risk_band'      => RiskBand::B,
        'is_blacklisted' => false,
    ]);

    $product = LoanProduct::firstOrCreate(
        ['product_code' => 'SPO-30'],
        [
            'name'                        => 'Stuck Payout Product',
            'min_principal'               => '1000.00',
            'max_principal'               => '50000.00',
            'default_tenure_days'         => 30,
            'interest_calculation_method' => 'reducing_balance',
            'is_active'                   => true,
        ]
    );

    ProductInterestRule::firstOrCreate(
        ['loan_product_id' => $product->id],
        [
            'tier_name'             => 'Standard',
            'annual_rate'           => '18.00',
            'monthly_rate'          => '1.50',
            'compounding_frequency' => 'none',
        ]
    );

    $application = LoanApplication::create([
        'application_number'    => 'APP-SPO-' . $i,
        'borrower_id'           => $borrower->id,
        'loan_product_id'       => $product->id,
        'requested_principal'   => '10000.00',
        'requested_tenure_days' => 30,
        'status'                => 'approved',
    ]);

    $loan = Loan::create([
        'loan_number'          => 'LN-SPO-' . $i,
        'loan_application_id'  => $application->id,
        'borrower_id'          => $borrower->id,
        'loan_product_id'      => $product->id,
        'principal_disbursed'  => '10000.00',
        'annual_interest_rate' => '18.00',
        'tenure_days'          => 30,
        'status'               => LoanStatus::APPROVAL_HOLD,
        'disbursed_at'         => null,
        'due_date'             => null,
        'is_in_duplum_locked'  => false,
    ]);

    return MpesaB2cDisbursement::create([
        'loan_id'                    => $loan->id,
        'originator_conversation_id' => 'B2C-SPO-ORIG-' . $i,
        'conversation_id'            => 'B2C-SPO-CONV-' . $i,
        'recipient_phone'            => $borrower->phone_number,
        'amount'                     => '10000.00',
        'status'                     => $status,
        'response_code'              => '0',
        'response_description'       => 'Request accepted',
    ]);
}

it('displays the stuck payouts tab on the finance screen', function () {
    $finance = spoUser(UserRole::FinanceOfficer, '254700000501');
    $disb = spoDisbursement();

    $this->actingAs($finance)
        ->get(route('lender.finance.index', ['tab' => 'payouts']))
        ->assertOk()
        ->assertSee('Stuck payouts')
        ->assertSee('LN-SPO-1')
        ->assertSee('KES 10,000.00')
        ->assertSee('Reconcile')
        ->assertSee('Mark Failed');
});

it('lets a finance officer mark a stuck payout as failed to release the hold', function () {
    $finance = spoUser(UserRole::FinanceOfficer, '254700000502');
    $disb = spoDisbursement();

    $this->actingAs($finance)
        ->post(route('lender.finance.payouts.fail', $disb), [
            'reason' => 'Safaricom portal confirmed transaction timed out and aborted',
        ])
        ->assertRedirect()
        ->assertSessionHas('status');

    expect($disb->fresh()->status)->toBe('failed')
        ->and(AuditTrail::where('action', 'PAYOUT_MARKED_FAILED')->count())->toBe(1);

    // Double-send hold is released: loan status stays APPROVAL_HOLD, allowing retry
    expect($disb->loan->fresh()->status)->toBe(LoanStatus::APPROVAL_HOLD);
});

it('lets a finance officer manually reconcile a stuck payout with an M-Pesa receipt', function () {
    $finance = spoUser(UserRole::FinanceOfficer, '254700000503');
    $disb = spoDisbursement();

    $this->actingAs($finance)
        ->post(route('lender.finance.payouts.reconcile', $disb), [
            'transaction_id' => 'QHD7823HG1',
            'reason'         => 'Verified funds arrived in borrower M-Pesa account via Daraja portal statement',
        ])
        ->assertRedirect()
        ->assertSessionHas('status');

    $freshDisb = $disb->fresh();
    expect($freshDisb->status)->toBe('successful')
        ->and($freshDisb->transaction_id)->toBe('QHD7823HG1');

    // Loan is transitioned to DISBURSED and ledger is debited
    $loan = $disb->loan->fresh();
    expect($loan->status)->toBe(LoanStatus::DISBURSED)
        ->and($loan->disbursed_at)->not->toBeNull()
        ->and(LoanLedgerEntry::where('loan_id', $loan->id)->where('entry_type', 'disbursement')->count())->toBe(1);

    // Audit trail records manual reconciliation
    expect(AuditTrail::where('action', 'PAYOUT_MANUALLY_RECONCILED')->count())->toBe(1);
});

it('blocks staff who are not approvers from resolving stuck payouts', function () {
    $credit = spoUser(UserRole::CreditOfficer, '254700000504');
    $disb = spoDisbursement();

    $this->actingAs($credit)
        ->post(route('lender.finance.payouts.fail', $disb), ['reason' => 'Unauthorized attempt'])
        ->assertForbidden();

    $this->actingAs($credit)
        ->post(route('lender.finance.payouts.reconcile', $disb), ['transaction_id' => 'QHD9999999', 'reason' => 'Unauthorized attempt'])
        ->assertForbidden();

    expect($disb->fresh()->status)->toBe('initiated');
});

it('rejects resolving a disbursement that is not in initiated status', function () {
    $finance = spoUser(UserRole::FinanceOfficer, '254700000505');
    $disb = spoDisbursement('failed');

    $this->actingAs($finance)
        ->post(route('lender.finance.payouts.fail', $disb), ['reason' => 'Already failed attempt'])
        ->assertSessionHasErrors('resolution');

    $this->actingAs($finance)
        ->post(route('lender.finance.payouts.reconcile', $disb), ['transaction_id' => 'QHD1234567', 'reason' => 'Already failed attempt'])
        ->assertSessionHasErrors('resolution');
});

it('requires a written reason to mark as failed', function () {
    $finance = spoUser(UserRole::FinanceOfficer, '254700000506');
    $disb = spoDisbursement();

    $this->actingAs($finance)
        ->post(route('lender.finance.payouts.fail', $disb), ['reason' => ''])
        ->assertSessionHasErrors('reason');

    expect($disb->fresh()->status)->toBe('initiated');
});

it('requires a valid transaction receipt ID to reconcile', function () {
    $finance = spoUser(UserRole::FinanceOfficer, '254700000507');
    $disb = spoDisbursement();

    $this->actingAs($finance)
        ->post(route('lender.finance.payouts.reconcile', $disb), ['transaction_id' => '', 'reason' => 'Missing receipt'])
        ->assertSessionHasErrors('transaction_id');

    expect($disb->fresh()->status)->toBe('initiated');
});