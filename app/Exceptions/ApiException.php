<?php

namespace App\Exceptions;

use Exception;
use Illuminate\Http\JsonResponse;

/** Erreur métier : `error` est un code stable pour l'application, `message` est affichable. */
class ApiException extends Exception
{
    public function __construct(
        private readonly int $status,
        public readonly string $error,
        string $message,
        private readonly array $extra = [],
    ) {
        parent::__construct($message);
    }

    public static function retryLater(string $error, string $message, int $seconds): self
    {
        return new self(429, $error, $message, ['retry_after' => max(1, $seconds)]);
    }

    public function render(): JsonResponse
    {
        $headers = isset($this->extra['retry_after']) ? ['Retry-After' => $this->extra['retry_after']] : [];

        return response()->json(['message' => $this->getMessage(), 'error' => $this->error] + $this->extra, $this->status, $headers);
    }

    public function report(): bool
    {
        return true; // erreur attendue : pas de trace dans les logs
    }
}
