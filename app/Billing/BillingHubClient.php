<?php

namespace App\Billing;

use App\Models\Business;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Signed calls to the billing hub's /api/v1. Every request carries
 * X-App-Key, X-Timestamp and
 * X-Signature = HMAC-SHA256("{timestamp}.{METHOD}.{path}.{body}", secret),
 * where path is the URL path without the query string.
 *
 * Every business is its own subscriber (external_ref "{prefix}-{id}").
 */
class BillingHubClient
{
    public static function externalRef(Business $business): string
    {
        return config('billing_hub.tenant_prefix', 'sloan').'-'.$business->id;
    }

    /** The business an external_ref from the hub points to, or null when it is not one of ours. */
    public static function businessFor(?string $externalRef): ?Business
    {
        $prefix = config('billing_hub.tenant_prefix', 'sloan').'-';
        if (! is_string($externalRef) || ! str_starts_with($externalRef, $prefix)) {
            return null;
        }

        $id = substr($externalRef, strlen($prefix));

        return ctype_digit($id) ? Business::find((int) $id) : null;
    }

    public function status(Business $business): Response
    {
        return $this->send('GET', '/subscriptions/'.rawurlencode(self::externalRef($business)));
    }

    /**
     * @param  array<string, string|null>  $customer
     */
    public function register(Business $business, array $customer, ?string $startsAt = null): Response
    {
        // The plan is optional: the hub uses this system's only active plan when none is given.
        return $this->send('POST', '/subscribers', array_filter([
            'external_ref' => self::externalRef($business),
            'plan' => config('billing_hub.plan') ?: null,
            'starts_at' => $startsAt ?: null,
            'customer' => array_filter($customer, fn ($v) => $v !== null && $v !== ''),
        ], fn ($v) => $v !== null));
    }

    /**
     * Choose a plan + billing period and report its payment in one step: the
     * hub issues the invoice and files the payment claim for the admin to confirm.
     *
     * @param  array<string, mixed>  $payment
     */
    public function checkout(Business $business, string $plan, string $cycle, array $payment): Response
    {
        return $this->send('POST', '/subscriptions/'.rawurlencode(self::externalRef($business)).'/checkout', [
            'plan' => $plan,
            'billing_cycle' => $cycle,
            'payment' => $payment,
        ]);
    }

    /** Every active plan this system sells, with the price of each billing period. */
    public function plans(): Response
    {
        return $this->send('GET', '/plans');
    }

    /** The hub's Lipa Namba / bank details for paying subscriptions. */
    public function paymentInstructions(): Response
    {
        return $this->send('GET', '/payment-instructions');
    }

    /**
     * @param  array<string, mixed>|null  $body
     */
    public function send(string $method, string $endpoint, ?array $body = null): Response
    {
        $url = config('billing_hub.url').$endpoint;
        $raw = $body === null ? '' : json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $timestamp = (string) now()->timestamp;
        $path = (string) parse_url($url, PHP_URL_PATH);

        $request = $this->http()->withHeaders([
            'X-App-Key' => (string) config('billing_hub.key'),
            'X-Timestamp' => $timestamp,
            'X-Signature' => self::sign("{$timestamp}.{$method}.{$path}.{$raw}"),
        ]);

        if ($body !== null) {
            $request = $request->withBody($raw, 'application/json');
        }

        return $request->send($method, $url);
    }

    public static function sign(string $payload): string
    {
        return hash_hmac('sha256', $payload, (string) config('billing_hub.secret'));
    }

    private function http(): PendingRequest
    {
        return Http::acceptJson()->timeout(10)->connectTimeout(5);
    }
}
