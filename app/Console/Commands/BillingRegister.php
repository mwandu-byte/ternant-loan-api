<?php

namespace App\Console\Commands;

use App\Billing\BillingHubClient;
use App\Billing\BillingRegistrar;
use App\Billing\BillingStatus;
use App\Models\Business;
use Illuminate\Console\Command;
use Throwable;

class BillingRegister extends Command
{
    protected $signature = 'billing:register {--business= : Only this business id} {--starts= : Billing start date (YYYY-MM-DD); today when omitted}';

    protected $description = 'Register businesses as subscribers at the billing hub (safe to run again).';

    public function handle(BillingRegistrar $registrar): int
    {
        if (! BillingStatus::enabled()) {
            $this->warn('Billing hub integration is disabled (BILLING_HUB_ENABLED / BILLING_HUB_URL).');

            return self::FAILURE;
        }

        $query = Business::query()->orderBy('id');
        if ($id = $this->option('business')) {
            $query->whereKey($id);
        }

        $failed = 0;
        foreach ($query->get() as $business) {
            $ref = BillingHubClient::externalRef($business);
            try {
                $response = $registrar->register($business, $this->option('starts') ?: null);
            } catch (Throwable $e) {
                $this->error("{$ref} {$business->name}: {$e->getMessage()}");
                $failed++;

                continue;
            }

            if ($response->successful()) {
                $this->info("{$ref} {$business->name}: ".($response->json('data.status') ?? 'registered'));
            } else {
                $this->error("{$ref} {$business->name}: HTTP {$response->status()} ".($response->json('message') ?? ''));
                $failed++;
            }
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
