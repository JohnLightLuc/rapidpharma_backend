<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\AdminOtp;
use App\Sms\SmsSender;
use App\Support\OtpTarget;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/** Codes de connexion par SMS ou e-mail. Seul le dernier code envoyé est valable. */
class OtpService
{
    public function send(OtpTarget $target, string $ip): void
    {
        $this->ensureNotLocked($target, $this->latest($target));

        $config = config('rapidpharma.otp');
        $resend = $target->key('otp-resend');
        $this->limit("otp-ip:{$ip}", $config['max_per_ip_hourly'], 3600);
        $this->limit($resend, 1, $config['resend_after']);
        $this->limit($target->key('otp-login'), $config['max_per_login_hourly'], 3600);

        $code = $this->testCode($target) ?? str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $hash = Hash::make($code);

        if ($target->owner === null) {
            Cache::put($target->key('otp-unknown'), true, $config['ttl']);
            RateLimiter::clear($target->key('otp-tries'));

            return;
        }

        $otp = $target->model::create($target->owner + ['code_hash' => $hash, 'expires_at' => now()->addSeconds($config['ttl'])]);

        try {
            $this->deliver($target, "RapidPharma : votre code est {$code}. Valable ".intdiv($config['ttl'], 60).' minutes. Ne le partagez avec personne.');
        } catch (Throwable $e) {
            // Rien n'a été reçu : on peut redemander un code tout de suite.
            $otp->delete();
            RateLimiter::clear($resend);
            report($e);

            throw new ApiException(503, 'code_not_sent', "Le code n'a pas pu être envoyé. Réessayez dans un instant.");
        }
    }

    public function verify(OtpTarget $target, string $code): void
    {
        $max = config('rapidpharma.otp.max_attempts');
        $otp = $this->latest($target);
        $this->ensureNotLocked($target, $otp);

        if ($target->owner === null) {
            $this->refuseUnknown($target, $max);
        }

        if (! $otp || $otp->consumed_at || $otp->expires_at->isPast()) {
            throw $this->expired();
        }

        // L'essai est compté avant la comparaison : des appels simultanés ne donnent pas d'essais en plus.
        if (! $target->model::whereKey($otp->id)->where('attempts', '<', $max)->increment('attempts')) {
            throw $this->expired();
        }

        if (! Hash::check($code, $otp->code_hash)) {
            $left = $max - $otp->refresh()->attempts;
            if ($left <= 0) {
                $otp->update(['locked_until' => now()->addSeconds(config('rapidpharma.otp.lock'))]);
                $this->ensureNotLocked($target, $otp);
            }

            throw $this->invalid($left);
        }

        // Usage unique, même si deux appels portent le bon code.
        if (! $target->model::whereKey($otp->id)->whereNull('consumed_at')->update(['consumed_at' => now()])) {
            throw $this->expired();
        }
    }

    /** Code fixe pour les essais (OTP_TEST_CODE). Jamais en production ; en local seulement pour le back office. */
    private function testCode(OtpTarget $target): ?string
    {
        $code = (string) config('rapidpharma.otp.test_code');
        $allowed = $target->model === AdminOtp::class ? app()->isLocal() : ! app()->isProduction();

        return $allowed && preg_match('/\A\d{6}\z/', $code) ? $code : null;
    }

    private function deliver(OtpTarget $target, string $message): void
    {
        $target->isEmail()
            ? Mail::raw($message, fn ($mail) => $mail->to($target->login)->subject('Votre code RapidPharma'))
            : app(SmsSender::class)->send($target->login, $message);
    }

    /** Mêmes réponses que pour un compte existant : on ne peut pas deviner qui est inscrit. */
    private function refuseUnknown(OtpTarget $target, int $max): never
    {
        if (! Cache::has($target->key('otp-unknown'))) {
            throw $this->expired();
        }

        $left = $max - RateLimiter::hit($target->key('otp-tries'), config('rapidpharma.otp.lock'));
        if ($left <= 0) {
            RateLimiter::clear($target->key('otp-tries'));
            RateLimiter::hit($target->key('otp-lock'), config('rapidpharma.otp.lock'));
            $this->ensureNotLocked($target, null);
        }

        throw $this->invalid($left);
    }

    private function latest(OtpTarget $target): ?Model
    {
        return $target->owner === null ? null : $target->model::where($target->owner)->latest('id')->first();
    }

    private function ensureNotLocked(OtpTarget $target, ?Model $otp): void
    {
        $seconds = match (true) {
            $target->owner === null => RateLimiter::tooManyAttempts($target->key('otp-lock'), 1) ? RateLimiter::availableIn($target->key('otp-lock')) : 0,
            (bool) $otp?->locked_until?->isFuture() => (int) ceil(now()->diffInSeconds($otp->locked_until)),
            default => 0,
        };

        if ($seconds > 0) {
            throw ApiException::retryLater('otp_locked', 'Trop de codes incorrects. Réessayez dans '.ceil($seconds / 60).' min.', $seconds);
        }
    }

    private function limit(string $key, int $max, int $decay): void
    {
        if (RateLimiter::hit($key, $decay) > $max) {
            throw ApiException::retryLater('otp_too_many_requests', 'Vous avez demandé trop de codes. Patientez avant de réessayer.', RateLimiter::availableIn($key));
        }
    }

    private function invalid(int $left): ApiException
    {
        return new ApiException(422, 'otp_invalid', 'Code incorrect.', ['attempts_left' => $left]);
    }

    private function expired(): ApiException
    {
        return new ApiException(422, 'otp_expired', "Ce code n'est plus valable. Demandez-en un nouveau.");
    }
}
