<?php

namespace App\Http\Controllers;

use App\Exceptions\ApiException;
use App\Models\ContactMessage;
use App\Services\AdminNotifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use RuntimeException;

/** Réception des messages de la landing page. Seule la landing, qui détient la clé, peut en déposer. */
class ContactMessageController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $key = (string) config('rapidpharma.landing_key');
        if ($key === '' || ! hash_equals($key, (string) $request->header('X-Landing-Key'))) {
            throw new ApiException(403, 'landing_key', 'Clé de la landing page absente ou invalide.');
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'contact' => ['required', 'string', 'max:120'],
            'profile' => ['nullable', Rule::in(array_keys(ContactMessage::PROFILES))],
            'message' => ['required', 'string', 'min:10', 'max:3000'],
        ]);
        $message = ContactMessage::create($data + ['ref' => $this->ref()]);
        AdminNotifier::notify('recl', "Message du site · {$message->name}", $message->ref.' · '.Str::limit($message->message, 80), ['screen' => 'contact-messages', 'ref' => $message->ref]);

        return response()->json(['data' => ['ref' => $message->ref]], 201);
    }

    private function ref(): string
    {
        for ($try = 0; $try < 20; $try++) {
            $ref = 'CT-'.now()->format('ym').'-'.random_int(10000, 99999);
            if (! ContactMessage::where('ref', $ref)->exists()) {
                return $ref;
            }
        }

        throw new RuntimeException('Aucune référence de message libre.');
    }
}
