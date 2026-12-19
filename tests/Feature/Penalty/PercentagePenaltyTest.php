<?php

namespace Tests\Feature\Penalty;

use App\Models\GracePeriod;
use App\Models\Loan;
use App\Models\Penalty;
use App\Models\PenaltyRule;
use App\Models\RepaymentSchedule;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class PercentagePenaltyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        GracePeriod::query()->first()->update(['duration' => 7, 'unit' => 'days']);
    }

    private function overdueSchedule(): RepaymentSchedule
    {
        $loan = Loan::factory()->active()->create(['principal_amount' => 1000000]);

        RepaymentSchedule::factory()->create([
            'loan_id' => $loan->id, 'installment_number' => 2,
            'due_date' => Carbon::now()->addDays(20)->toDateString(),
            'total_amount' => 220000, 'outstanding_amount' => 220000, 'status' => 'pending',
        ]);

        return RepaymentSchedule::factory()->create([
            'loan_id' => $loan->id, 'installment_number' => 1,
            'due_date' => Carbon::now()->subDays(10)->toDateString(),
            'total_amount' => 220000, 'outstanding_amount' => 120000, 'status' => 'pending',
        ]);
    }

    private function rule(array $attributes): PenaltyRule
    {
        return PenaltyRule::factory()->create(array_merge([
            'minimum_amount' => 0, 'maximum_amount' => null, 'application_frequency' => 'once',
        ], $attributes));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function bases(): array
    {
        return [
            'overdue installment' => ['installment_amount', '11000.00'],      // 5% of 220,000
            'unpaid on installment' => ['installment_outstanding', '6000.00'], // 5% of 120,000
            'original principal' => ['principal', '50000.00'],                 // 5% of 1,000,000
            'unpaid on whole loan' => ['loan_outstanding', '17000.00'],        // 5% of 340,000
        ];
    }

    #[DataProvider('bases')]
    public function test_percentage_is_taken_from_the_base_the_business_chose(string $base, string $expected): void
    {
        $this->rule(['penalty_type' => 'percentage', 'penalty_value' => 5, 'penalty_base' => $base]);
        $schedule = $this->overdueSchedule();

        $this->artisan('penalties:accrue')->assertExitCode(0);

        $this->assertSame($expected, Penalty::where('repayment_schedule_id', $schedule->id)->value('amount'));
    }

    public function test_cap_limits_a_percentage_penalty(): void
    {
        $this->rule(['penalty_type' => 'percentage', 'penalty_value' => 5, 'penalty_base' => 'principal', 'max_penalty_amount' => 30000]);
        $schedule = $this->overdueSchedule();

        $this->artisan('penalties:accrue')->assertExitCode(0);

        $this->assertSame('30000.00', Penalty::where('repayment_schedule_id', $schedule->id)->value('amount'));
    }

    public function test_fixed_penalty_is_unchanged(): void
    {
        $this->rule(['penalty_type' => 'fixed', 'penalty_value' => 15000]);
        $schedule = $this->overdueSchedule();

        $this->artisan('penalties:accrue')->assertExitCode(0);

        $this->assertSame('15000.00', Penalty::where('repayment_schedule_id', $schedule->id)->value('amount'));
    }

    private function token(): string
    {
        foreach (['loan-configurations.create', 'loan-configurations.update', 'data.view-all'] as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'api']);
        }
        $role = Role::create(['name' => 'test-role-'.uniqid(), 'guard_name' => 'api']);
        $role->givePermissionTo(['loan-configurations.create', 'loan-configurations.update', 'data.view-all']);
        $user = User::factory()->create();
        $user->assignRole($role);

        return JWTAuth::fromUser($user);
    }

    public function test_a_percentage_rule_needs_a_base_and_at_most_100(): void
    {
        $this->withToken($this->token())->postJson('/api/v1/loan-configurations/penalty-rules', [
            'minimum_amount' => 0, 'penalty_type' => 'percentage', 'penalty_value' => 120, 'application_frequency' => 'once',
        ])->assertStatus(422)->assertJsonValidationErrors(['penalty_value', 'penalty_base']);
    }

    public function test_a_percentage_rule_can_be_created_and_switching_to_fixed_clears_the_base(): void
    {
        $token = $this->token();

        $id = $this->withToken($token)->postJson('/api/v1/loan-configurations/penalty-rules', [
            'minimum_amount' => 0, 'penalty_type' => 'percentage', 'penalty_value' => 2.5,
            'penalty_base' => 'installment_outstanding', 'max_penalty_amount' => 50000, 'application_frequency' => 'daily',
        ])->assertCreated()
            ->assertJsonPath('data.penalty_type', 'percentage')
            ->assertJsonPath('data.penalty_base', 'installment_outstanding')
            ->assertJsonPath('data.max_penalty_amount', '50000.00')
            ->json('data.id');

        $this->withToken($token)->putJson("/api/v1/loan-configurations/penalty-rules/{$id}", [
            'penalty_type' => 'fixed', 'penalty_value' => 10000,
        ])->assertOk()->assertJsonPath('data.penalty_base', null);
    }
}
