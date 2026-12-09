<?php

namespace App\Http\Controllers\Concerns;

use App\Exceptions\ApiException;
use App\Models\ClientAddress;
use Illuminate\Http\Request;

/** Position du patient : celle envoyée (lat, lng), sinon son adresse par défaut. */
trait ReadsPosition
{
    /** @return array{0: float, 1: float, 2: ?ClientAddress} */
    private function position(Request $request): array
    {
        $outside = "La position doit se trouver en Côte d'Ivoire.";
        $position = $request->validate([
            'lat' => ['bail', 'nullable', 'required_with:lng', 'numeric', 'between:4,11'],
            'lng' => ['bail', 'nullable', 'required_with:lat', 'numeric', 'between:-9,-2'],
        ], ['lat.between' => $outside, 'lng.between' => $outside]);
        if (isset($position['lat'])) {
            return [(float) $position['lat'], (float) $position['lng'], null];
        }
        $address = $request->user()->addresses()->where('is_default', true)->whereNotNull('lat')->whereNotNull('lng')->first()
            ?? throw new ApiException(422, 'position_missing', 'Activez votre position, ou ajoutez celle de votre domicile.');

        return [(float) $address->lat, (float) $address->lng, $address];
    }
}
