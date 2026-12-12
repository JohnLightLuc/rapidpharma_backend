<?php

namespace App\Console\Commands;

use App\Models\Reservation;
use App\Services\ReservationService;
use Illuminate\Console\Command;

class ExpireReservations extends Command
{
    protected $signature = 'reservations:expire';

    protected $description = 'Fait expirer les réservations non retirées, recrédite celles que la pharmacie n\'a pas confirmées et rappelle le retrait une heure avant';

    public function handle(ReservationService $reservations): void
    {
        $reservations->expireOverdue(Reservation::query());
        $reservations->remindPickups();
    }
}
