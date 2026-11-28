<?php

declare(strict_types=1);

use App\Models\CollectionAction;
use App\Models\CollectionCase;
use App\Models\Loan;
use App\Models\OutboxEvent;
use App\Models\User;
use App\Notifications\StaffTwoFactorOtpNotification;
use App\Services\Communications\AfricasTalkingSmsService;
use App\Services\Financial\TransactionalOutboxService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    $this->withoutVite();
});

it('normalizes kenyan phone numbers to e164 with leading plus', function () {
    $sms = new AfricasTalkingSmsService();

    expect($sms->normalizePhone('0712345678'))->toBe('+254712345678')
        ->and($sms->normalizePhone('0112345678'))->toBe('+254112345678')
        ->and($sms->normalizePhone('254712345678'))->toBe('+254712345678')
        ->and($sms->normalizePhone('+254712345678'))->toBe('+254712345678')
        ->and($sms->normalizePhone('712345678'))->toBe('+254712345678');
});

it('sends an sms through africa talking api with correct headers and payload', function () {
    Http::fake([
        '*/version1/messaging*' => Http::response([
            'SMSMessageData' => [
                'Message'    => 'Sent to 1/1 Total Cost: KES 0.8000',
                'Recipients' => [
                    [
                        'number'    => '+254712345678',
                        'status'    => 'Success',
                        'cost'      => 'KES 0.8000',
                        'messageId' => 'ATXid_TEST_001',
                    ],
                ],
            ],
        ], 200),
    ]);

    $sms = new AfricasTalkingSmsService();
    $result = $sms->send('0712345678', 'Test reminder message');

    expect($result['success'])->toBeTrue()
        ->and($result['message_id'])->toBe('ATXid_TEST_001')
        ->and($result['cost'])->toBe('KES 0.8000');

    Http::assertSent(function ($request) {
        return str_contains($request->url(), 'version1/messaging')
            && $request['to'] === '+254712345678'
            && $request['message'] === 'Test reminder message';
    });
});

it('handles api errors gracefully without crashing', function () {
    Http::fake([
        '*/version1/messaging*' => Http::response(['errorMessage' => 'Gateway error'], 500),
    ]);

    $sms = new AfricasTalkingSmsService();
    $result = $sms->send('0712345678', 'Test error message');

    expect($result['success'])->toBeFalse()
        ->and($result['message_id'])->toBeNull();
});

it('publishes collection.sms_queued outbox events through africa talking', function () {
    Http::fake([
        '*/version1/messaging*' => Http::response([
            'SMSMessageData' => [
                'Recipients' => [
                    ['number' => '+254712345678', 'status' => 'Success', 'messageId' => 'ATX_COLL_1'],
                ],
            ],
        ], 200),
    ]);

    $outbox = app(TransactionalOutboxService::class)->recordEvent(
        aggregateType: CollectionAction::class,
        aggregateId: 99,
        eventName: 'collection.sms_queued',
        payload: [
            'action_id'     => 99,
            'phone_number'  => '254712345678',
            'message'       => 'Your payment is overdue.',
            'dispatched_at' => now()->toIso8601String(),
        ]
    );

    expect($outbox->is_published)->toBeFalse();

    $publishedCount = app(TransactionalOutboxService::class)->publishPendingEvents(10);

    expect($publishedCount)->toBe(1)
        ->and($outbox->fresh()->is_published)->toBeTrue();

    Http::assertSent(fn ($req) => $req['to'] === '+254712345678' && $req['message'] === 'Your payment is overdue.');
});

it('sends 2fa otp to staff mobile phone when notification fires', function () {
    Http::fake([
        '*/version1/messaging*' => Http::response([
            'SMSMessageData' => [
                'Recipients' => [
                    ['number' => '+254722000888', 'status' => 'Success', 'messageId' => 'ATX_OTP_1'],
                ],
            ],
        ], 200),
    ]);

    $staff = User::create([
        'name'         => 'Staff Admin',
        'email'        => 'staff.at@example.test',
        'password'     => bcrypt('secret'),
        'phone_number' => '254722000888',
        'is_active'    => true,
    ]);

    $staff->notify(new StaffTwoFactorOtpNotification('987654'));

    Http::assertSent(function ($request) {
        return $request['to'] === '+254722000888'
            && str_contains($request['message'], '987654');
    });
});