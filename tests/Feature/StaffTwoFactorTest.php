<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Models\AuditTrail;
use App\Models\User;
use App\Notifications\StaffTwoFactorOtpNotification;
use Carbon\CarbonImmutable;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    $this->withoutVite();
    $this->seed(RolesSeeder::class);
    $this->travelTo(CarbonImmutable::parse('2026-10-26 12:00:00', 'Africa/Nairobi'));
});

function stfUser(UserRole $role, string $phone): User
{
    Role::findOrCreate($role->value, 'web');

    $user = User::create([
        'name'         => 'TwoFactor ' . $role->value,
        'email'        => 'twofactor.' . $phone . '@ethical-lending.test',
        'password'     => bcrypt('Demo@12345'),
        'phone_number' => $phone,
        'is_active'    => true,
    ]);
    $user->assignRole($role->value);

    return $user;
}

it('prompts high personnel for 2fa otp upon password verification', function () {
    Notification::fake();
    $admin = stfUser(UserRole::LenderAdmin, '254700000601');

    $response = $this->post(route('login.store'), [
        'login'    => $admin->email,
        'password' => 'Demo@12345',
    ]);

    $response->assertRedirect(route('login.two-factor'));
    expect(session('auth.2fa.user_id'))->toBe($admin->id);

    $fresh = $admin->fresh();
    expect($fresh->two_factor_code)->not->toBeNull()
        ->and($fresh->two_factor_expires_at)->not->toBeNull();

    $this->assertGuest();
    Notification::assertSentTo($admin, StaffTwoFactorOtpNotification::class);
});

it('completes login and creates audit record when correct 2fa code is entered', function () {
    $finance = stfUser(UserRole::FinanceOfficer, '254700000602');

    $this->post(route('login.store'), [
        'login'    => $finance->email,
        'password' => 'Demo@12345',
    ]);

    $otp = session('demo_otp');
    expect($otp)->not->toBeNull();

    $response = $this->post(route('login.two-factor.store'), [
        'code' => $otp,
    ]);

    $response->assertRedirect(route('lender.dashboard'));
    $this->assertAuthenticatedAs($finance);

    $fresh = $finance->fresh();
    expect($fresh->two_factor_code)->toBeNull()
        ->and($fresh->two_factor_expires_at)->toBeNull();

    expect(AuditTrail::where('action', 'STAFF_2FA_AUTHENTICATED')->where('user_id', $finance->id)->count())->toBe(1);
});

it('rejects an invalid 2fa code', function () {
    $admin = stfUser(UserRole::LenderAdmin, '254700000603');

    $this->post(route('login.store'), [
        'login'    => $admin->email,
        'password' => 'Demo@12345',
    ]);

    $response = $this->post(route('login.two-factor.store'), [
        'code' => '000000',
    ]);

    $response->assertSessionHasErrors('code');
    $this->assertGuest();
});

it('rejects an expired 2fa code', function () {
    $admin = stfUser(UserRole::LenderAdmin, '254700000604');

    $this->post(route('login.store'), [
        'login'    => $admin->email,
        'password' => 'Demo@12345',
    ]);

    $otp = session('demo_otp');

    // Travel 15 minutes into future (> 10 min TTL)
    $this->travelTo(CarbonImmutable::now()->addMinutes(15));

    $response = $this->post(route('login.two-factor.store'), [
        'code' => $otp,
    ]);

    $response->assertSessionHasErrors('code');
    $this->assertGuest();
});

it('allows resending a fresh 2fa code', function () {
    Notification::fake();
    $admin = stfUser(UserRole::LenderAdmin, '254700000605');

    $this->post(route('login.store'), [
        'login'    => $admin->email,
        'password' => 'Demo@12345',
    ]);

    $firstHash = $admin->fresh()->two_factor_code;

    $this->post(route('login.two-factor.resend'))
        ->assertRedirect()
        ->assertSessionHas('status');

    $secondHash = $admin->fresh()->two_factor_code;
    expect($secondHash)->not->toBe($firstHash);

    Notification::assertSentToTimes($admin, StaffTwoFactorOtpNotification::class, 2);
});

it('allows non-high-personnel staff to log in without 2fa challenge', function () {
    $credit = stfUser(UserRole::CreditOfficer, '254700000606');

    $response = $this->post(route('login.store'), [
        'login'    => $credit->email,
        'password' => 'Demo@12345',
    ]);

    $response->assertRedirect(route('lender.dashboard'));
    $this->assertAuthenticatedAs($credit);
});

it('allows borrowers to log in without 2fa challenge', function () {
    $borrower = stfUser(UserRole::Borrower, '254700000607');

    $response = $this->post(route('login.store'), [
        'login'    => $borrower->email,
        'password' => 'Demo@12345',
    ]);

    $response->assertRedirect(route('borrower.dashboard'));
    $this->assertAuthenticatedAs($borrower);
});