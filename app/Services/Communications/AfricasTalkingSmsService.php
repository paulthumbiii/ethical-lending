<?php

declare(strict_types=1);

namespace App\Services\Communications;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

final class AfricasTalkingSmsService
{
    private const SANDBOX_URL    = 'https://api.sandbox.africastalking.com/version1/messaging';
    private const PRODUCTION_URL = 'https://api.africastalking.com/version1/messaging';

    /**
     * Sends an outbound SMS to a mobile phone number via Africa's Talking API.
     *
     * @return array{success: bool, message_id: ?string, cost: ?string, raw: array<string, mixed>}
     */
    public function send(string $to, string $message, ?string $from = null): array
    {
        $username = (string) config('services.africastalking.username', 'sandbox');
        $apiKey = (string) config('services.africastalking.api_key', '');
        $senderId = $from ?? config('services.africastalking.from');
        $endpoint = config('services.africastalking.env') === 'production'
            ? self::PRODUCTION_URL
            : self::SANDBOX_URL;

        $normalizedPhone = $this->normalizePhone($to);

        $payload = [
            'username' => $username,
            'to'       => $normalizedPhone,
            'message'  => $message,
        ];

        if (! empty($senderId)) {
            $payload['from'] = (string) $senderId;
        }

        try {
            $response = Http::withHeaders([
                'apiKey'       => $apiKey,
                'Accept'       => 'application/json',
                'Content-Type' => 'application/x-www-form-urlencoded',
            ])->asForm()->post($endpoint, $payload);

            $data = $response->json() ?? [];

            if (! $response->successful()) {
                Log::channel('fintech')->error(sprintf(
                    'Africa\'s Talking SMS Dispatch Failed [HTTP %d to %s]: %s',
                    $response->status(),
                    $normalizedPhone,
                    $response->body()
                ));

                return [
                    'success'    => false,
                    'message_id' => null,
                    'cost'       => null,
                    'raw'        => $data,
                ];
            }

            $recipients = $data['SMSMessageData']['Recipients'] ?? [];
            $first = $recipients[0] ?? [];
            $status = strtoupper((string) ($first['status'] ?? ''));
            $isSuccess = in_array($status, ['SUCCESS', 'SENT'], true);

            Log::channel('fintech')->info(sprintf(
                'Africa\'s Talking SMS Sent to %s: [%s] MessageId: %s',
                $normalizedPhone,
                $status,
                $first['messageId'] ?? 'N/A'
            ));

            return [
                'success'    => $isSuccess,
                'message_id' => $first['messageId'] ?? null,
                'cost'       => $first['cost'] ?? null,
                'raw'        => $data,
            ];
        } catch (Throwable $e) {
            Log::channel('fintech')->error(sprintf(
                'Africa\'s Talking SMS Exception for %s: %s',
                $normalizedPhone,
                $e->getMessage()
            ));

            return [
                'success'    => false,
                'message_id' => null,
                'cost'       => null,
                'raw'        => ['error' => $e->getMessage()],
            ];
        }
    }

    /**
     * Normalizes Kenyan phone numbers to E.164 format (+2547... or +2541...).
     */
    public function normalizePhone(string $raw): string
    {
        $digits = preg_replace('/\D+/', '', $raw) ?? '';

        if (str_starts_with($digits, '254')) {
            return '+' . $digits;
        }

        if (str_starts_with($digits, '0') && strlen($digits) === 10) {
            return '+254' . substr($digits, 1);
        }

        if (strlen($digits) === 9) {
            return '+254' . $digits;
        }

        return '+' . $digits;
    }
}