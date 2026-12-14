<?php

namespace Database\Seeders;

use App\Models\Admin;
use App\Models\Client;
use App\Models\Organisme;
use App\Models\Pharmacy;
use App\Models\PharmacyUser;
use App\Models\Product;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        foreach ([
            'MCI' => 'assurance', 'ASCOMA' => 'gestionnaire', 'MUGEFCI' => 'mutuelle', 'CNAM / CMU' => 'assurance',
            'SANLAM' => 'assurance', 'ALLIANZ' => 'assurance', 'NSIA' => 'assurance', 'BON DE PRISE EN CHARGE ENTREPRISE' => 'bon',
        ] as $name => $type) {
            Organisme::firstOrCreate(['name' => $name], ['type' => $type]);
        }

        if (app()->environment('local', 'staging')) {
            $this->demoPharmacy();
            $this->demoSearch();
            Admin::firstOrCreate(['email' => 'aicha.koffi@rapidpharma.ci'], ['name' => 'Aïcha Koffi', 'role' => 'super', 'status' => 'active']);
            Admin::firstOrCreate(['email' => 'super@example.test'], ['name' => 'Super Admin', 'role' => 'super', 'status' => 'active']);
            Admin::firstOrCreate(['email' => 'support@example.test'], ['name' => 'Support', 'role' => 'support', 'status' => 'active']);
        }
    }

    /** De quoi essayer une recherche : un patient avec du crédit, une seconde pharmacie proche et quelques produits. */
    private function demoSearch(): void
    {
        Client::firstOrCreate(['phone' => '0708123456'], ['public_id' => 'RP-48213', 'nom' => 'Kouassi', 'prenoms' => 'Aya', 'wallet' => 1000, 'terms_accepted_at' => now()]);
        $pharmacy = Pharmacy::updateOrCreate(['code' => 'OFF-0141'], [
            'name' => 'Pharmacie Saint-Joseph', 'commune' => 'Cocody', 'quartier' => 'Angré 7e tranche', 'lat' => 5.4012, 'lng' => -3.9921,
            'titulaire' => 'Dr Koffi Jean', 'status' => 'active', 'validated_at' => now(),
        ]);
        PharmacyUser::updateOrCreate(['phone' => '0172305514'], ['pharmacy_id' => $pharmacy->id, 'name' => 'Dr Koffi Jean', 'role' => 'titulaire', 'rights' => []]);
        $pharmacy->box()->firstOrCreate([], ['code' => 'BX-0141', 'qr_payload' => 'RAPIDPHARMA-BOX-BX-0141', 'description' => "Box verte, à gauche de l'entrée.", 'installed_at' => now()]);
        foreach (['Amlodipine 5 mg', 'Amoxicilline 500 mg', 'Amoxicilline 1 g', 'Ampicilline 500 mg', 'Coartem 80/480', 'Doliprane 1 g', 'Paracétamol 1 g'] as $name) {
            Product::firstOrCreate(['name' => $name]);
        }
    }

    private function demoPharmacy(): void
    {
        $pharmacy = Pharmacy::updateOrCreate(['code' => 'OFF-0102'], [
            'name' => 'Pharmacie Les Flamboyants', 'commune' => 'Cocody', 'quartier' => 'Angré 8e tranche', 'lat' => 5.3964, 'lng' => -3.9892,
            'titulaire' => 'Dr Koné Aminata', 'status' => 'active', 'validated_at' => now(),
        ]);
        PharmacyUser::updateOrCreate(['phone' => '0758171619'], ['pharmacy_id' => $pharmacy->id, 'name' => 'Dr Koné Aminata', 'email' => 'titulaire@example.test', 'role' => 'titulaire', 'rights' => []]);
        PharmacyUser::updateOrCreate(['phone' => '0544120987'], ['pharmacy_id' => $pharmacy->id, 'name' => 'Yao Serge', 'role' => 'assistant', 'rights' => ['home', 'reply', 'codes', 'retrait', 'chat']]);
    }
}
