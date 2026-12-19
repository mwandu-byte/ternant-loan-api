<?php

namespace App\Console\Commands;

use App\Billing\BillingHubClient;
use App\Billing\BillingStatus;
use App\Models\Business;
use Illuminate\Console\Command;

class BillingStatusCommand extends Command
{
    protected $signature = 'billing:status {--business= : Only this business id} {--refresh : Ask the hub now instead of using the cached status}';

    protected $description = 'Show each business\'s subscription status from the billing hub.';

    public function handle(BillingStatus $billing): int
    {
        if (! BillingStatus::enabled()) {
            $this->warn('Billing hub integration is disabled (BILLING_HUB_ENABLED / BILLING_HUB_URL).');

            return self::FAILURE;
        }

        $query = Business::query()->orderBy('id');
        if ($id = $this->option('business')) {
            $query->whereKey($id);
        }

        $rows = $query->get()->map(function (Business $business) use ($billing) {
            $status = $this->option('refresh') ? $billing->refresh($business, force: true) : $billing->current($business);

            return [
                BillingHubClient::externalRef($business),
                $business->name,
                $status['status'] ?? '—',
                $status === null ? 'yes (unknown)' : ((($status['has_access'] ?? true) !== false) ? 'yes' : 'NO'),
                $status['current_period_end'] ?? '—',
                $status === null ? ($billing->lastError ?? '') : '',
            ];
        });

        $this->table(['Ref', 'Business', 'Status', 'Access', 'Period end', 'Error'], $rows);

        return self::SUCCESS;
    }
}
