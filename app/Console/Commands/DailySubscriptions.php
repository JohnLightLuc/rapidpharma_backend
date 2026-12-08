<?php

namespace App\Console\Commands;

use App\Services\SubscriptionService;
use Illuminate\Console\Command;

class DailySubscriptions extends Command
{
    protected $signature = 'subscriptions:daily';

    protected $description = 'Clôt les abonnements terminés et prévient les patients avant l\'échéance';

    public function handle(SubscriptionService $subscriptions): void
    {
        $subscriptions->daily();
    }
}
