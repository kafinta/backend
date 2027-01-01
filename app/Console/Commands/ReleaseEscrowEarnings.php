<?php

namespace App\Console\Commands;

use App\Services\PayoutService;
use Illuminate\Console\Command;

class ReleaseEscrowEarnings extends Command
{
    protected $signature = 'payouts:release-escrow';

    protected $description = 'Release pending seller earnings whose escrow hold window has elapsed with no open refund or dispute';

    public function handle(PayoutService $payoutService): int
    {
        $count = $payoutService->releaseMatureEscrowEarnings();
        $this->info("Released {$count} escrow earning(s).");

        return self::SUCCESS;
    }
}
