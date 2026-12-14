<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Http\Requests\Pharmacy\ApplicationRequest;
use App\Models\Admin;
use App\Models\Pharmacy;
use App\Notifications\NotificationType;
use App\Sms\SmsSender;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Vérification du dossier d'une pharmacie par RapidPharma (RG-20 à RG-23). */
class PharmacyReviewService
{
    private const LABELS = ['identite' => "la pièce d'identité du titulaire", 'carte_ordre' => "l'inscription à l'Ordre", 'autorisation' => "l'autorisation d'ouverture",
        'rccm' => 'le registre du commerce', 'facade' => 'la photo de la façade'];

    /**
     * Vérifie une pièce. Refusée (`ko`), elle porte le motif montré au titulaire ; une pièce facultative
     * qu'il n'a pas envoyée peut ainsi être demandée : elle est créée sans fichier.
     */
    public function check(Admin $admin, Pharmacy $pharmacy, string $type, string $check, ?string $note = null): void
    {
        DB::transaction(function () use ($admin, $pharmacy, $type, $check, $note) {
            $this->lock($pharmacy, ['pending']);
            $document = $pharmacy->documents()->where('type', $type)->first();
            if (! $document && $check !== 'ko') {
                throw new ApiException(404, 'document_missing', "Cette pièce n'a pas été envoyée. Vous pouvez la demander au titulaire.");
            }
            $document
                ? $document->update(['check' => $check, 'note' => $check === 'ko' ? $note : null])
                : $pharmacy->documents()->create(['type' => $type, 'path' => null, 'check' => 'ko', 'note' => $note]);
            $admin->audit($document ? 'Pièce vérifiée' : 'Pièce demandée', $pharmacy->code, array_filter(['type' => $type, 'check' => $check, 'reason' => $note]));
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
        // Les trois pièces obligatoires sont conformes, et aucune autre pièce n'est refusée ou à vérifier.
        $documents = $pharmacy->documents()->pluck('check', 'type');
        $needed = array_unique([...ApplicationRequest::REQUIRED_DOCUMENTS, ...$documents->keys()->all()]);
        if ($missing = array_intersect_key(self::LABELS, array_flip(array_filter($needed, fn ($type) => ($documents[$type] ?? null) !== 'ok')))) {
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
