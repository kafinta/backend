<?php

namespace App\Console\Commands;

use App\Services\OrderService;
use Illuminate\Console\Command;

class ExpireUnpaidOrders extends Command
{
    protected $signature = 'orders:expire-unpaid {--minutes= : Override expiry window in minutes}';

    protected $description = 'Cancel abandoned unpaid pending orders and restore reserved stock';

    public function handle(OrderService $orderService): int
    {
        $minutesOption = $this->option('minutes');
        $minutes = $minutesOption !== null ? (int) $minutesOption : null;

        $cancelledCount = $orderService->expireUnpaidOrders($minutes);

        $this->info("Expired and cancelled {$cancelledCount} unpaid order(s).");

        return self::SUCCESS;
    }
}
