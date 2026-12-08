<?php

namespace App\Console\Commands;

use App\Services\HealthReminderService;
use Illuminate\Console\Command;

class RemindHealth extends Command
{
    protected $signature = 'health:remind';

    protected $description = 'Envoie les rappels de prise, de rendez-vous et de péremption';

    public function handle(HealthReminderService $reminders): void
    {
        $reminders->run();
    }
}
