<?php

namespace App\Http\Controllers\Pharmacy;

use App\Http\Controllers\Controller;
use App\Http\Requests\Pharmacy\LoginRequest;
use App\Http\Requests\Pharmacy\VerifyCodeRequest;
use App\Http\Resources\PharmacyUserResource;
use App\Services\OtpService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** Même compte sur l'application mobile et sur le web. */
class AuthController extends Controller
{
    /** Même réponse que le compte existe ou non. */
    public function sendCode(LoginRequest $request, OtpService $otp): JsonResponse
    {
        $otp->send($request->target(), $request->ip());

        return response()->json(['data' => [
            'expires_in' => config('rapidpharma.otp.ttl'),
            'resend_in' => config('rapidpharma.otp.resend_after'),
        ]]);
    }

    public function verifyCode(VerifyCodeRequest $request, OtpService $otp): JsonResponse
    {
        $otp->verify($request->target(), $request->validated('code'));

        $member = $request->member();
        $device = $request->validated('device') ?? 'mobile';
        $member->update(['last_login_at' => now(), 'last_device' => $device]);
        $member->log('Connexion', $device);

        return response()->json(['data' => [
            'token' => $member->createToken($device)->plainTextToken,
            'member' => new PharmacyUserResource($member),
        ]]);
    }

    /** Accessible avant la validation du dossier : l'application affiche alors le suivi (pharmacy.status). */
    public function me(Request $request): PharmacyUserResource
    {
        return new PharmacyUserResource($request->user());
    }

    public function logout(Request $request): Response
    {
        $token = $request->user()->currentAccessToken();
        $request->user()->log('Déconnexion', $token->name);
        $token->delete();

        return response()->noContent();
    }
}
