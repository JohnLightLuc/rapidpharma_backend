<?php

namespace App\Push;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Firebase Cloud Messaging, API HTTP v1. Le jeton OAuth est signé avec la clé du compte de service, puis gardé
 * en cache jusqu'à peu avant son expiration (une heure).
 */
class FcmPushSender implements PushSender
{
    private const SCOPE = 'https://www.googleapis.com/auth/firebase.messaging';

    /**
     * Canaux Android créés par les applications, selon le son et la vibration choisis (PushAlerts dans rp_push).
     * Sur Android 8 et plus, c'est le canal, pas le message, qui fait sonner ou vibrer.
     */
    private const ANDROID_CHANNELS = [
        'sound+vibration' => 'pushnotification',
        'sound' => 'rp_sound',
        'vibration' => 'rp_vibration',
        'silent' => 'rp_silent',
    ];

    /** Son RapidPharma : res/raw/alert.mp3 sur Android, Runner/alert.caf sur iOS. */
    private const ANDROID_SOUND = 'alert';

    private const IOS_SOUND = 'alert.caf';

    /** @param  array{project_id: string, client_email: string, private_key: string, token_uri?: string}  $account */
    public function __construct(private array $account) {}

    /** Compte de service : contenu JSON, le même encodé en base64, ou chemin du fichier. */
    public static function fromConfig(?string $credentials): self
    {
        $raw = trim((string) $credentials);
        $json = match (true) {
            $raw === '' => null,
            str_starts_with($raw, '{') => $raw,
            is_file($raw) => file_get_contents($raw),
            default => base64_decode($raw, true) ?: null,
        };
        $account = $json ? json_decode($json, true) : null;
        if (! is_array($account) || empty($account['project_id']) || empty($account['client_email']) || empty($account['private_key'])) {
            throw new RuntimeException('Compte de service Firebase absent ou illisible (FIREBASE_CREDENTIALS).');
        }

        return new self($account);
    }

    public function send(PushMessage $message): PushResult
    {
        $response = Http::withToken($this->accessToken())->acceptJson()->timeout(10)
            ->post("https://fcm.googleapis.com/v1/projects/{$this->account['project_id']}/messages:send", ['message' => $this->message($message)]);

        if ($response->successful()) {
            return PushResult::Sent;
        }
        if ($this->isInvalidToken($response)) {
            return PushResult::InvalidToken;
        }
        if ($response->status() === 401) {
            Cache::forget($this->cacheKey()); // jeton OAuth révoqué : le prochain essai en demande un autre
        }

        throw new RuntimeException("Push refusé par FCM ({$response->status()}) : ".$response->json('error.message', $response->body()));
    }

    private function message(PushMessage $message): array
    {
        $urgent = $message->type->isUrgent();

        return [
            'token' => $message->token,
            'notification' => ['title' => $message->title, 'body' => $message->body],
            'data' => $message->payload(),
            'android' => [
                'priority' => 'high',
                'notification' => array_filter([
                    'channel_id' => self::androidChannel($message->sound, $message->vibration),
                    'sound' => $message->sound ? self::ANDROID_SOUND : null,
                    'default_vibrate_timings' => $message->vibration ?: null, // Android 7 et moins, sans canal
                    'tag' => $message->notificationId,
                ]),
            ],
            // iOS : la vibration suit le son et les réglages du téléphone. Requêtes et mises de côté passent le mode
            // concentration : la pharmacie a peu de temps pour répondre.
            'apns' => [
                'headers' => ['apns-priority' => '10'],
                'payload' => ['aps' => (object) array_filter([
                    'sound' => $message->sound ? self::IOS_SOUND : null,
                    'interruption-level' => $urgent ? 'time-sensitive' : null,
                ])],
            ],
        ];
    }

    public static function androidChannel(bool $sound, bool $vibration): string
    {
        return self::ANDROID_CHANNELS[match (true) {
            $sound && $vibration => 'sound+vibration',
            $sound => 'sound',
            $vibration => 'vibration',
            default => 'silent',
        }];
    }

    /** UNREGISTERED : application désinstallée. INVALID_ARGUMENT sur le jeton : jeton mal formé ou d'un autre projet. */
    private function isInvalidToken(Response $response): bool
    {
        $codes = collect($response->json('error.details', []))->pluck('errorCode')->filter()->all();
        if (in_array('UNREGISTERED', $codes, true) || $response->status() === 404) {
            return true;
        }

        return $response->status() === 400 && (in_array('INVALID_ARGUMENT', $codes, true) || $response->json('error.status') === 'INVALID_ARGUMENT')
            && str_contains(strtolower((string) $response->json('error.message')), 'registration token');
    }

    private function accessToken(): string
    {
        return Cache::remember($this->cacheKey(), now()->addMinutes(50), function () {
            $response = Http::asForm()->timeout(10)->post($this->account['token_uri'] ?? 'https://oauth2.googleapis.com/token', [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $this->assertion(),
            ]);

            return $response->json('access_token') ?? throw new RuntimeException("Jeton Firebase refusé ({$response->status()}) : ".$response->body());
        });
    }

    /** JWT signé RS256 avec la clé du compte de service. */
    private function assertion(): string
    {
        $now = time();
        $encode = fn (array $part) => rtrim(strtr(base64_encode(json_encode($part)), '+/', '-_'), '=');
        $unsigned = $encode(['alg' => 'RS256', 'typ' => 'JWT']).'.'.$encode([
            'iss' => $this->account['client_email'],
            'scope' => self::SCOPE,
            'aud' => $this->account['token_uri'] ?? 'https://oauth2.googleapis.com/token',
            'iat' => $now,
            'exp' => $now + 3600,
        ]);
        if (! openssl_sign($unsigned, $signature, $this->account['private_key'], OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('Clé privée Firebase illisible (FIREBASE_CREDENTIALS).');
        }

        return $unsigned.'.'.rtrim(strtr(base64_encode($signature), '+/', '-_'), '=');
    }

    private function cacheKey(): string
    {
        return 'fcm-token:'.md5($this->account['client_email']);
    }
}
