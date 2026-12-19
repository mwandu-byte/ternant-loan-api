<?php

namespace App\Billing;

use App\Models\Business;
use App\Support\BusinessOwnerRole;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Registers a business as a subscriber at the billing hub (idempotent
 * there: an already registered business only gets its contact details
 * updated). Used by billing:register and self sign-up.
 */
class BillingRegistrar
{
    public function __construct(
        private readonly BillingHubClient $client,
        private readonly BillingStatus $billing,
    ) {
        //
    }

    public function register(Business $business, ?string $startsAt = null): Response
    {
        $owner = $business->users()->role(BusinessOwnerRole::NAME)->oldest('id')->first()
            ?? $business->users()->oldest('id')->first();

        $response = $this->client->register($business, [
            'name' => $business->name,
            'customer_type' => 'company',
            'phone' => $business->phone ?: $owner?->phone,
            'email' => $business->email ?: $owner?->email,
            'tin' => $business->registration_number,
            'address' => $business->address,
        ], $startsAt);

        if ($response->successful() && is_array($response->json('data'))) {
            $this->billing->store($business, $response->json('data'));
        }

        return $response;
    }

    /**
     * Never lets a hub problem break the caller (e.g. sign-up); billing:register can be run again later.
     */
    public function registerQuietly(Business $business): void
    {
        if (! BillingStatus::enabled()) {
            return;
        }

        try {
            $response = $this->register($business);
            if (! $response->successful()) {
                Log::warning('Billing hub registration failed', ['business' => $business->id, 'status' => $response->status()]);
            }
        } catch (Throwable $e) {
            Log::warning('Billing hub registration failed: '.$e->getMessage(), ['business' => $business->id]);
        }
    }
}
