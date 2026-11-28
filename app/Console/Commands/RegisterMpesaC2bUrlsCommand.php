<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Financial\Mpesa\DarajaClient;
use App\Services\Financial\Mpesa\DarajaSecurityService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;

final class RegisterMpesaC2bUrlsCommand extends Command
{
    protected $signature = 'mpesa:register-c2b-urls {--response-type=Completed : ResponseType sent to Safaricom (Completed or Cancelled)}';

    protected $description = 'Registers C2B Paybill validation and confirmation URLs with Safaricom Daraja';

    public function handle(DarajaClient $client, DarajaSecurityService $security): int
    {
        $this->info('Starting Safaricom C2B URL registration...');

        $shortcode = (string) config('mpesa.shortcode');
        $responseType = (string) $this->option('response-type');

        $validationUrl = $security->resolveCallbackUrl('/api/v1/mpesa/c2b-validation');
        $confirmationUrl = $security->resolveCallbackUrl('/api/v1/mpesa/c2b-confirmation');

        $this->table(
            ['Parameter', 'Configured Value'],
            [
                ['Environment', config('mpesa.env')],
                ['Shortcode', $shortcode],
                ['ResponseType', $responseType],
                ['Validation URL', $validationUrl],
                ['Confirmation URL', $confirmationUrl],
            ]
        );

        try {
            $token = $client->getAccessToken();
            $url = $client->getBaseUrl() . '/mpesa/c2b/v1/registerurl';

            $response = Http::withToken($token)
                ->timeout((int) config('mpesa.http_timeout_seconds', 15))
                ->post($url, [
                    'ShortCode'       => $shortcode,
                    'ResponseType'    => $responseType,
                    'ConfirmationURL' => $confirmationUrl,
                    'ValidationURL'   => $validationUrl,
                ]);

            if ($response->successful()) {
                $this->info('Safaricom C2B URLs registered successfully!');
                $this->line($response->body());
                return self::SUCCESS;
            }

            $this->error('Safaricom returned an error (HTTP ' . $response->status() . '):');
            $this->error($response->body());
            return self::FAILURE;
        } catch (\Throwable $e) {
            $this->error('URL registration failed: ' . $e->getMessage());
            return self::FAILURE;
        }
    }
}