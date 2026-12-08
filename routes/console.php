<?php

use App\Models\AdminOtp;
use App\Models\ClientOtp;
use App\Models\PharmacyUserOtp;
use Illuminate\Support\Facades\Schedule;

Schedule::command('searches:close')->everyMinute()->withoutOverlapping(5);
Schedule::command('reservations:expire')->everyMinute()->withoutOverlapping(5);
Schedule::command('model:prune', ['--model' => [ClientOtp::class, PharmacyUserOtp::class, AdminOtp::class]])->daily();
