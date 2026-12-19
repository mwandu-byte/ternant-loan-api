<?php

namespace App\Services\Sms;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Sends SMS through the Kilakona gateway (same API as DukaPlus). Never
 * throws: a refused or failed send comes back as status "error" so the
 * caller can refund the credits.
 */
class KilakonaClient
{
    /**
     * @param  string|array<int, string>  $recipients
     * @return array{status: string, data: mixed}
     */
    public function send(string|array $recipients, string $message, string $senderId): array
    {
        $url = (string) config('services.sms.api_url');

        if ($url === '') {
            return ['status' => 'error', 'data' => ['message' => 'SMS gateway is not configured (SMS_BASE_URL).']];
        }

        try {
            $response = Http::acceptJson()->timeout(20)->withHeaders([
                'api_key' => (string) config('services.sms.api_key'),
                'api_secret' => (string) config('services.sms.api_secret'),
            ])->post($url, [
                'senderId' => $senderId,
                'messageType' => 'text',
                'message' => $message,
                'contacts' => is_array($recipients) ? implode(',', $recipients) : $recipients,
            ]);

            $data = $response->json();

            if ($response->successful() && is_array($data) && ($data['success'] ?? false) === true) {
                return ['status' => 'success', 'data' => $data];
            }

            return ['status' => 'error', 'data' => $data ?? mb_substr($response->body(), 0, 500)];
        } catch (Throwable $e) {
            Log::warning('Kilakona SMS failed: '.$e->getMessage());

            return ['status' => 'error', 'data' => ['message' => $e->getMessage()]];
        }
    }

    public function defaultSenderId(): string
    {
        return (string) (config('services.sms.sender_id') ?: 'SLoan');
    }
}
