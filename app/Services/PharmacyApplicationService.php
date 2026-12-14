<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\Pharmacy;
use App\Models\PharmacyUser;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/** Dossier d'inscription d'une pharmacie : dépôt, puis complément demandé par RapidPharma. */
class PharmacyApplicationService
{
    /** @param  array<string, UploadedFile>  $files */
    public function submit(string $phone, array $data, ?string $email, array $files, string $device): PharmacyUser
    {
        $this->ensurePhoneIsFree($phone);

        try {
            return $this->withFiles($files, function (array $paths) use ($phone, $data, $email, $device) {
                $pharmacy = Pharmacy::create($data + ['code' => $this->code(), 'status' => 'pending', 'terms_accepted_at' => now()]);
                $this->attach($pharmacy, $paths);
                $titulaire = $pharmacy->users()->create(['name' => $data['titulaire'], 'phone' => $phone, 'email' => $email, 'role' => 'titulaire', 'rights' => []])->refresh();
                $titulaire->log('Inscription déposée', $device);
                AdminNotifier::notify('kyc', "Nouvelle inscription · {$pharmacy->name}", "Dossier {$pharmacy->code} soumis par {$data['titulaire']}", ['screen' => 'kyc', 'ref' => $pharmacy->code]);

                return $titulaire;
            });
        } catch (UniqueConstraintViolationException $e) {
            $this->ensurePhoneIsFree($phone); // double envoi du formulaire

            throw $e;
        }
    }

    /** @param  array<string, UploadedFile>  $files */
    public function complete(PharmacyUser $titulaire, array $data, array $login, array $files, string $device): void
    {
        $replaced = $this->withFiles($files, function (array $paths) use ($titulaire, $data, $login, $device) {
            $pharmacy = Pharmacy::lockForUpdate()->findOrFail($titulaire->pharmacy_id);
            if ($pharmacy->status !== 'more') {
                throw new ApiException(409, 'application_locked', "Aucun complément n'est attendu pour ce dossier.");
            }

            $missing = $pharmacy->documents()->where('check', 'ko')->whereNotIn('type', array_keys($paths))->pluck('type');
            if ($missing->isNotEmpty()) {
                throw new ApiException(422, 'documents_missing', 'Remplacez aussi les autres pièces refusées.', ['documents' => $missing->all()]);
            }

            $old = $pharmacy->documents()->whereIn('type', array_keys($paths))->whereNotNull('path')->pluck('path')->all();
            $this->attach($pharmacy, $paths);
            $pharmacy->update($data + ['status' => 'pending', 'review_note' => null]);
            AdminNotifier::notify('kyc', "Complément reçu · {$pharmacy->name}", $paths ? count($paths).' pièce'.(count($paths) > 1 ? 's' : '').' envoyée'.(count($paths) > 1 ? 's' : '') : 'Informations corrigées', ['screen' => 'kyc', 'ref' => $pharmacy->code]);
            $titulaire->update($login + (isset($data['titulaire']) ? ['name' => $data['titulaire']] : []));
            $titulaire->log('Dossier complété', $device);

            return $old;
        });

        Storage::delete($replaced);
        $titulaire->unsetRelation('pharmacy');
    }

    /** Enregistre les fichiers puis écrit en base ; si l'écriture échoue, les fichiers sont retirés. */
    private function withFiles(array $files, callable $write): mixed
    {
        $paths = [];
        try {
            foreach ($files as $type => $file) {
                $paths[$type] = $file->store('kyc') ?: throw new RuntimeException("Pièce non enregistrée : {$type}.");
            }

            return DB::transaction(fn () => $write($paths));
        } catch (Throwable $e) {
            Storage::delete(array_values($paths));

            throw $e;
        }
    }

    private function attach(Pharmacy $pharmacy, array $paths): void
    {
        foreach ($paths as $type => $path) {
            $pharmacy->documents()->updateOrCreate(['type' => $type], ['path' => $path, 'check' => 'pending', 'note' => null]);
        }
    }

    private function ensurePhoneIsFree(string $phone): void
    {
        if (PharmacyUser::where('phone', $phone)->exists()) {
            throw new ApiException(409, 'already_registered', 'Ce numéro est déjà rattaché à une pharmacie. Connectez-vous.');
        }
    }

    /** OFF-0187, qui sert aussi de numéro de dossier. */
    private function code(): string
    {
        for ($try = 0; $try < 20; $try++) {
            $max = $try < 10 ? 9999 : 999999;
            $code = 'OFF-'.str_pad((string) random_int(1, $max), 4, '0', STR_PAD_LEFT);
            if (! Pharmacy::where('code', $code)->exists()) {
                return $code;
            }
        }

        throw new RuntimeException('Aucun code de pharmacie libre.');
    }
}
