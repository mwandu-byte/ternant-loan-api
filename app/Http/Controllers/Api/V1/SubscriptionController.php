<?php

namespace App\Http\Controllers\Api\V1;

use App\Billing\BillingHubClient;
use App\Billing\BillingStatus;
use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\Business;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * The business's subscription, which lives at the CareSmart billing hub.
 * Reachable even while the business is locked, so it can always pay.
 */
class SubscriptionController extends Controller
{
    public function __construct(
        private readonly BillingStatus $billing,
        private readonly BillingHubClient $client,
    ) {
        //
    }

    /**
     * Current subscription
     *
     * Status, plan, period end, open invoices, the plans on offer and the
     * Lipa Namba to pay to. `enabled` is false when billing is switched off
     * (everything is then free) and for platform users.
     */
    public function show(Request $request): JsonResponse
    {
        $business = $this->business($request);

        if ($business === null || ! BillingStatus::enabled()) {
            return ApiResponse::success(['enabled' => false, 'subscription' => null, 'plans' => [], 'payment_instructions' => []]);
        }

        if ($request->boolean('refresh')) {
            $this->billing->refresh($business, force: true);
        }

        $summary = $this->billing->summary($business);

        return ApiResponse::success([
            'enabled' => true,
            'subscription' => $summary,
            'plans' => $this->billing->plans(),
            'payment_instructions' => ($summary['payment_instructions'] ?? []) ?: $this->billing->paymentInstructions(),
        ]);
    }

    /**
     * Pay for a plan
     *
     * Choose a plan and billing period and report the M-PESA (Lipa Namba)
     * payment in one step. The hub issues the invoice and files the payment
     * claim; access unlocks when CareSmart confirms it.
     */
    public function checkout(Request $request): JsonResponse
    {
        $business = $this->business($request);
        abort_if($business === null || ! BillingStatus::enabled(), 404);

        $data = $request->validate([
            'plan' => ['required', 'string', 'max:50'],
            'billing_cycle' => ['required', 'string', 'max:20'],
            'transaction_ref' => ['required', 'string', 'max:100'],
            'payment_date' => ['required', 'date', 'before_or_equal:today'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        /** @var User $user */
        $user = $request->user();

        try {
            $response = $this->client->checkout($business, $data['plan'], $data['billing_cycle'], [
                'payment_method' => 'mobile_money',
                'transaction_ref' => $data['transaction_ref'],
                'paid_at' => $data['payment_date'],
                'notes' => $data['notes'] ?? null,
                'submitted_by' => $user->name ?: $user->email,
            ]);
        } catch (Throwable) {
            return ApiResponse::error('The billing service could not be reached. Please try again shortly.', 503);
        }

        if ($response->status() === 422) {
            $fields = ['payment.paid_at' => 'payment_date', 'payment.transaction_ref' => 'transaction_ref'];
            $errors = collect($response->json('errors', []))
                ->mapWithKeys(fn ($messages, $field) => [$fields[$field] ?? $field => (array) $messages])
                ->all();

            throw ValidationException::withMessages($errors ?: ['transaction_ref' => [(string) $response->json('message')]]);
        }

        if (! $response->successful()) {
            return $response->status() === 409
                ? ApiResponse::error('A payment for this invoice is already waiting for confirmation.', 409)
                : ApiResponse::error('The billing service could not be reached. Please try again shortly.', 503);
        }

        if (is_array($subscription = $response->json('data.subscription'))) {
            $this->billing->store($business, $subscription);
        }

        return ApiResponse::success([
            'subscription' => $this->billing->summary($business),
            'invoice' => $response->json('data.invoice'),
            'claim' => $response->json('data.claim'),
        ], 'Payment sent. Access unlocks as soon as CareSmart confirms it.', 201);
    }

    private function business(Request $request): ?Business
    {
        $businessId = $request->user()?->business_id;

        return $businessId === null ? null : Business::find($businessId);
    }
}
