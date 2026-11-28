<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Services\Communications\AfricasTalkingSmsService;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Log;
use Throwable;

final class StaffTwoFactorOtpNotification extends Notification
{
    use Queueable;

    public function __construct(public readonly string $otp)
    {
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        Log::channel('fintech')->info("2FA OTP generated for Staff #{$notifiable->id} ({$notifiable->email}): [{$this->otp}]");

        // Dispatch out-of-band SMS directly to the staff member's registered phone number
        if (! empty($notifiable->phone_number)) {
            try {
                $sms = app(AfricasTalkingSmsService::class);
                $message = sprintf(
                    '[%s] Your login verification code is %s. Valid for 10 minutes. Do not share this code.',
                    config('app.name'),
                    $this->otp
                );
                $sms->send((string) $notifiable->phone_number, $message);
            } catch (Throwable $e) {
                Log::channel('fintech')->warning("SMS 2FA dispatch failed for Staff #{$notifiable->id}: " . $e->getMessage());
            }
        }

        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(config('app.name') . ' - Two-Factor Authentication Code')
            ->greeting('Hello ' . $notifiable->name . ',')
            ->line('Your one-time login verification code for ' . config('app.name') . ' is:')
            ->line($this->otp)
            ->line('This code will expire in 10 minutes.')
            ->line('If you did not attempt to sign in, please contact security immediately.');
    }
}