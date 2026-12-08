<?php

namespace Database\Seeders;

use App\Models\Admin;
use App\Models\Organisme;
use App\Models\Pharmacy;
use App\Models\PharmacyUser;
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

        if (app()->isLocal()) {
            $this->demoPharmacy();
            Admin::firstOrCreate(['email' => 'super@example.test'], ['name' => 'Super Admin', 'role' => 'super', 'status' => 'active']);
            Admin::firstOrCreate(['email' => 'support@example.test'], ['name' => 'Support', 'role' => 'support', 'status' => 'active']);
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
