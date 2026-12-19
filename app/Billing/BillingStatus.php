<?php

namespace App\Billing;

use App\Models\Business;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * A business's subscription status as last reported by the billing hub.
 *
 * - The last known status is cached without expiry; it is re-fetched when
 *   older than billing_hub.refresh_minutes and replaced at once by webhooks.
 * - Fail-open: if the hub cannot be reached the last known status is kept,
 *   and when nothing is known yet access is allowed — a hub outage must
 *   never lock a paying business out.
 */
class BillingStatus
{
    public const CACHE_KEY = 'billing_hub:status';

    private const RETRY_KEY = 'billing_hub:retry_after';

    /** Why the last refresh() failed, for the console commands. */
    public ?string $lastError = null;

    public function __construct(private readonly BillingHubClient $client)
    {
        //
    }

    public static function enabled(): bool
    {
        return (bool) config('billing_hub.enabled') && filled(config('billing_hub.url'));
    }

    public static function cacheKey(int $businessId): string
    {
        return self::CACHE_KEY.':'.$businessId;
    }

    /**
     * @return array<string, mixed>|null null = never known (treated as allowed)
     */
    public function current(Business $business): ?array
    {
        $stored = Cache::get(self::cacheKey($business->id));
        $fresh = $stored && isset($stored['fetched_at'])
            && now()->timestamp - (int) $stored['fetched_at'] < config('billing_hub.refresh_minutes') * 60;

        return $fresh ? $stored['data'] : ($this->refresh($business) ?? $stored['data'] ?? null);
    }

    /**
     * The last known status without asking the hub (for lists of businesses).
     *
     * @return array<string, mixed>|null
     */
    public function cached(Business $business): ?array
    {
        return Cache::get(self::cacheKey($business->id))['data'] ?? null;
    }

    /**
     * Ask the hub now. Returns the new status, or null when the hub could not
     * be reached (cache untouched). $force skips the one-minute pause after a failure.
     *
     * @return array<string, mixed>|null
     */
    public function refresh(Business $business, bool $force = false): ?array
    {
        $this->lastError = null;
        $retryKey = self::RETRY_KEY.':'.$business->id;

        if (! $force && Cache::has($retryKey)) {
            $this->lastError = 'the last request failed less than a minute ago; try again shortly';

            return null;
        }

        try {
            $response = $this->client->status($business);
        } catch (Throwable $e) {
            $this->lastError = 'hub unreachable: '.$e->getMessage();
            Log::warning('Billing hub unreachable: '.$e->getMessage());
            Cache::put($retryKey, true, now()->addMinute());

            return null;
        }

        if (! $response->successful() || ! is_array($response->json('data'))) {
            $this->lastError = "HTTP {$response->status()}: ".($response->json('message') ?? mb_substr($response->body(), 0, 200));
            Log::warning('Billing hub status request failed', ['business' => $business->id, 'status' => $response->status()]);
            Cache::put($retryKey, true, now()->addMinute());

            return null;
        }

        Cache::forget($retryKey);

        return $this->store($business, $response->json('data'));
    }

    /**
     * A webhook pushed a new status: keep it, and fetch the full payload
     * (open invoices, payment instructions) on the next request.
     *
     * @param  array<string, mixed>  $subscription
     */
    public function applyWebhook(Business $business, array $subscription): void
    {
        Cache::forget(self::RETRY_KEY.':'.$business->id);
        $stored = Cache::get(self::cacheKey($business->id));

        Cache::forever(self::cacheKey($business->id), [
            'data' => array_merge($stored['data'] ?? [], $subscription),
            'fetched_at' => 0,
        ]);
    }

    public function hasAccess(Business $business): bool
    {
        if (! self::enabled()) {
            return true;
        }

        $status = $this->current($business);

        return $status === null || ($status['has_access'] ?? true) !== false;
    }

    /**
     * What the clients show (banner, subscription page). Null when billing
     * is disabled or nothing is known yet.
     *
     * @param  array<string, mixed>|null  $status  a status already at hand (skips the lookup)
     * @return array<string, mixed>|null
     */
    public function summary(Business $business, ?array $status = null): ?array
    {
        if (! self::enabled() || ! ($status ??= $this->current($business))) {
            return null;
        }

        return [
            'status' => $status['status'] ?? null,
            'has_access' => ($status['has_access'] ?? true) !== false,
            'suspension_reason' => $status['suspension_reason'] ?? null,
            'message' => $status['message'] ?? null,
            'trial_ends_at' => $status['trial_ends_at'] ?? null,
            'grace_ends_at' => $status['grace_ends_at'] ?? null,
            'current_period_end' => $status['current_period_end'] ?? null,
            'plan' => $status['plan']['name'] ?? null,
            'plan_code' => $status['plan']['code'] ?? null,
            'billing_cycle' => $status['billing_cycle'] ?? ($status['plan']['billing_cycle'] ?? null),
            'billing_cycle_label' => $status['billing_cycle_label'] ?? null,
            'is_lifetime' => (bool) ($status['is_lifetime'] ?? false),
            'outstanding' => $status['outstanding'] ?? null,
            'open_invoices' => array_values($status['open_invoices'] ?? []),
            'payment_instructions' => $status['payment_instructions'] ?? [],
        ];
    }

    /**
     * The plans on offer (the same for every business, cached for half an
     * hour). Empty when the hub is off or down.
     *
     * @return array<int, array<string, mixed>>
     */
    public function plans(): array
    {
        if (! self::enabled()) {
            return [];
        }

        $cached = Cache::get('billing_hub:plans');
        if (is_array($cached)) {
            return $cached;
        }

        try {
            $response = $this->client->plans();
        } catch (Throwable $e) {
            Log::warning('Billing hub plans unavailable: '.$e->getMessage());

            return [];
        }

        if (! $response->successful() || ! is_array($response->json('data'))) {
            return [];
        }

        Cache::put('billing_hub:plans', $plans = $response->json('data'), now()->addMinutes(30));

        return $plans;
    }

    /**
     * The hub's Lipa Namba and bank details, cached for an hour.
     *
     * @return array<string, mixed>
     */
    public function paymentInstructions(): array
    {
        if (! self::enabled()) {
            return [];
        }

        return Cache::remember('billing_hub:payment_instructions', now()->addHour(), function () {
            try {
                $response = $this->client->paymentInstructions();
            } catch (Throwable) {
                return [];
            }

            return $response->successful() ? (array) $response->json('data.instructions', []) : [];
        });
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function store(Business $business, array $data): array
    {
        Cache::forever(self::cacheKey($business->id), ['data' => $data, 'fetched_at' => now()->timestamp]);

        return $data;
    }
}
