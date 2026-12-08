<?php

use App\Models\AdminOtp;
use App\Models\ClientOtp;
use App\Models\PharmacyUserOtp;
use Illuminate\Support\Facades\Schedule;

Schedule::command('model:prune', ['--model' => [ClientOtp::class, PharmacyUserOtp::class, AdminOtp::class]])->daily();
