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
use App\Models\LoanProduct;
use App\Models\MpesaB2cDisbursement;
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
        'full_name'      => 'Payout Borrower ' . $i,
        'id_number'      => '6000000' . $i,
        'phone_number'   => '25471199900' . $i,
        'credit_limit'   => '15000.00',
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
        'conversation_id'            => 'CONV-SPO-' . $i,
        'transaction_id'             => null,
        'recipient_phone'            => $borrower->phone_number,
        'amount'                     => '10000.00',
        'status'                     => $status,
        'response_code'              => '0',
        'response_description'       => 'Accept the service request successfully.',
        'disbursed_at'               => null,
    ]);
}

it('displays the stuck payouts tab to finance viewers', function () {
    $finance = spoUser(UserRole::FinanceOfficer, '254700000501');
    $disb = spoDisbursement('initiated');

    $this->actingAs($finance)
        ->get(route('lender.finance.index', ['tab' => 'payouts']))
        ->assertOk()
        ->assertSee('Stuck payouts')
        ->assertSee('B2C Payout Resolution Queue')
        ->assertSee($disb->loan->loan_number)
        ->assertSee('Mark Failed')
        ->assertSee('Reconcile');
});

it('blocks staff who are not approvers from calling resolution endpoints', function () {
    $credit = spoUser(UserRole::CreditOfficer, '254700000502');
    $disb = spoDisbursement('initiated');

    $this->actingAs($credit)
        ->post(route('lender.finance.payouts.fail', $disb), ['reason' => 'Unauthorized action'])
        ->assertForbidden();

    $this->actingAs($credit)
        ->post(route('lender.finance.payouts.reconcile', $disb), [
            'transaction_id' => 'QHD7823HG1',
            'reason'         => 'Unauthorized action',
        ])
        ->assertForbidden();

    expect($disb->fresh()->status)->toBe('initiated');
});

it('marks an initiated disbursement as failed and releases the loan hold', function () {
    $finance = spoUser(UserRole::FinanceOfficer, '254700000503');
    $disb = spoDisbursement('initiated');

    $this->actingAs($finance)
        ->post(route('lender.finance.payouts.fail', $disb), ['reason' => 'Confirmed timeout on Daraja gateway'])
        ->assertRedirect()
        ->assertSessionHas('status');

    expect($disb->fresh()->status)->toBe('failed')
        ->and($disb->fresh()->response_description)->toContain('Confirmed timeout on Daraja gateway')
        ->and($disb->loan->fresh()->status)->toBe(LoanStatus::APPROVAL_HOLD)
        ->and(AuditTrail::where('action', 'PAYOUT_MARKED_FAILED')->count())->toBe(1);
});

it('requires a written reason to mark a payout as failed', function () {
    $finance = spoUser(UserRole::FinanceOfficer, '254700000504');
    $disb = spoDisbursement('initiated');

    $this->actingAs($finance)
        ->post(route('lender.finance.payouts.fail', $disb), ['reason' => ''])
        ->assertSessionHasErrors('reason');

    expect($disb->fresh()->status)->toBe('initiated');
});

it('reconciles an initiated payout with an m-pesa receipt, transitioning loan to disbursed', function () {
    $admin = spoUser(UserRole::LenderAdmin, '254700000505');
    $disb = spoDisbursement('initiated');

    $this->actingAs($admin)
        ->post(route('lender.finance.payouts.reconcile', $disb), [
            'transaction_id' => 'QHD7823HG1',
            'reason'         => 'Verified on Safaricom Business Portal',
        ])
        ->assertRedirect()
        ->assertSessionHas('status');

    $freshDisb = $disb->fresh();
    expect($freshDisb->status)->toBe('successful')
        ->and($freshDisb->transaction_id)->toBe('QHD7823HG1');

    $freshLoan = $disb->loan->fresh();
    expect($freshLoan->status)->toBe(LoanStatus::DISBURSED)
        ->and($freshLoan->disbursed_at)->not->toBeNull()
        ->and($freshLoan->ledgerEntries()->count())->toBe(1)
        ->and(AuditTrail::where('action', 'PAYOUT_MANUALLY_RECONCILED')->count())->toBe(1);
});

it('rejects reconciling without a valid alphanumeric transaction receipt', function () {
    $finance = spoUser(UserRole::FinanceOfficer, '254700000506');
    $disb = spoDisbursement('initiated');

    $this->actingAs($finance)
        ->post(route('lender.finance.payouts.reconcile', $disb), [
            'transaction_id' => 'INVALID-RECEIPT!#',
            'reason'         => 'Testing regex validation',
        ])
        ->assertSessionHasErrors('transaction_id');

    expect($disb->fresh()->status)->toBe('initiated');
});

it('refuses to resolve an already finished disbursement', function () {
    $finance = spoUser(UserRole::FinanceOfficer, '254700000507');
    $disb = spoDisbursement('successful');

    $this->actingAs($finance)
        ->post(route('lender.finance.payouts.fail', $disb), ['reason' => 'Attempting to fail a successful payout'])
        ->assertSessionHasErrors('payout');

    expect($disb->fresh()->status)->toBe('successful');
});