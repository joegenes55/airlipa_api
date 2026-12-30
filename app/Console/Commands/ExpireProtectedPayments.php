<?php

namespace App\Console\Commands;

use App\Services\ProtectedPaymentService;
use Illuminate\Console\Command;

class ExpireProtectedPayments extends Command
{
    protected $signature = 'airlipa:expire-protected-payments';

    protected $description = 'Expire protected payments whose funding window has closed';

    public function handle(ProtectedPaymentService $payments): int
    {
        $expired = $payments->expireDue();

        $this->info("Expired {$expired} protected payment(s).");

        return self::SUCCESS;
    }
}
