<?php

namespace App\Http\Controllers\Pharmacy;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Client\PhoneRequest;
use App\Http\Requests\Client\VerifyCodeRequest;
use App\Http\Requests\Pharmacy\SignupRequest;
use App\Models\PharmacyUser;
use App\Services\OtpService;
use App\Services\PharmacyApplicationService;
use App\Support\OtpTarget;
use App\Support\SignupToken;
use Illuminate\Http\JsonResponse;

class SignupController extends Controller
{
    public function options(): JsonResponse
    {
        return response()->json(['data' => ['villes' => config('rapidpharma.villes'), 'communes' => config('rapidpharma.communes')]]);
    }

    /** Le numéro du titulaire devient son identifiant de connexion : il est vérifié avant le dépôt du dossier. */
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

    public function verifyCode(VerifyCodeRequest $request, OtpService $otp): JsonResponse
    {
        $phone = $request->validated('phone');
        $otp->verify(OtpTarget::phone($phone), $request->validated('code'));

        if (PharmacyUser::where('phone', $phone)->exists()) {
            throw new ApiException(409, 'already_registered', 'Ce numéro est déjà rattaché à une pharmacie. Connectez-vous.');
        }

        return response()->json(['data' => [
            'signup_token' => SignupToken::make('pharmacy', $phone),
            'expires_in' => config('rapidpharma.signup_ttl.pharmacy'),
        ]]);
    }

    public function store(SignupRequest $request, PharmacyApplicationService $applications): JsonResponse
    {
        $device = $request->validated('device') ?? 'mobile';
        $titulaire = $applications->submit(
            SignupToken::phone('pharmacy', $request->validated('signup_token')),
            $request->pharmacyData(),
            $request->validated('titulaire_email'),
            $request->safe()->only(SignupRequest::DOCUMENTS),
            $device,
        );

        return response()->json(['data' => $titulaire->login($device)], 201);
    }
}
