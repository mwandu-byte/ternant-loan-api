<?php

namespace Tests\Feature\Billing;

use App\Billing\BillingHubClient;
use App\Billing\BillingStatus;
use App\Models\Business;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class SubscriptionLockTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        config([
            'billing_hub.enabled' => true,
            'billing_hub.url' => 'https://hub.test/api/v1',
            'billing_hub.key' => 'key',
            'billing_hub.secret' => 'secret',
            'billing_hub.tenant_prefix' => 'sloan',
        ]);
    }

    private function businessUser(Business $business, array $permissions = ['customers.view', 'data.view-all']): string
    {
        foreach ($permissions as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'api']);
        }
        $role = Role::create(['name' => 'r-'.uniqid(), 'guard_name' => 'api']);
        $role->givePermissionTo($permissions);
        $user = User::factory()->create(['business_id' => $business->id]);
        $user->assignRole($role);

        return JWTAuth::fromUser($user);
    }

    private function fakeHub(bool $hasAccess): void
    {
        Http::fake([
            'hub.test/api/v1/subscriptions/*' => Http::response(['data' => [
                'status' => $hasAccess ? 'active' : 'suspended',
                'has_access' => $hasAccess,
                'plan' => ['name' => 'SLoan Standard', 'code' => 'standard'],
                'open_invoices' => $hasAccess ? [] : [['number' => 'INV-1', 'balance' => 30000]],
                'payment_instructions' => ['lipa_namba' => '35123456', 'lipa_namba_name' => 'CARESMART'],
            ]]),
            'hub.test/api/v1/plans' => Http::response(['data' => [['code' => 'standard', 'name' => 'SLoan Standard']]]),
        ]);
    }

    public function test_a_business_without_access_gets_402_with_the_subscription(): void
    {
        $this->fakeHub(false);
        $business = Business::factory()->create();

        $this->withToken($this->businessUser($business))->getJson('/api/v1/customers')
            ->assertStatus(402)
            ->assertJsonPath('code', 'subscription_inactive')
            ->assertJsonPath('subscription.has_access', false)
            ->assertJsonPath('subscription.open_invoices.0.number', 'INV-1');
    }

    public function test_the_subscription_page_and_me_stay_open_while_locked(): void
    {
        $this->fakeHub(false);
        $business = Business::factory()->create();
        $token = $this->businessUser($business);

        $this->withToken($token)->getJson('/api/v1/subscription')
            ->assertOk()
            ->assertJsonPath('data.enabled', true)
            ->assertJsonPath('data.subscription.status', 'suspended')
            ->assertJsonPath('data.plans.0.code', 'standard')
            ->assertJsonPath('data.payment_instructions.lipa_namba', '35123456');

        $this->withToken($token)->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('data.subscription.has_access', false);
    }

    public function test_an_active_business_is_not_blocked(): void
    {
        $this->fakeHub(true);
        $business = Business::factory()->create();

        $this->withToken($this->businessUser($business))->getJson('/api/v1/customers')->assertOk();
    }

    public function test_platform_users_are_never_blocked(): void
    {
        $this->fakeHub(false);
        Permission::firstOrCreate(['name' => 'customers.view', 'guard_name' => 'api']);
        Permission::firstOrCreate(['name' => 'data.view-all', 'guard_name' => 'api']);
        $role = Role::create(['name' => 'p-'.uniqid(), 'guard_name' => 'api']);
        $role->givePermissionTo(['customers.view', 'data.view-all']);
        $user = User::factory()->create(['business_id' => null]);
        $user->assignRole($role);

        $this->withToken(JWTAuth::fromUser($user))->getJson('/api/v1/customers')->assertOk();
        Http::assertNothingSent();
    }

    public function test_a_hub_outage_never_locks_a_business_out(): void
    {
        Http::fake(['hub.test/*' => Http::response('down', 500)]);
        $business = Business::factory()->create();

        $this->withToken($this->businessUser($business))->getJson('/api/v1/customers')->assertOk();
    }

    public function test_billing_disabled_means_no_lock_and_no_hub_calls(): void
    {
        config(['billing_hub.enabled' => false]);
        Http::fake();
        $business = Business::factory()->create();

        $this->withToken($this->businessUser($business))->getJson('/api/v1/customers')->assertOk();
        Http::assertNothingSent();
    }

    public function test_checkout_sends_a_signed_lipa_namba_payment_to_the_hub(): void
    {
        Http::fake([
            'hub.test/api/v1/subscriptions/*/checkout' => Http::response(['data' => [
                'subscription' => ['status' => 'suspended', 'has_access' => false],
                'invoice' => ['number' => 'INV-2'],
                'claim' => ['reference' => 'CLM-1'],
            ]], 201),
        ]);
        $business = Business::factory()->create();
        $token = $this->businessUser($business, ['business-settings.update']);

        $this->withToken($token)->postJson('/api/v1/subscription/checkout', [
            'plan' => 'standard', 'billing_cycle' => 'monthly',
            'transaction_ref' => 'QGH12345', 'payment_date' => now()->toDateString(),
        ])->assertCreated()->assertJsonPath('data.claim.reference', 'CLM-1');

        Http::assertSent(function ($request) use ($business) {
            return str_ends_with($request->url(), '/subscriptions/sloan-'.$business->id.'/checkout')
                && $request['payment']['payment_method'] === 'mobile_money'
                && $request['payment']['transaction_ref'] === 'QGH12345'
                && $request->hasHeader('X-Signature');
        });
    }

    public function test_a_signed_webhook_updates_the_status(): void
    {
        $business = Business::factory()->create();
        app(BillingStatus::class)->store($business, ['status' => 'active', 'has_access' => true]);

        $body = json_encode(['id' => 'evt-1', 'event' => 'subscription.suspended', 'subscription' => [
            'external_ref' => BillingHubClient::externalRef($business), 'status' => 'suspended', 'has_access' => false,
        ]]);
        $timestamp = (string) now()->timestamp;

        $this->call('POST', '/api/v1/billing/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_BILLING_TIMESTAMP' => $timestamp,
            'HTTP_X_BILLING_SIGNATURE' => BillingHubClient::sign($timestamp.'.'.$body),
        ], $body)->assertOk();

        $this->assertFalse(app(BillingStatus::class)->cached($business)['has_access']);

        $this->call('POST', '/api/v1/billing/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_BILLING_TIMESTAMP' => $timestamp,
            'HTTP_X_BILLING_SIGNATURE' => 'bad',
        ], $body)->assertStatus(401);
    }
}
