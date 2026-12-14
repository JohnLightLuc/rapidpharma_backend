<?php

namespace App\Console\Commands;

use App\Http\Controllers\Admin\DashboardController;
use App\Models\Admin;
use App\Models\GardePlanning;
use App\Services\AdminNotifier;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;

/** Chaque matin : alerte du planning de garde avant la fin du mois, et synthèse par e-mail aux administrateurs qui la veulent. */
class DailyAdmins extends Command
{
    protected $signature = 'admins:daily';

    protected $description = 'Alerte du planning de garde et synthèse quotidienne du back office';

    public function handle(AdminNotifier $notifier): void
    {
        $this->garde($notifier);
        $this->digest();
    }

    /** À 5 jours de la fin du mois, si le planning du mois suivant n'est pas publié. */
    private function garde(AdminNotifier $notifier): void
    {
        $next = now()->addMonthNoOverflow();
        if (now()->diffInDays(now()->endOfMonth(), true) > 5 || GardePlanning::where('month', $next->format('Y-m'))->where('status', 'published')->exists()) {
            return;
        }
        $month = $next->locale('fr')->isoFormat('MMMM');
        $notifier->send('garde', "Planning de garde de {$month} non publié", 'Il doit être publié avant le 1er '.$month, ['screen' => 'garde', 'ref' => $next->format('Y-m')]);
    }

    private function digest(): void
    {
        $sent = 0;
        foreach (Admin::where('status', 'active')->get() as $admin) {
            if (! AdminNotifier::prefs($admin)['digest']) {
                continue;
            }
            $lines = DashboardController::alertsFor($admin)->where('count', '>', 0)->map(fn ($a) => "• {$a['label']} : {$a['count']}".($a['hint'] ? " ({$a['hint']})" : ''));
            $body = "Bonjour {$admin->name},\n\n".($lines->isEmpty()
                ? 'Rien à traiter ce matin dans le back office.'
                : "À traiter ce matin :\n".$lines->implode("\n"))
                ."\n\n".rtrim(config('rapidpharma.backoffice_url'), '/')."\n\nVous recevez cette synthèse car elle est activée dans votre profil.";
            rescue(function () use ($admin, $body, &$sent) {
                Mail::raw($body, fn ($mail) => $mail->to($admin->email)->subject('RapidPharma · synthèse du '.now()->locale('fr')->isoFormat('D MMMM')));
                $sent++;
            });
        }
        $this->info("{$sent} synthèse(s) envoyée(s).");
    }
}
