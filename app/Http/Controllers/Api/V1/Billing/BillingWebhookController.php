<?php

namespace App\Http\Controllers\Api\V1\Billing;

use App\Billing\BillingHubClient;
use App\Billing\BillingStatus;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * Subscription events from the billing hub, each for one business
 * (external_ref "{prefix}-{business id}"): invoice.issued, invoice.paid,
 * subscription.grace|suspended|active, payment_claim.*.
 * Signature: X-Billing-Signature = HMAC-SHA256("{X-Billing-Timestamp}.{raw body}", BILLING_APP_SECRET).
 */
class BillingWebhookController extends Controller
{
    public function __invoke(Request $request, BillingStatus $billing): JsonResponse
    {
        if (! BillingStatus::enabled()) {
            return response()->json(['message' => 'Billing hub integration is disabled.'], 404);
        }

        $timestamp = (string) $request->header('X-Billing-Timestamp');
        $signature = strtolower((string) $request->header('X-Billing-Signature'));
        $expected = BillingHubClient::sign($timestamp.'.'.$request->getContent());

        if (! ctype_digit($timestamp)
            || abs(now()->timestamp - (int) $timestamp) > config('billing_hub.signature_tolerance')
            || ! hash_equals($expected, $signature)) {
            return response()->json(['message' => 'Invalid signature.'], 401);
        }

        $subscription = $request->input('subscription');
        $business = is_array($subscription) ? BillingHubClient::businessFor($subscription['external_ref'] ?? null) : null;

        if ($business === null) {
            return response()->json(['message' => 'Unknown subscription.'], 403);
        }

        // Each event is applied once (the hub retries until it gets a 2xx).
        $eventId = (string) $request->input('id');
        if ($eventId !== '' && ! Cache::add("billing_hub:event:{$eventId}", true, now()->addDays(2))) {
            return response()->json(['message' => 'Already processed.']);
        }

        $billing->applyWebhook($business, $subscription);

        return response()->json(['message' => 'OK']);
    }
}
