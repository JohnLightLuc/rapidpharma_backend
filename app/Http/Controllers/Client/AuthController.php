<?php

namespace App\Http\Controllers\Client;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Client\PhoneRequest;
use App\Http\Requests\Client\RegisterRequest;
use App\Http\Requests\Client\VerifyCodeRequest;
use App\Http\Resources\ClientResource;
use App\Models\Client;
use App\Services\OtpService;
use App\Support\OtpTarget;
use App\Support\SignupToken;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class AuthController extends Controller
{
    /** Même réponse que le compte existe ou non. */
    public function sendCode(PhoneRequest $request, OtpService $otp): JsonResponse
    {
        $phone = $request->validated('phone');
        $otp->send(OtpTarget::phone($phone), $request->ip());

        return response()->json(['data' => [
            'phone' => $phone,
            'expires_in' => config('rapidpharma.otp.ttl'),
            'resend_in' => config('rapidpharma.otp.resend_after'),
        ]]);
    }

    /** Compte existant : connexion. Nouveau numéro : jeton d'inscription pour l'écran « Profil ». */
    public function verifyCode(VerifyCodeRequest $request, OtpService $otp): JsonResponse
    {
        $phone = $request->validated('phone');
        $otp->verify(OtpTarget::phone($phone), $request->validated('code'));

        if ($client = Client::firstWhere('phone', $phone)) {
            return $this->login($client, $request->validated('device_name'));
        }

        return response()->json(['data' => [
            'registered' => false,
            'signup_token' => SignupToken::make('client', $phone),
            'expires_in' => config('rapidpharma.signup_ttl.client'),
        ]]);
    }

    public function register(RegisterRequest $request): JsonResponse
    {
        $phone = SignupToken::phone('client', $request->validated('signup_token'));
        $client = Client::register($phone, $request->safe()->except(['signup_token', 'device_name']));

        if (! $client) {
            throw new ApiException(409, 'already_registered', 'Un compte existe déjà avec ce numéro. Connectez-vous.');
        }

        return $this->login($client, $request->validated('device_name'), 201);
    }

    /** Déconnecte cet appareil seulement ; ses notifications push s'arrêtent avec le jeton. */
    public function logout(Request $request): Response
    {
        $request->user()->currentAccessToken()->delete();

        return response()->noContent();
    }

    private function login(Client $client, ?string $device, int $status = 200): JsonResponse
    {
        $client->ensureActive();
        $client->update(['last_login_at' => now()]);

        return response()->json(['data' => [
            'registered' => true,
            'token' => $client->createToken($device ?? 'mobile')->plainTextToken,
            'client' => new ClientResource($client),
        ]], $status);
    }
}
