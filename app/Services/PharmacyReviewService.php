<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\Admin;
use App\Models\Pharmacy;
use App\Notifications\NotificationType;
use App\Sms\SmsSender;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Vérification du dossier d'une pharmacie par RapidPharma (RG-20 à RG-23). */
class PharmacyReviewService
{
    private const LABELS = ['autorisation' => "l'autorisation", 'carte_ordre' => "la carte de l'Ordre", 'facade' => 'la façade'];

    public function check(Admin $admin, Pharmacy $pharmacy, string $type, string $check): void
    {
        DB::transaction(function () use ($admin, $pharmacy, $type, $check) {
            $this->lock($pharmacy, ['pending']);
            $pharmacy->documents()->where('type', $type)->firstOrFail()->update(['check' => $check]);
            $admin->audit('Pièce vérifiée', $pharmacy->code, ['type' => $type, 'check' => $check]);
        });
    }

    /** @return bool le titulaire a été prévenu par SMS */
    public function decide(Admin $admin, Pharmacy $pharmacy, string $decision, ?string $reason): bool
    {
        DB::transaction(function () use ($admin, $pharmacy, $decision, $reason) {
            // Un dossier refusé par erreur peut être rouvert en demandant un complément.
            $this->lock($pharmacy, $decision === 'more' ? ['pending', 'more', 'rejected'] : ['pending', 'more']);
            if ($decision === 'approve') {
                $this->ensureCanBeApproved($pharmacy);
            }
            $pharmacy->update([
                'status' => ['approve' => 'active', 'more' => 'more', 'reject' => 'rejected'][$decision],
                'review_note' => $decision === 'approve' ? null : $reason,
                'validated_at' => $decision === 'approve' ? now() : null,
            ]);
            $admin->audit(['approve' => 'Dossier validé', 'more' => 'Complément demandé', 'reject' => 'Dossier refusé'][$decision], $pharmacy->code, array_filter(['reason' => $reason]));
        });

        [$title, $body] = [
            'approve' => ['Pharmacie validée', 'Votre pharmacie peut recevoir les requêtes des patients.'],
            'more' => ['Complément demandé', "Votre dossier {$pharmacy->code} est à compléter."],
            'reject' => ['Dossier refusé', "Votre dossier {$pharmacy->code} n'a pas été accepté. Le motif est dans votre espace."],
        ][$decision];
        $pharmacy->titulaireAccount?->inform(NotificationType::PharmacyApplication, $title, $body, ['decision' => $decision]);

        return $this->notify($pharmacy, $decision);
    }

    private function ensureCanBeApproved(Pharmacy $pharmacy): void
    {
        $valid = $pharmacy->documents()->where('check', 'ok')->pluck('type')->all();
        if ($missing = array_diff_key(self::LABELS, array_flip($valid))) {
            throw new ApiException(422, 'documents_not_checked', 'Vérifiez d\'abord : '.implode(', ', $missing).'.', ['documents' => array_keys($missing)]);
        }
        if (Pharmacy::where('agrement', $pharmacy->agrement)->whereIn('status', Pharmacy::VALIDATED)->whereKeyNot($pharmacy->id)->exists()) {
            throw new ApiException(409, 'agrement_taken', "Une autre pharmacie est déjà validée avec ce numéro d'autorisation.");
        }
    }

    /** Relit le dossier en le verrouillant : il a pu changer depuis son affichage. */
    private function lock(Pharmacy $pharmacy, array $statuses): void
    {
        $pharmacy->setRawAttributes(Pharmacy::lockForUpdate()->findOrFail($pharmacy->id)->getAttributes(), true);
        if (! in_array($pharmacy->status, $statuses, true)) {
            throw new ApiException(409, 'application_changed', "Cette action n'est plus possible : l'état du dossier a changé.", ['status' => $pharmacy->status]);
        }
    }

    /** La décision reste acquise si le SMS échoue. Le motif se lit dans l'application. */
    private function notify(Pharmacy $pharmacy, string $decision): bool
    {
        $text = [
            'approve' => 'votre pharmacie est validée. Connectez-vous à votre espace pour commencer.',
            'more' => "un complément est demandé pour votre dossier {$pharmacy->code}. Connectez-vous à votre espace pour l'envoyer.",
            'reject' => "votre dossier {$pharmacy->code} n'a pas été accepté. Connectez-vous à votre espace pour voir le motif.",
        ][$decision];

        try {
            $phone = $pharmacy->titulaireAccount()->value('phone');
            if (! $phone) {
                return false;
            }
            app(SmsSender::class)->send($phone, "RapidPharma : {$text}");

            return true;
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }
}
