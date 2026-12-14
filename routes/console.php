<?php

use App\Models\AdminOtp;
use App\Models\ClientOtp;
use App\Models\PharmacyUserOtp;
use Illuminate\Support\Facades\Schedule;

Schedule::command('searches:close')->everyMinute()->withoutOverlapping(5);
Schedule::command('reservations:expire')->everyMinute()->withoutOverlapping(5);
Schedule::command('health:remind')->everyMinute()->withoutOverlapping(5);
Schedule::command('data:exports')->everyMinute()->withoutOverlapping(30);
Schedule::command('payments:check')->everyMinute()->withoutOverlapping(5);
Schedule::command('payments:check --expired')->hourly()->withoutOverlapping(30);
Schedule::command('subscriptions:daily')->dailyAt('08:00'); // heure de réception du rappel
Schedule::command('admins:daily')->dailyAt('08:00')->withoutOverlapping(30); // synthèse et alerte de garde
Schedule::command('model:prune', ['--model' => [ClientOtp::class, PharmacyUserOtp::class, AdminOtp::class]])->daily();
