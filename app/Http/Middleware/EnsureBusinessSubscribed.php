<?php

namespace App\Http\Middleware;

use App\Billing\BillingStatus;
use App\Models\Business;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Locks a business out of the API once the billing hub says its
 * subscription has no access (trial over, unpaid). The clients react to the
 * 402 code `subscription_inactive` by opening the subscription page.
 * Platform users are never blocked; the auth and subscription routes sit
 * outside this middleware so a locked business can still sign in and pay.
 */
class EnsureBusinessSubscribed
{
    public function __construct(private readonly BillingStatus $billing)
    {
        //
    }

    public function handle(Request $request, Closure $next): Response
    {
        $businessId = $request->user()?->business_id;

        if ($businessId === null || ! BillingStatus::enabled()) {
            return $next($request);
        }

        $business = Business::find($businessId);

        if ($business !== null && ! $this->billing->hasAccess($business)) {
            return response()->json([
                'success' => false,
                'code' => 'subscription_inactive',
                'message' => __('Your subscription has ended. Please pay to continue using SLoan.'),
                'subscription' => $this->billing->summary($business),
            ], 402);
        }

        return $next($request);
    }
}
