<?php

namespace Tests\Feature\Sms;

use App\Models\Business;
use App\Models\Customer;
use App\Models\Loan;
use App\Models\RepaymentSchedule;
use App\Models\SmsMessage;
use App\Models\SmsPackage;
use App\Models\SmsSenderId;
use App\Models\SmsTopupRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class BusinessSmsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        config(['services.sms.api_url' => 'https://kilakona.test/send', 'services.sms.sender_id' => 'SLoan']);
    }

    /** A fresh guard per request, so each token is really used (the JWT guard caches its user). */
    private function as(string $token): static
    {
        $this->app['auth']->forgetGuards();
        app('tymon.jwt')->unsetToken(); // the JWT parser also keeps the first token it read

        return $this->withToken($token);
    }

    private function tokenFor(?Business $business): string
    {
        // New users are pinned to the signed-in user's business; sign out first.
        $this->app['auth']->forgetGuards();

        Permission::firstOrCreate(['name' => 'sms.send', 'guard_name' => 'api']);
        $role = Role::create(['name' => 'r-'.uniqid(), 'guard_name' => 'api']);
        $role->givePermissionTo('sms.send');
        $user = User::factory()->create(['business_id' => $business?->id]);
        $user->assignRole($role);

        return JWTAuth::fromUser($user);
    }

    private function loanFor(Business $business, string $phone = '0712345678'): Loan
    {
        $customer = Customer::factory()->create(['business_id' => $business->id, 'full_name' => 'Asha Juma', 'phone' => $phone]);
        $loan = Loan::factory()->active()->create(['business_id' => $business->id, 'customer_id' => $customer->id]);
        RepaymentSchedule::factory()->create([
            'loan_id' => $loan->id, 'installment_number' => 1,
            'due_date' => Carbon::today()->addDays(2)->toDateString(),
            'total_amount' => 50000, 'outstanding_amount' => 50000, 'status' => 'pending',
        ]);

        return $loan;
    }

    private function approveSenderId(Business $business, string $senderId = 'ASHALOANS'): void
    {
        SmsSenderId::create(['business_id' => $business->id, 'sender_id' => $senderId, 'status' => 'approved', 'reviewed_at' => now()]);
    }

    public function test_sending_is_refused_without_an_approved_sender_id(): void
    {
        Http::fake();
        $business = Business::factory()->create(['sms_credits' => 100]);
        $loan = $this->loanFor($business);
        SmsSenderId::create(['business_id' => $business->id, 'sender_id' => 'WAITING', 'status' => 'pending']);

        $this->as($this->tokenFor($business))
            ->postJson('/api/v1/sms/send', ['loan_ids' => [$loan->id], 'message' => 'payment_reminder'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'sender_id_required');

        Http::assertNothingSent();
        $this->assertSame(100, $business->fresh()->sms_credits);
    }

    public function test_sending_is_refused_when_credits_do_not_cover_it(): void
    {
        Http::fake();
        $business = Business::factory()->create(['sms_credits' => 0]);
        $loan = $this->loanFor($business);
        $this->approveSenderId($business);

        $this->as($this->tokenFor($business))
            ->postJson('/api/v1/sms/send', ['loan_ids' => [$loan->id], 'message' => 'payment_reminder'])
            ->assertStatus(402)
            ->assertJsonPath('code', 'insufficient_sms_credits');

        Http::assertNothingSent();
    }

    public function test_a_reminder_goes_out_under_the_business_sender_id_and_uses_credits(): void
    {
        Http::fake(['kilakona.test/*' => Http::response(['success' => true])]);
        $business = Business::factory()->create(['name' => 'Asha Loans', 'sms_credits' => 10]);
        $loan = $this->loanFor($business);
        $this->approveSenderId($business);

        $this->as($this->tokenFor($business))
            ->postJson('/api/v1/sms/send', ['loan_ids' => [$loan->id], 'message' => 'payment_reminder', 'lang' => 'en'])
            ->assertOk()
            ->assertJsonPath('data.sent', 1)
            ->assertJsonPath('data.balance', 9)
            ->assertJsonPath('data.sender_id', 'ASHALOANS');

        Http::assertSent(fn ($request) => $request['senderId'] === 'ASHALOANS'
            && $request['contacts'] === '255712345678'
            && str_contains($request['message'], 'Hello Asha Juma, a reminder from Asha Loans: your loan installment of TZS 50,000 is due on'));

        $this->assertSame(9, $business->fresh()->sms_credits);
        $this->assertSame('sent', SmsMessage::sole()->status);
    }

    public function test_credits_are_refunded_when_the_gateway_fails(): void
    {
        Http::fake(['kilakona.test/*' => Http::response(['success' => false, 'message' => 'rejected'], 400)]);
        $business = Business::factory()->create(['sms_credits' => 5]);
        $loan = $this->loanFor($business);
        $this->approveSenderId($business);

        $this->as($this->tokenFor($business))
            ->postJson("/api/v1/loans/{$loan->id}/remind")
            ->assertOk()
            ->assertJsonPath('data.failed', 1)
            ->assertJsonPath('data.balance', 5);

        $this->assertSame(5, $business->fresh()->sms_credits);
    }

    public function test_a_business_cannot_message_another_business_loans(): void
    {
        Http::fake();
        $mine = Business::factory()->create(['sms_credits' => 10]);
        $theirs = Business::factory()->create();
        $this->approveSenderId($mine);
        $loan = $this->loanFor($theirs);

        $this->as($this->tokenFor($mine))->postJson("/api/v1/loans/{$loan->id}/remind")->assertNotFound();

        $this->as($this->tokenFor($mine))
            ->postJson('/api/v1/sms/send', ['loan_ids' => [$loan->id], 'message' => 'payment_reminder'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'no_recipients');

        Http::assertNothingSent();
    }

    public function test_sender_id_request_then_admin_approval(): void
    {
        Http::fake();
        $business = Business::factory()->create();

        $id = $this->as($this->tokenFor($business))
            ->postJson('/api/v1/sms/sender-ids', ['sender_id' => 'ASHALOANS', 'purpose' => 'Reminders'])
            ->assertCreated()
            ->json('data.id');

        $this->as($this->tokenFor($business))
            ->postJson('/api/v1/sms/sender-ids', ['sender_id' => 'OTHER'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'sender_id_pending');

        $admin = $this->tokenFor(null);
        $this->as($admin)->postJson("/api/v1/admin/sms/sender-ids/{$id}/review", ['approve' => true])
            ->assertOk()
            ->assertJsonPath('data.status', 'approved');

        $this->assertSame('ASHALOANS', $business->fresh()->approvedSenderId());
    }

    public function test_topup_request_then_admin_approval_adds_credits_once(): void
    {
        Http::fake();
        $business = Business::factory()->create(['sms_credits' => 3]);
        $package = SmsPackage::create(['name' => 'Starter', 'credits' => 500, 'price' => 15000]);

        $id = $this->as($this->tokenFor($business))
            ->postJson('/api/v1/sms/topups', ['package_id' => $package->id, 'payment_reference' => 'qgh12345'])
            ->assertCreated()
            ->assertJsonPath('data.payment_reference', 'QGH12345')
            ->json('data.id');

        $admin = $this->tokenFor(null);
        $this->as($admin)->postJson("/api/v1/admin/sms/topups/{$id}/review", ['approve' => true])->assertOk();
        $this->as($admin)->postJson("/api/v1/admin/sms/topups/{$id}/review", ['approve' => true])->assertStatus(409);

        $this->assertSame(503, $business->fresh()->sms_credits);
        $this->assertSame('approved', SmsTopupRequest::sole()->status);
    }

    public function test_tenants_cannot_reach_sms_administration(): void
    {
        $business = Business::factory()->create();

        $this->as($this->tokenFor($business))->getJson('/api/v1/admin/sms')->assertForbidden();
        $this->as($this->tokenFor($business))
            ->postJson("/api/v1/admin/sms/businesses/{$business->id}/credits", ['credits' => 1000])
            ->assertForbidden();
    }

    public function test_overdue_filter_finds_only_overdue_loans(): void
    {
        $business = Business::factory()->create();
        $this->loanFor($business); // due in two days
        $overdue = $this->loanFor($business, '0754000111');
        RepaymentSchedule::factory()->create([
            'loan_id' => $overdue->id, 'installment_number' => 2,
            'due_date' => Carbon::today()->subDays(40)->toDateString(),
            'total_amount' => 30000, 'outstanding_amount' => 30000, 'status' => 'pending',
        ]);

        $this->as($this->tokenFor($business))
            ->postJson('/api/v1/sms/recipients', ['filter' => 'overdue'])
            ->assertOk()
            ->assertJsonPath('data.count', 1)
            ->assertJsonPath('data.recipients.0.loan_id', $overdue->id);
    }
}
