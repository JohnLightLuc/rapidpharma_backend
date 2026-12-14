<?php

namespace App\Support;

use App\Models\Plan;
use Illuminate\Support\Str;

/**
 * Formules d'abonnement (table plans), dans l'ordre d'affichage. Une formule suspendue n'est plus proposée ;
 * les abonnés en cours la gardent.
 */
class Plans
{
    /** @return array<string, array{label: string, price: int, months: int, services: list<string>, description: string, active: bool}> */
    public static function all(): array
    {
        return Plan::orderBy('position')->orderBy('id')->get()
            ->mapWithKeys(fn (Plan $plan) => [$plan->key => [
                'label' => $plan->label,
                'price' => $plan->price,
                'months' => $plan->months,
                'services' => array_values($plan->services),
                'description' => $plan->description,
                'active' => $plan->active,
            ]])->all();
    }

    /** Formules proposées à la souscription. */
    public static function available(): array
    {
        return array_filter(self::all(), fn (array $plan) => $plan['active']);
    }

    /** Enregistre les changements d'une formule sans toucher aux autres champs. */
    public static function put(string $key, array $changes): void
    {
        Plan::where('key', $key)->firstOrFail()->update($changes);
    }

    /** Nouvelle formule, placée après les autres. La clé vient du nom (« Semestriel » → semestriel). */
    public static function create(array $data): string
    {
        $base = Str::of($data['label'])->slug('_')->limit(24, '')->value() ?: 'formule';
        $key = $base;
        for ($i = 2; Plan::where('key', $key)->exists(); $i++) {
            $key = $base.'_'.$i;
        }
        Plan::create($data + ['key' => $key, 'position' => (int) Plan::max('position') + 1, 'description' => $data['description'] ?? '']);

        return $key;
    }
}
