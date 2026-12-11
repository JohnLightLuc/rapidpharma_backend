<?php

namespace App\Console\Commands;

use App\Models\Payment;
use App\Services\RechargeService;
use Illuminate\Console\Command;

class CheckPayments extends Command
{
    protected $signature = 'payments:check {--expired : Revoit les recharges expirées depuis moins de 24 h, que l\'opérateur a pu valider en retard}';

    protected $description = 'Demande au prestataire l\'état des recharges en attente';

    public function handle(RechargeService $recharges): void
    {
        Payment::where('purpose', 'recharge')
            ->when($this->option('expired'),
                fn ($query) => $query->where('status', 'failed')->where('failure_reason', 'expired')->where('created_at', '>', now()->subDay()),
                fn ($query) => $query->where('status', 'pending')->where('created_at', '<=', now()->subMinute()))
            ->lazyById()
            ->each(fn (Payment $payment) => rescue(fn () => $recharges->check($payment))); // une panne ne bloque pas les autres
    }
}
