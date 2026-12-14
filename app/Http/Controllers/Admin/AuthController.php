<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\EmailRequest;
use App\Http\Requests\Admin\VerifyCodeRequest;
use App\Http\Resources\AdminResource;
use App\Models\Admin;
use App\Services\AdminInvitationService;
use App\Services\OtpService;
use App\Support\OtpTarget;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class AuthController extends Controller
{
    /** Même réponse que le compte existe ou non (RG-05). */
    public function sendCode(EmailRequest $request, OtpService $otp): JsonResponse
    {
        $email = $request->validated('email');
        $otp->send(OtpTarget::admin($this->active($email), $email), $request->ip());

        return response()->json(['data' => [
            'expires_in' => config('rapidpharma.otp.ttl'),
            'resend_in' => config('rapidpharma.otp.resend_after'),
        ]]);
    }

    public function verifyCode(VerifyCodeRequest $request, OtpService $otp): JsonResponse
    {
        $email = $request->validated('email');
        $admin = $this->active($email);
        $otp->verify(OtpTarget::admin($admin, $email), $request->validated('code'));

        $admin->update(['last_login_at' => now()]);
        $admin->audit('Connexion', $admin->email);
        $expires = now()->addHours(config('rapidpharma.admin.session'));

        $token = $admin->createToken('back office', ['*'], $expires);
        $token->accessToken->forceFill([
            'ip' => $request->validated('client_ip') ?? $request->ip(),
            'user_agent' => mb_substr((string) ($request->validated('client_agent') ?? $request->userAgent()), 0, 255) ?: null,
        ])->save();

        return response()->json(['data' => [
            'token' => $token->plainTextToken,
            'expires_at' => $expires->toIso8601String(),
            'admin' => new AdminResource($admin),
        ]]);
    }

    /** Active le compte invité ; il se connecte ensuite par code, comme les autres. */
    public function acceptInvitation(Request $request, AdminInvitationService $invitations): JsonResponse
    {
        $token = $request->validate(['token' => ['required', 'string', 'max:100']])['token'];
        $admin = $invitations->accept($token);
        if (! $admin) {
            throw new ApiException(422, 'invitation_invalid', "Cette invitation n'est plus valable. Demandez-en une nouvelle.");
        }

        return response()->json(['data' => ['email' => $admin->email]]);
    }

    public function me(Request $request): AdminResource
    {
        return new AdminResource($request->user());
    }

    public function logout(Request $request): Response
    {
        $request->user()->audit('Déconnexion');
        $request->user()->currentAccessToken()->delete();

        return response()->noContent();
    }

    private function active(string $email): ?Admin
    {
        return Admin::where('email', $email)->where('status', 'active')->first();
    }
}
