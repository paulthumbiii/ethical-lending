<?php

declare(strict_types=1);

use App\Models\MpesaB2cDisbursement;
use App\Models\MpesaC2bCallback;
use App\Services\Financial\Mpesa\DarajaSecurityService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    $this->withoutVite();
});

it('resolves sandbox credential when certificate is not present', function () {
    $service = new DarajaSecurityService();
    config(['mpesa.env' => 'sandbox', 'mpesa.security_credential' => 'testcredential']);

    expect($service->resolveSecurityCredential())->toBe('testcredential');
});

it('resolves dynamic callback base url with clean pathing', function () {
    $service = new DarajaSecurityService();
    config(['mpesa.callback_base_url' => 'https://sandbox-bridge.ngrok-free.app/']);

    $url = $service->resolveCallbackUrl('/api/v1/mpesa/b2c-result');
    expect($url)->toBe('https://sandbox-bridge.ngrok-free.app/api/v1/mpesa/b2c-result');
});

it('registers c2b paybill urls with safaricom via artisan command', function () {
    Http::fake([
        '*/oauth/v1/generate*'       => Http::response(['access_token' => 'TOKEN_123', 'expires_in' => 3599], 200),
        '*/mpesa/c2b/v1/registerurl' => Http::response(['ResponseDescription' => 'Success'], 200),
    ]);

    $this->artisan('mpesa:register-c2b-urls --response-type=Completed')
        ->assertSuccessful()
        ->expectsOutputToContain('Safaricom C2B URLs registered successfully!');
});

it('identifies stuck b2c disbursements and unreconciled c2b payments via reconciliation command', function () {
    MpesaC2bCallback::create([
        'transaction_type'    => 'Pay Utility',
        'trans_id'            => 'TESTC2B123',
        'trans_time'          => CarbonImmutable::now()->format('YmdHis'),
        'trans_amount'        => '2500.00',
        'business_short_code' => '174379',
        'bill_ref_number'     => 'UNKNOWN-LOAN',
        'msisdn'              => '254711000999',
        'is_reconciled'       => false,
    ]);

    $this->artisan('mpesa:reconcile')
        ->assertSuccessful()
        ->expectsOutputToContain('M-Pesa transaction reconciliation audit');
});